<?php
/*
 * ============================================================================
 *  ANNOUNCEMENTS HELPERS (shared: admin + user)
 * ============================================================================
 *  ANO ITO : Iisang pinagkukunan at itsura ng Announcements:
 *              an_schema()      -> dagdag na column: category, is_pinned (ligtas ulitin)
 *              an_categories()  -> General, Maintenance, Policy, Event, Important
 *              an_list()        -> mga announcement + attachments (pinned muna)
 *              an_file_url()    -> URL ng attachment (luma at bagong lokasyon)
 *              an_card_html()   -> HTML ng isang announcement (ligtas: escaped)
 *              an_feed_html()   -> buong feed (featured + listahan + empty state)
 *              an_social_html() -> Acknowledge + comments ng isang card
 *              an_social_load() -> acks + comments ng mga announcement
 *              an_clean_html()  -> ligtas na HTML ng formatted message (bold, list, ...)
 *              an_body_html()   -> HTML ng message (bago: formatted; luma: plain text)
 *              an_plain()       -> message bilang plain text (search, bilang ng letra)
 *              an_poll_html()   -> poll na parang Discord (boto, resulta, oras)
 *              an_mention_directory() -> mga pwedeng i-@mention (user, position, ...)
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/announcements.php';
 *            echo an_feed_html(an_list($conn), $canManage, $base);
 *            ($base = '../' mula sa admin/ o user/ index.php)
 *  DATA    : announcement_tb (announcement_id, title, description, remarks,
 *            category, is_pinned, created_by, date_created, date_updated),
 *            announcement_attachments, user_tb,
 *            announcement_ack (sino ang nag-Acknowledge),
 *            announcement_comments (mga comment),
 *            announcement_polls / _poll_options / _poll_votes (poll)
 *            Files: ITSM/uploads/announcements/  (dati: admin/announcement/uploads/announcements/)
 *  OUTPUT  : Mga array / HTML
 * ============================================================================
 */

/* Oras: Manila ang orasan ng database (NOW()); UTC ang default ng PHP dito,
   kaya lumalabas dati na "Just now" ang bagong post nang ~8 oras. */
if (date_default_timezone_get() === 'UTC') date_default_timezone_set('Asia/Manila');

const AN_MAX_FILES = 10;
const AN_MAX_SIZE  = 10485760;     // 10 MB
const AN_EXT_OK    = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip'];

function an_categories() {
    return [
        'general'     => ['General',     'fa-bullhorn'],
        'maintenance' => ['Maintenance', 'fa-screwdriver-wrench'],
        'policy'      => ['Policy',      'fa-file-shield'],
        'event'       => ['Event',       'fa-calendar-day'],
        'important'   => ['Important',   'fa-circle-exclamation'],
    ];
}

function an_schema(mysqli $conn) {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$conn->query("SHOW COLUMNS FROM announcement_tb LIKE 'category'")->num_rows) {
        $conn->query("ALTER TABLE announcement_tb ADD COLUMN category VARCHAR(20) NOT NULL DEFAULT 'general', ADD COLUMN is_pinned TINYINT(1) NOT NULL DEFAULT 0");
    }
    // body_html = 1: formatted ang description (galing sa toolbar); 0 = lumang plain text
    if (!$conn->query("SHOW COLUMNS FROM announcement_tb LIKE 'body_html'")->num_rows) {
        $conn->query("ALTER TABLE announcement_tb ADD COLUMN body_html TINYINT(1) NOT NULL DEFAULT 0");
    }
    // Poll (parang Discord): isa bawat announcement
    $conn->query("CREATE TABLE IF NOT EXISTS announcement_polls (
        poll_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        announcement_id INT NOT NULL,
        question VARCHAR(300) NOT NULL,
        allow_multi TINYINT(1) NOT NULL DEFAULT 0,
        ends_at DATETIME NOT NULL,
        closed_at DATETIME NULL,
        date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ann (announcement_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS announcement_poll_options (
        option_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        poll_id INT NOT NULL,
        label VARCHAR(100) NOT NULL,
        emoji VARCHAR(32) NOT NULL DEFAULT '',
        sort_order TINYINT NOT NULL DEFAULT 0,
        KEY idx_poll (poll_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS announcement_poll_votes (
        poll_id INT NOT NULL,
        option_id INT NOT NULL,
        user_id INT NOT NULL,
        date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (option_id, user_id),
        KEY idx_poll_user (poll_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Acknowledge (parang Like): isa bawat user bawat announcement
    $conn->query("CREATE TABLE IF NOT EXISTS announcement_ack (
        announcement_id INT NOT NULL,
        user_id INT NOT NULL,
        date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (announcement_id, user_id),
        KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Mga comment
    $conn->query("CREATE TABLE IF NOT EXISTS announcement_comments (
        comment_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        announcement_id INT NOT NULL,
        user_id INT NOT NULL,
        body TEXT NOT NULL,
        date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ann (announcement_id, comment_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Nakita na ng user (para mawala ang "New"): isa bawat user bawat announcement
    $conn->query("CREATE TABLE IF NOT EXISTS announcement_seen (
        announcement_id INT NOT NULL,
        user_id INT NOT NULL,
        seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (announcement_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/*
 * ====================================================================
 *  AN_SOCIAL_LOAD
 * ====================================================================
 *  ANO ITO : Kinukuha ang mga nag-Acknowledge at mga comment.
 *  GAMIT   : $s = an_social_load($conn, [1, 2, 3]);  $s[1]['acks'], $s[1]['comments']
 *  DATA    : announcement_ack, announcement_comments, user_tb
 *  OUTPUT  : [announcement_id => ['acks' => [[uid, name]...], 'comments' => [...]]]
 * ====================================================================
 */
function an_social_load(mysqli $conn, array $ids) {
    $ids = array_filter(array_map('intval', $ids));
    $out = [];
    foreach ($ids as $i) $out[$i] = ['acks' => [], 'comments' => []];
    if (!$ids) return $out;
    $in = implode(',', $ids);
    foreach ($conn->query("SELECT k.announcement_id, k.user_id, u.fullname FROM announcement_ack k
                           LEFT JOIN user_tb u ON u.user_id = k.user_id
                           WHERE k.announcement_id IN ($in) ORDER BY k.date_created") as $r) {
        $out[(int) $r['announcement_id']]['acks'][] = ['uid' => (int) $r['user_id'], 'name' => an_utf($r['fullname'] ?: 'User #' . $r['user_id'])];
    }
    foreach ($conn->query("SELECT c.comment_id, c.announcement_id, c.user_id, c.body, c.date_created, u.fullname FROM announcement_comments c
                           LEFT JOIN user_tb u ON u.user_id = c.user_id
                           WHERE c.announcement_id IN ($in) ORDER BY c.comment_id") as $r) {
        $ts = strtotime((string) $r['date_created']);
        $out[(int) $r['announcement_id']]['comments'][] = [
            'id' => (int) $r['comment_id'], 'uid' => (int) $r['user_id'], 'name' => an_utf($r['fullname'] ?: 'User #' . $r['user_id']),
            'body' => an_utf($r['body']), 'ts' => $ts ?: 0, 'date' => $ts ? date('F d, Y · h:i A', $ts) : '',
        ];
    }
    return $out;
}

function an_initials(string $name) {
    $i = '';
    foreach (array_slice(preg_split('/\s+/', trim($name)), 0, 2) as $p) $i .= mb_strtoupper(mb_substr($p, 0, 1));
    return $i ?: '?';
}

function an_dir() { return dirname(__DIR__, 2) . '/uploads/announcements/'; }

function an_utf($v) {
    $v = (string) $v;
    return mb_check_encoding($v, 'UTF-8') ? $v : mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1');
}

/*
 * URL ng attachment mula sa nakaimbak na file_path (relative sa admin/ o user/ index.php).
 * Bago: "uploads/announcements/x"  -> "../uploads/announcements/x"
 * Luma: "announcement/uploads/announcements/x" (nasa admin/) -> "../admin/announcement/uploads/announcements/x"
 * OUTPUT: URL, o '' kapag wala ang file
 */
function an_file_url(string $path) {
    $root = dirname(__DIR__, 2);
    $name = basename(str_replace('\\', '/', $path));
    $cands = [
        'uploads/announcements/' . $name,
        'admin/announcement/uploads/announcements/' . $name,
        'admin/announcement/uploads/' . $name,
    ];
    foreach ($cands as $rel) if (is_file($root . '/' . $rel)) return '../' . str_replace('%2F', '/', rawurlencode($rel));
    return '';
}

function an_file_kind(string $name) {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'jfif'], true)) return 'image';
    if ($ext === 'pdf') return 'pdf';
    if (in_array($ext, ['doc', 'docx'], true)) return 'word';
    if (in_array($ext, ['xls', 'xlsx', 'csv'], true)) return 'excel';
    if (in_array($ext, ['ppt', 'pptx'], true)) return 'powerpoint';
    if ($ext === 'zip') return 'zip';
    return 'file';
}

function an_list(mysqli $conn, ?int $id = null) {
    an_schema($conn);
    an_load_viewer($conn);
    $GLOBALS['an_dir'] = an_mention_directory($conn);       // info ng na-mention (hover card)
    $sql = 'SELECT a.announcement_id, a.title, a.description, a.remarks, a.category, a.is_pinned, a.body_html, a.created_by,
                   a.date_created, a.date_updated, u.fullname, u.position
            FROM announcement_tb a LEFT JOIN user_tb u ON u.user_id = a.created_by'
         . ($id ? ' WHERE a.announcement_id = ' . (int) $id : '')
         // Ayos: naka-pin muna (laging nasa taas), tapos pinakabagong post (latest on top)
         . ' ORDER BY a.is_pinned DESC, a.date_created DESC, a.announcement_id DESC';
    $rows = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
    if (!$rows) return [];
    $ids = implode(',', array_map('intval', array_column($rows, 'announcement_id')));
    $files = [];
    foreach ($conn->query("SELECT attachment_id, announcement_id, file_name, file_path FROM announcement_attachments
                           WHERE announcement_id IN ($ids) ORDER BY attachment_id") as $f) {
        $url = an_file_url((string) $f['file_path']);
        $files[(int) $f['announcement_id']][] = [
            'id' => (int) $f['attachment_id'], 'name' => an_utf($f['file_name']), 'url' => $url,
            'kind' => an_file_kind((string) $f['file_name']), 'missing' => $url === '',
        ];
    }
    $cats = an_categories();
    $social = an_social_load($conn, array_column($rows, 'announcement_id'));
    $polls  = an_poll_load($conn, array_column($rows, 'announcement_id'));
    // Nakita na ng naka-login (o siya ang nag-post / nag-Acknowledge): walang "New"
    $me   = (int) ($_SESSION['user_id'] ?? 0);
    $res  = $conn->query("SELECT announcement_id FROM announcement_seen WHERE user_id = $me AND announcement_id IN ($ids)
                          UNION SELECT announcement_id FROM announcement_ack WHERE user_id = $me AND announcement_id IN ($ids)");
    $seen = $res ? array_flip(array_column($res->fetch_all(MYSQLI_ASSOC), 'announcement_id')) : [];
    return array_map(function ($r) use ($files, $cats, $social, $polls, $seen, $me) {
        $ts = strtotime((string) $r['date_created']);
        $up = strtotime((string) ($r['date_updated'] ?? ''));
        $cat = isset($cats[$r['category']]) ? $r['category'] : 'general';
        return [
            'id'       => (int) $r['announcement_id'],
            'title'    => an_utf($r['title']),
            'body'     => an_utf($r['description']),
            'html'     => (bool) $r['body_html'],
            'poll'     => $polls[(int) $r['announcement_id']] ?? null,
            'note'     => an_utf($r['remarks']),
            'category' => $cat,
            'pinned'   => (bool) $r['is_pinned'],
            'seen'     => isset($seen[$r['announcement_id']]) || (int) $r['created_by'] === $me,
            'author'   => an_utf($r['fullname'] ?: 'IT Department'),
            'position' => an_group_value($r['position'] ?? ''),
            'ts'       => $ts ?: 0,
            'date'     => $ts ? date('F d, Y · h:i A', $ts) : '',
            'edited'   => $up && $ts && $up - $ts > 60,
            'files'    => $files[(int) $r['announcement_id']] ?? [],
            'acks'     => $social[(int) $r['announcement_id']]['acks'] ?? [],
            'comments' => $social[(int) $r['announcement_id']]['comments'] ?? [],
        ];
    }, $rows);
}

/* Text na ligtas: escape, link ang URL, at may bagong linya */
function an_text(string $t) {
    $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    $t = preg_replace('~(https?://[^\s<]+[^\s<.,;:!?)\]])~i', '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>', $t);
    return nl2br($t);
}

function an_ago(int $ts) {
    if (!$ts) return '';
    $d = time() - $ts;
    if ($d < 60) return 'Just now';
    if ($d < 3600) return floor($d / 60) . 'm ago';
    if ($d < 86400) return floor($d / 3600) . 'h ago';
    if ($d < 86400 * 7) return floor($d / 86400) . 'd ago';
    // Lampas 7 araw: petsa at oras (parang Facebook; walang taon kapag ngayong taon)
    return date(date('Y', $ts) === date('Y') ? 'M j \a\t g:i A' : 'M j, Y \a\t g:i A', $ts);
}

/*
 * ====================================================================
 *  AN_AVATAR
 * ====================================================================
 *  ANO ITO : Bilog na "profile picture" (initials; walang larawan sa user_tb).
 *            Iisang kulay lagi bawat pangalan, parang default avatar ng Facebook.
 *  GAMIT   : echo an_avatar('Juan Dela Cruz');        // malaki (card)
 *            echo an_avatar('Juan Dela Cruz', 'sm');  // maliit (comment)
 *  DATA    : pangalan
 *  OUTPUT  : <span class="an-avatar ..."> HTML
 * ====================================================================
 */
function an_avatar(string $name, string $size = '') {
    $colors = ['#1E3A8A', '#0f766e', '#7c3aed', '#be123c', '#b45309', '#0369a1', '#4d7c0f', '#a21caf'];
    $c = $colors[abs(crc32(mb_strtolower(trim($name)))) % count($colors)];
    return '<span class="an-avatar' . ($size ? ' ' . $size : '') . '" style="--av:' . $c . '" aria-hidden="true">'
         . htmlspecialchars(an_initials($name), ENT_QUOTES, 'UTF-8') . '</span>';
}

function an_card_html(array $a, bool $canManage, bool $featured = false) {
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    [$catLabel, $catIcon] = an_categories()[$a['category']];
    $isNew = !$a['seen'] && $a['ts'] && time() - $a['ts'] < 7 * 86400;       // hindi pa nakikita at wala pang 7 araw
    $images = array_values(array_filter($a['files'], fn($f) => $f['kind'] === 'image' && !$f['missing']));
    $docs   = array_values(array_filter($a['files'], fn($f) => $f['kind'] !== 'image' || $f['missing']));
    $data = json_encode(['id' => $a['id'], 'title' => $a['title'], 'note' => $a['note'],
                         'body' => an_body_html($a), 'category' => $a['category'], 'pinned' => $a['pinned'],
                         'poll' => $a['poll'] ? ['question' => $a['poll']['question'], 'multi' => $a['poll']['multi'], 'votes' => $a['poll']['voters'],
                                                 'ended' => $a['poll']['ended'],
                                                 'options' => array_map(fn($o) => ['label' => $o['label'], 'emoji' => $o['emoji']], $a['poll']['options'])] : null,
                         'files' => array_map(fn($f) => ['id' => $f['id'], 'name' => $f['name'], 'url' => $f['url'], 'kind' => $f['kind']], $a['files'])],
                        JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
    $pollText = $a['poll'] ? $a['poll']['question'] . ' ' . implode(' ', array_column($a['poll']['options'], 'label')) : '';
    $search = mb_strtolower($a['title'] . ' ' . an_plain($a) . ' ' . $a['note'] . ' ' . $pollText . ' ' . $a['author'] . ' ' . $catLabel);

    ob_start(); ?>
<article class="an-card<?= $featured ? ' an-featured' : '' ?><?= $a['category'] === 'important' ? ' is-important' : '' ?>" data-an-id="<?= $a['id'] ?>" data-cat="<?= $h($a['category']) ?>" data-search="<?= $h($search) ?>" data-an='<?= $data ?>'>
    <!-- HEADER: parang Facebook post -->
    <?php $bodyHtml = an_plain($a) !== '' ? an_body_html($a) : ''; $mentionsMe = str_contains($bodyHtml, 'an-mention is-me'); ?>
    <header class="an-post-head">
        <?= an_avatar($a['author']) ?>
        <div class="an-post-who">
            <div class="an-post-line">
                <b class="an-post-name"><?= $h($a['author']) ?></b>
                <?php if ($a['position'] !== ''): ?><span class="an-post-pos"><?= $h($a['position']) ?></span><?php endif; ?>
            </div>
            <div class="an-post-sub">
                <time datetime="<?= date('c', $a['ts']) ?>" title="<?= $h($a['date']) ?>"><?= $h(an_ago($a['ts'])) ?></time>
                <?php if ($a['edited']): ?><span class="an-dot">·</span><span class="an-edited">Edited</span><?php endif; ?>
            </div>
        </div>
        <div class="an-post-tags">
            <?php if ($mentionsMe): ?><span class="an-tag-me"><i class="fa-solid fa-at"></i>Mentions you</span><?php endif; ?>
            <?php if ($isNew): ?><span class="an-new">New</span><?php endif; ?>
            <?php if ($a['pinned']): ?><span class="an-pin"><i class="fa-solid fa-thumbtack"></i>Pinned</span><?php endif; ?>
            <span class="an-cat an-cat-<?= $h($a['category']) ?>"><i class="fa-solid <?= $catIcon ?>"></i><?= $h($catLabel) ?></span>
            <?php if ($canManage): ?>
            <div class="dropdown">
                <button type="button" class="an-more" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Announcement actions"><i class="bi bi-three-dots"></i></button>
                <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                    <li><button type="button" class="dropdown-item" data-an-act="edit" data-perm="announce.manage"><i class="fa-regular fa-pen-to-square me-2"></i>Edit</button></li>
                    <li><button type="button" class="dropdown-item" data-an-act="pin" data-perm="announce.manage"><i class="fa-solid fa-thumbtack me-2"></i><?= $a['pinned'] ? 'Unpin' : 'Pin to top' ?></button></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><button type="button" class="dropdown-item text-danger" data-an-act="delete" data-perm="announce.manage"><i class="fa-regular fa-trash-can me-2"></i>Delete</button></li>
                </ul>
            </div>
            <?php endif; ?>
        </div>
    </header>

    <h2 class="an-title"><?= $h($a['title']) ?></h2>

    <?php if ($bodyHtml !== ''): ?>
    <div class="an-body<?= $a['html'] ? ' is-rich' : '' ?>" data-an-body><?= $bodyHtml ?></div>
    <button type="button" class="an-readmore d-none" data-an-readmore>Read more <i class="fa-solid fa-chevron-down"></i></button>
    <?php endif; ?>

    <?php if (trim($a['note']) !== ''): ?>
    <div class="an-note"><i class="fa-solid fa-circle-info"></i><span><?= an_text($a['note']) ?></span></div>
    <?php endif; ?>

    <?php if ($a['poll']): ?><?= an_poll_html($a, $canManage) ?><?php endif; ?>

    <?php if ($images): $n = count($images); ?>
    <div class="an-gallery an-g-<?= min($n, 4) ?>">
        <?php foreach (array_slice($images, 0, 4) as $i => $img): ?>
        <button type="button" class="an-shot" data-an-img="<?= $i ?>" aria-label="Open image <?= $i + 1 ?> of <?= $n ?>">
            <img src="<?= $h($img['url']) ?>" alt="<?= $h($img['name']) ?>" loading="lazy">
            <?php if ($i === 3 && $n > 4): ?><span class="an-more-n">+<?= $n - 4 ?></span><?php endif; ?>
        </button>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($docs): ?>
    <ul class="an-files">
        <?php foreach ($docs as $f): ?>
        <li class="an-file an-k-<?= $h($f['kind']) ?><?= $f['missing'] ? ' is-missing' : '' ?>">
            <i class="fa-regular <?= ['pdf' => 'fa-file-pdf', 'word' => 'fa-file-word', 'excel' => 'fa-file-excel', 'powerpoint' => 'fa-file-powerpoint', 'zip' => 'fa-file-zipper', 'image' => 'fa-file-image'][$f['kind']] ?? 'fa-file' ?>"></i>
            <span class="an-file-name" title="<?= $h($f['name']) ?>"><?= $h($f['name']) ?></span>
            <?php if ($f['missing']): ?>
            <span class="an-file-miss">File not found</span>
            <?php else: ?>
            <a class="an-file-btn" href="<?= $h($f['url']) ?>" target="_blank" rel="noopener"><?= $f['kind'] === 'pdf' ? 'Open' : 'Download' ?></a>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?= an_social_html($a, $canManage) ?>
</article>
<?php
    return ob_get_clean();
}

/*
 * ====================================================================
 *  AN_SOCIAL_HTML
 * ====================================================================
 *  ANO ITO : Ibaba ng card, parang sa Facebook:
 *              - bilang: "You and 4 others acknowledged" (click = listahan) · "3 comments"
 *              - [Acknowledge] [Comment]
 *              - mga comment (2 pinakabago; "View previous comments", sa sariling scroll frame) + kahon ng sulat
 *  GAMIT   : echo an_social_html($a, $canManage);   ($a mula sa an_list())
 *            $canManage = pwedeng mag-delete ng kahit anong comment
 *  DATA    : $a['acks'], $a['comments'] ; $_SESSION['user_id'] (ako)
 *  OUTPUT  : HTML (<div class="an-social">)
 * ====================================================================
 */
function an_social_html(array $a, bool $canManage) {
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $me = (int) ($_SESSION['user_id'] ?? 0);
    $acks = $a['acks'] ?? [];
    $comments = $a['comments'] ?? [];
    $mine = in_array($me, array_column($acks, 'uid'), true);
    $nAck = count($acks);
    $nCom = count($comments);
    if ($nAck === 0) $ackText = '';
    elseif ($mine) $ackText = $nAck === 1 ? 'You acknowledged' : 'You and ' . ($nAck - 1) . ' other' . ($nAck > 2 ? 's' : '');
    else $ackText = $nAck === 1 ? $acks[0]['name'] : $acks[0]['name'] . ' and ' . ($nAck - 1) . ' other' . ($nAck > 2 ? 's' : '');
    $shown = 2;                                       // ilang pinakabagong comment ang kita agad
    $hidden = max(0, $nCom - $shown);
    ob_start(); ?>
<div class="an-social" data-an-social>
    <?php if ($nAck || $nCom): ?>
    <div class="an-stats">
        <?php if ($nAck): ?>
        <div class="dropdown">
            <button type="button" class="an-ack-count" data-bs-toggle="dropdown" aria-expanded="false" title="See who acknowledged">
                <span class="an-ack-ico"><i class="fa-solid fa-check"></i></span><?= $h($ackText) ?>
            </button>
            <ul class="dropdown-menu shadow-sm an-ack-list">
                <li class="dropdown-header">Acknowledged by <?= $nAck ?></li>
                <?php foreach ($acks as $k): ?>
                <li class="an-ack-who"><?= an_avatar($k['name'], 'sm') ?><?= $h($k['uid'] === $me ? $k['name'] . ' (you)' : $k['name']) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
        <?php if ($nCom): ?>
        <button type="button" class="an-com-count ms-auto" data-an-social-act="focus"><?= $nCom ?> comment<?= $nCom > 1 ? 's' : '' ?></button>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="an-actions">
        <button type="button" class="an-act<?= $mine ? ' is-on' : '' ?>" data-an-social-act="ack" aria-pressed="<?= $mine ? 'true' : 'false' ?>">
            <i class="fa-<?= $mine ? 'solid' : 'regular' ?> fa-circle-check"></i><span><?= $mine ? 'Acknowledged' : 'Acknowledge' ?></span>
        </button>
        <button type="button" class="an-act" data-an-social-act="focus"><i class="fa-regular fa-comment"></i><span>Comment</span></button>
    </div>

    <div class="an-comments">
        <div class="an-com-list"<?= $nCom ? '' : ' hidden' ?> tabindex="0" aria-label="Comments">
        <?php if ($hidden): ?>
        <button type="button" class="an-com-more" data-an-social-act="more">View previous comments (<?= $hidden ?>)</button>
        <?php endif; ?>
        <?php foreach ($comments as $i => $c): ?>
        <div class="an-com<?= $i < $hidden ? ' d-none' : '' ?>" data-com-id="<?= $c['id'] ?>">
            <?= an_avatar($c['name'], 'sm') ?>
            <div class="an-com-main">
                <div class="an-com-bubble"><b><?= $h($c['name']) ?></b><div class="an-com-text"><?= an_text($c['body']) ?></div></div>
                <div class="an-com-meta">
                    <time datetime="<?= date('c', $c['ts']) ?>" title="<?= $h($c['date']) ?>"><?= $h(an_ago($c['ts'])) ?></time>
                    <?php if ($c['uid'] === $me || $canManage): ?>
                    <button type="button" class="an-com-del" data-an-social-act="delete">Delete</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>

        <form class="an-com-form" data-an-com-form data-no-guard>
            <?= an_avatar((string) ($_SESSION['fullname'] ?? ''), 'sm') ?>
            <div class="an-com-input">
                <textarea name="body" rows="1" maxlength="2000" placeholder="Write a comment…" aria-label="Write a comment"></textarea>
                <button type="submit" class="an-com-send" aria-label="Send comment" disabled><i class="fa-solid fa-paper-plane"></i></button>
            </div>
        </form>
    </div>
</div>
<?php
    return ob_get_clean();
}

function an_feed_html(array $items, bool $canManage) {
    if (!$items) {
        return '<div class="an-empty"><span class="an-empty-ico"><i class="fa-solid fa-bullhorn"></i></span><b>No announcements yet</b>'
             . '<span>' . ($canManage ? 'Post the first one with “New announcement”.' : 'News from the IT Department will appear here.') . '</span></div>';
    }
    $out = '';
    foreach ($items as $i => $a) $out .= an_card_html($a, $canManage, $i === 0 && $a['pinned']);
    return $out . '<div class="an-empty an-nomatch d-none"><span class="an-empty-ico"><i class="fa-solid fa-magnifying-glass"></i></span><b>No announcements match</b><span>Try another word or category.</span></div>';
}


/*
 * ====================================================================
 *  AN_CLEAN_HTML
 * ====================================================================
 *  ANO ITO : Nililinis ang HTML ng formatted message para LIGTAS ipakita.
 *            Pinapayagan lang: talata, bold, italic, underline, strike,
 *            highlight, heading, subheading, bullet / numbered list,
 *            quote, link (http / https / mailto), divider, line break.
 *            Ibang tag: tinatanggal ang tag pero naiiwan ang text.
 *            script / style / iframe / form ...: buong tanggal.
 *            Kusang nagiging link ang URL na plain text.
 *  GAMIT   : $safe = an_clean_html($_POST['body']);
 *  DATA    : HTML string (mula sa editor ng composer)
 *  OUTPUT  : Malinis na HTML string ('' kapag walang laman)
 * ====================================================================
 */
function an_clean_html(string $html, ?array $dir = null) {
    if (trim($html) === '') return '';
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $map = ['p' => 'p', 'div' => 'p', 'br' => 'br', 'strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em',
            'u' => 'u', 's' => 's', 'strike' => 's', 'del' => 's', 'mark' => 'mark',
            'h1' => 'h3', 'h2' => 'h3', 'h3' => 'h3', 'h4' => 'h4', 'h5' => 'h4', 'h6' => 'h4',
            'ul' => 'ul', 'ol' => 'ol', 'li' => 'li', 'blockquote' => 'blockquote', 'a' => 'a', 'hr' => 'hr'];
    $drop = ['script', 'style', 'iframe', 'object', 'embed', 'head', 'title', 'meta', 'link', 'svg', 'math', 'template',
             'noscript', 'form', 'input', 'button', 'select', 'textarea', 'img', 'video', 'audio', 'canvas'];
    $walk = function (DOMNode $n, bool $inA) use (&$walk, $map, $drop, $dir) {
        $out = '';
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMText) {
                $t = htmlspecialchars($c->nodeValue, ENT_QUOTES, 'UTF-8');
                if (!$inA) $t = preg_replace('~(https?://[^\s<]+[^\s<.,;:!?)\]])~i', '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>', $t);
                $out .= $t;
                continue;
            }
            if (!$c instanceof DOMElement) continue;
            $tag = strtolower($c->nodeName);
            if (in_array($tag, $drop, true)) continue;
            if ($tag === 'span' && preg_match('~\ban-mention\b~', $c->getAttribute('class'))) {   // @mention
                $m = an_mention_clean($c->getAttribute('data-type'), $c->getAttribute('data-value'), $c->textContent, $dir);
                $out .= $m ?? htmlspecialchars($c->textContent, ENT_QUOTES, 'UTF-8');               // hindi valid: text lang
                continue;
            }
            if (!isset($map[$tag])) { $out .= $walk($c, $inA); continue; }      // hindi kilala: text lang
            $t = $map[$tag];
            if ($t === 'br' || $t === 'hr') { $out .= "<$t>"; continue; }
            if ($t === 'a') {
                $href = trim($c->getAttribute('href'));
                if ($inA || !preg_match('~^(https?://|mailto:)~i', $href)) { $out .= $walk($c, $inA); continue; }
                $out .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">' . $walk($c, true) . '</a>';
                continue;
            }
            $out .= "<$t>" . $walk($c, $inA) . "</$t>";
        }
        return $out;
    };
    $root = $doc->getElementsByTagName('div')->item(0);
    $out = $root ? $walk($root, false) : '';
    $out = preg_replace('~<(strong|em|u|s|mark|h3|h4|blockquote|li)></\1>~', '', $out);   // walang lamang tag
    return trim($out);
}

/*
 * ====================================================================
 *  AN_BODY_HTML
 * ====================================================================
 *  ANO ITO : HTML ng message: bago = formatted (nilinis ulit), luma = plain text.
 *            Bawat @mention ay may info para sa hover card at click:
 *              user  -> data-name, data-pos, data-dept, data-company, data-area, data-email
 *              grupo -> data-count (ilang tao)
 *            "is-me" = para sa tumitingin (dilaw na highlight).
 *  GAMIT   : echo an_body_html($a);
 *  DATA    : $GLOBALS['an_viewer'], $GLOBALS['an_dir'] (inihahanda ng an_list())
 *  OUTPUT  : HTML string
 * ====================================================================
 */
function an_body_html(array $a) {
    if (empty($a['html'])) return an_text($a['body']);
    $v = $GLOBALS['an_viewer'] ?? null;
    $dir = $GLOBALS['an_dir'] ?? null;
    $h = fn($x) => htmlspecialchars((string) $x, ENT_QUOTES, 'UTF-8');
    return preg_replace_callback('~<span class="an-mention" data-type="([a-z]+)" data-value="([^"]*)" title="[^"]*">~', function ($m) use ($v, $dir, $h) {
        $type = $m[1];
        $value = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        $cls = 'an-mention' . (an_mention_is_me($type, $value, $v) ? ' is-me' : '');
        $attr = ' data-type="' . $type . '" data-value="' . $m[2] . '"';
        if ($type === 'user') {
            $u = $dir['users'][(int) $value] ?? null;
            $cls .= ' is-user';
            $attr .= ' tabindex="0" role="button"';
            if ($u) {
                foreach (['name' => 'name', 'pos' => 'position', 'dept' => 'department', 'company' => 'company', 'area' => 'area', 'email' => 'email'] as $k => $f) {
                    if ($u[$f] !== '') $attr .= ' data-' . $k . '="' . $h($u[$f]) . '"';
                }
                $attr .= ' aria-label="' . $h('View profile of ' . $u['name']) . '"';
            } else {
                $cls .= ' is-gone';                                   // hindi na active ang user
            }
        } elseif ($type === 'everyone') {
            $attr .= ' data-count="' . count($dir['users'] ?? []) . '"';
        } else {
            $col = an_mention_types()[$type][2] ?? '';
            $attr .= ' data-count="' . (int) ($dir['groups'][$col][mb_strtolower($value)]['count'] ?? 0) . '"';
        }
        return '<span class="' . $cls . '"' . $attr . '>';
    }, an_clean_html($a['body']));
}

/*
 * ====================================================================
 *  @MENTIONS
 * ====================================================================
 *  ANO ITO : Pag-tag sa announcement, parang Facebook:
 *              @everyone, @me (sarili), @user (pangalan o email),
 *              @position, @department, @company, @area (grupo mula sa user_tb)
 *            Mention lang ang PINILI sa dropdown (naka-<span class="an-mention">).
 *            Ang basta "@something" o email (juan@koppel.com) ay text lang.
 *  GAMIT   : an_mention_types()               -> [type => [Label, icon, column]]
 *            an_mention_directory($conn)      -> listahan para sa dropdown at pag-check
 *            an_mention_clean($type, $value, $text, $dir) -> ligtas na <span> o null
 *            an_mention_is_me($type, $value, $viewer)     -> para sa akin ba?
 *  DATA    : user_tb (is_active = 1): user_id, fullname, email, position,
 *            department, company, area
 *  OUTPUT  : array / HTML
 * ====================================================================
 */
/* Position / department / company / area: linis na value ('' kapag N/A, -, none ...) */
function an_group_value($v) {
    $v = trim(preg_replace('/\s+/', ' ', an_utf((string) $v)));
    return in_array(mb_strtolower($v), ['', 'n/a', 'na', 'n.a.', '-', '--', '.', 'none', 'null', 'others', 'other'], true) ? '' : $v;
}

function an_mention_types() {
    return [
        'everyone'   => ['Everyone',   'fa-users',         null],
        'user'       => ['User',       'fa-user',          null],
        'position'   => ['Position',   'fa-id-badge',      'position'],
        'department' => ['Department', 'fa-sitemap',       'department'],
        'company'    => ['Company',    'fa-building',      'company'],
        'area'       => ['Area',       'fa-location-dot',  'area'],
    ];
}

function an_mention_directory(mysqli $conn) {
    static $dir = null;
    if ($dir !== null) return $dir;
    $dir = ['users' => [], 'groups' => []];
    $count = [];
    foreach ($conn->query("SELECT user_id, fullname, email, position, department, company, area FROM user_tb WHERE is_active = 1 ORDER BY fullname") as $r) {
        $u = ['id' => (int) $r['user_id'], 'name' => trim(an_utf($r['fullname'])), 'email' => str_contains((string) $r['email'], '@') ? trim(an_utf($r['email'])) : ''];
        foreach (['position', 'department', 'company', 'area'] as $col) {
            $val = an_group_value($r[$col]);
            $u[$col] = $val;
            if ($val === '') continue;
            $k = mb_strtolower($val);
            if (!isset($count[$col][$k])) $count[$col][$k] = [$val, 0];
            $count[$col][$k][1]++;
        }
        if ($u['name'] !== '') $dir['users'][$u['id']] = $u;
    }
    foreach ($count as $col => $vals) {
        foreach ($vals as $k => [$val, $n]) $dir['groups'][$col][$k] = ['value' => $val, 'count' => $n];
        ksort($dir['groups'][$col]);
    }
    return $dir;
}

/* $dir = an_mention_directory() kapag nagse-save (sinusuri sa DB); null kapag nagpapakita */
function an_mention_clean(string $type, string $value, string $text, ?array $dir) {
    $types = an_mention_types();
    if (!isset($types[$type])) return null;
    $value = trim($value);
    if ($type === 'everyone') { $value = 'everyone'; $label = '@everyone'; }
    elseif ($type === 'user') {
        $id = (int) $value;
        if ($id <= 0) return null;
        if ($dir !== null) {
            if (!isset($dir['users'][$id])) return null;
            $label = '@' . $dir['users'][$id]['name'];
        } else {
            $label = trim($text);
        }
        $value = (string) $id;
    } else {
        if ($value === '') return null;
        if ($dir !== null) {
            $g = $dir['groups'][$types[$type][2]][mb_strtolower($value)] ?? null;
            if (!$g) return null;
            $value = $g['value'];
        }
        $label = '@' . $value;
    }
    if ($label === '' || $label[0] !== '@') $label = '@' . ltrim($label, '@');
    $h = fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $title = $type === 'user' || $type === 'everyone' ? $types[$type][0] : $types[$type][0] . ': ' . $value;
    return '<span class="an-mention" data-type="' . $type . '" data-value="' . $h($value) . '" title="' . $h($title) . '">' . $h($label) . '</span>';
}

function an_mention_is_me(string $type, string $value, ?array $viewer) {
    if (!$viewer) return false;
    if ($type === 'everyone') return true;
    if ($type === 'user') return (int) $value === $viewer['id'];
    $col = an_mention_types()[$type][2] ?? null;
    return $col && $viewer[$col] !== '' && mb_strtolower($viewer[$col]) === mb_strtolower(trim($value));
}

/* Ang tumitingin (para sa highlight ng mention); tinatawag ng an_list() */
function an_load_viewer(mysqli $conn) {
    if (array_key_exists('an_viewer', $GLOBALS)) return;
    $GLOBALS['an_viewer'] = null;
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if (!$uid) return;
    $st = $conn->prepare('SELECT position, department, company, area FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$r) return;
    $v = ['id' => $uid];
    foreach (['position', 'department', 'company', 'area'] as $c) $v[$c] = an_group_value($r[$c] ?? '');
    $GLOBALS['an_viewer'] = $v;
}

/* Message bilang plain text (para sa search at sa "may laman ba") */
function an_plain(array $a) {
    if (empty($a['html'])) return trim($a['body']);
    $t = preg_replace('~<(br|/p|/li|/h3|/h4|/blockquote|hr)\b[^>]*>~i', "\n", $a['body']);
    return trim(html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/*
 * ====================================================================
 *  POLL (parang Discord)
 * ====================================================================
 *  ANO ITO : an_poll_hours() -> mga pwedeng tagal ng poll
 *            an_poll_load()  -> poll + sagot + boto ng mga announcement
 *            an_poll_html()  -> HTML ng poll sa card:
 *              - tanong, "Select one answer" / "Select one or more answers"
 *              - mga sagot (may emoji); pili -> Vote
 *              - pagka-boto o tapos na: bar + % + bilang; marka ang pinili mo
 *              - Show results (kahit di pa bumoboto), Remove vote, End poll (admin)
 *  GAMIT   : $polls = an_poll_load($conn, [ids]);  echo an_poll_html($a, $canManage);
 *  DATA    : announcement_polls, announcement_poll_options, announcement_poll_votes, user_tb
 *            $_SESSION['user_id'] (ako)
 *  OUTPUT  : array / HTML
 * ====================================================================
 */
const AN_POLL_MAX_ANSWERS = 10;

function an_poll_hours() {
    return [1 => '1 hour', 4 => '4 hours', 8 => '8 hours', 24 => '24 hours', 72 => '3 days', 168 => '1 week', 336 => '2 weeks'];
}

function an_poll_load(mysqli $conn, array $ids) {
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids) return [];
    $me = (int) ($_SESSION['user_id'] ?? 0);
    $in = implode(',', $ids);
    $polls = [];
    foreach ($conn->query("SELECT poll_id, announcement_id, question, allow_multi, ends_at, closed_at FROM announcement_polls WHERE announcement_id IN ($in)") as $r) {
        $ends = strtotime((string) $r['ends_at']) ?: 0;
        $closed = $r['closed_at'] ? (strtotime((string) $r['closed_at']) ?: time()) : 0;
        $polls[(int) $r['poll_id']] = [
            'id' => (int) $r['poll_id'], 'aid' => (int) $r['announcement_id'], 'question' => an_utf($r['question']),
            'multi' => (bool) $r['allow_multi'], 'ends' => $closed ?: $ends, 'ended' => $closed > 0 || $ends <= time(),
            'options' => [], 'mine' => [], 'voters' => 0,
        ];
    }
    if (!$polls) return [];
    $pin = implode(',', array_keys($polls));
    $opt = [];
    foreach ($conn->query("SELECT option_id, poll_id, label, emoji FROM announcement_poll_options WHERE poll_id IN ($pin) ORDER BY sort_order, option_id") as $r) {
        $opt[(int) $r['option_id']] = (int) $r['poll_id'];
        $polls[(int) $r['poll_id']]['options'][(int) $r['option_id']] = ['id' => (int) $r['option_id'], 'label' => an_utf($r['label']), 'emoji' => an_utf($r['emoji']), 'count' => 0, 'voters' => []];
    }
    $who = [];
    foreach ($conn->query("SELECT v.poll_id, v.option_id, v.user_id, u.fullname FROM announcement_poll_votes v LEFT JOIN user_tb u ON u.user_id = v.user_id
                           WHERE v.poll_id IN ($pin) ORDER BY v.date_created") as $r) {
        $pid = (int) $r['poll_id']; $oid = (int) $r['option_id'];
        if (!isset($polls[$pid]['options'][$oid])) continue;
        $polls[$pid]['options'][$oid]['count']++;
        $polls[$pid]['options'][$oid]['voters'][] = an_utf($r['fullname'] ?: 'User #' . $r['user_id']);
        $who[$pid][(int) $r['user_id']] = true;
        if ((int) $r['user_id'] === $me) $polls[$pid]['mine'][] = $oid;
    }
    $out = [];
    foreach ($polls as $pid => $p) {
        $p['voters'] = count($who[$pid] ?? []);
        $p['options'] = array_values($p['options']);
        $out[$p['aid']] = $p;
    }
    return $out;
}

function an_left(int $ts) {
    $d = $ts - time();
    if ($d <= 0) return 'ended';
    if ($d < 3600) return max(1, (int) ceil($d / 60)) . 'm left';
    if ($d < 86400) return (int) floor($d / 3600) . 'h left';
    return (int) floor($d / 86400) . 'd left';
}

function an_poll_html(array $a, bool $canManage) {
    $p = $a['poll'];
    if (!$p) return '';
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $voted = (bool) $p['mine'];
    $results = $voted || $p['ended'];
    $max = max(array_merge([0], array_column($p['options'], 'count')));
    $nV = $p['voters'];
    ob_start(); ?>
<div class="an-poll<?= $results ? ' is-results' : '' ?><?= $p['ended'] ? ' is-ended' : '' ?><?= $voted ? ' is-voted' : '' ?>" data-an-poll data-poll-id="<?= $p['id'] ?>" data-multi="<?= $p['multi'] ? 1 : 0 ?>">
    <div class="an-poll-q"><?= $h($p['question']) ?></div>
    <div class="an-poll-sub"><?= $p['ended'] ? 'Final results' : ($p['multi'] ? 'Select one or more answers' : 'Select one answer') ?></div>
    <div class="an-poll-opts" role="group" aria-label="<?= $h($p['question']) ?>">
        <?php foreach ($p['options'] as $o):
            $pct = $nV ? (int) round($o['count'] / $nV * 100) : 0;
            $mine = in_array($o['id'], $p['mine'], true);
            $win = $p['ended'] && $max > 0 && $o['count'] === $max;
            $tip = $o['voters'] ? 'Voted by: ' . implode(', ', array_slice($o['voters'], 0, 30)) . (count($o['voters']) > 30 ? ' and ' . (count($o['voters']) - 30) . ' more' : '') : 'No votes yet'; ?>
        <button type="button" class="an-poll-opt<?= $mine ? ' is-mine' : '' ?><?= $win ? ' is-winner' : '' ?>" data-opt-id="<?= $o['id'] ?>" aria-pressed="<?= $mine ? 'true' : 'false' ?>" title="<?= $results ? $h($tip) : '' ?>">
            <span class="an-poll-fill" style="width: <?= $pct ?>%"></span>
            <?php if ($o['emoji'] !== ''): ?><span class="an-poll-emoji"><?= $h($o['emoji']) ?></span><?php endif; ?>
            <span class="an-poll-label"><?= $h($o['label']) ?></span>
            <span class="an-poll-res"><span class="an-poll-n"><?= $o['count'] ?> vote<?= $o['count'] === 1 ? '' : 's' ?></span><b><?= $pct ?>%</b></span>
            <span class="an-poll-check" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
        </button>
        <?php endforeach; ?>
    </div>
    <div class="an-poll-foot">
        <span class="an-poll-meta"><?= $nV ?> vote<?= $nV === 1 ? '' : 's' ?><span class="an-dot">·</span><?= $p['ended'] ? 'Poll closed' : $h(an_left($p['ends'])) ?></span>
        <?php if (!$p['ended'] && !$voted): ?>
        <button type="button" class="an-poll-link" data-poll-act="toggle">Show results</button>
        <?php endif; ?>
        <span class="ms-auto d-inline-flex gap-2">
            <?php if ($canManage && !$p['ended']): ?>
            <button type="button" class="an-poll-btn ghost" data-poll-act="end" data-perm="announce.manage">End poll</button>
            <?php endif; ?>
            <?php if (!$p['ended'] && $voted): ?>
            <button type="button" class="an-poll-btn ghost" data-poll-act="unvote">Remove vote</button>
            <?php elseif (!$p['ended']): ?>
            <button type="button" class="an-poll-btn" data-poll-act="vote" disabled>Vote</button>
            <?php endif; ?>
        </span>
    </div>
</div>
<?php
    return ob_get_clean();
}
