<?php
/*
 * ============================================================================
 *  DEPLOY - RELEASE SA PRODUCTION 1 / 2 (blue-green)
 * ============================================================================
 *  ANO ITO : Dalawang kopya ng CODE, IISANG database. Isa ang Live; ang isa ang
 *            paglalagyan ng susunod na release.
 *              prepare  -> ilagay ang merged na code sa standby + dagdag sa database
 *              switch   -> sa bago na papasok ang mga magla-login
 *                          (gradual: tuloy ang naka-login sa luma hanggang mag-log out)
 *              transfer -> tapusin: lahat sa bago na (kailangang mag-login ulit)
 *              rollback -> bumalik sa kabilang production
 *              quickfix -> maliit na ayos diretso sa live (walang switch / logout)
 *  GAMIT   : job_release(), job_switch(), job_transfer(), job_rollback(), slots_status()
 *  DATA    : flag files sa slots_dir (binabasa ng router .htaccess):
 *              active2        mayroon = Production 2 ang Live ; wala = Production 1
 *              drain1, drain2 may mga user pa sa slot na ito (cookie ang sinusunod)
 *              preview-<32hex> may admin na sumisilip sa standby
 *            state.json       ready / previous / petsa (worker lang)
 *  OUTPUT  : Nagta-throw ng DeployFail kapag hindi puwede.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* Data (hindi code): symlink sa shared folder; hindi ginagalaw ng release */
/* Content na ginawa sa staging: dinadala kapag WALA PA ang table sa production (unang release) */
const RELEASE_CONTENT = ['kb_article_tb', 'about_contributor_tb', 'purch_lmr_prefix_tb', 'master_file_deptlist'];
/* Control Panel: sa staging lang. Tinatanggal sa code bago ilagay sa production
   (naiiwan: slot.php para sa login / banner, schema_boot.php para sa migration) */
const STAGING_ONLY = ['ITSM/admin/deploy', 'ITSM/shared/deploy/page.php', 'ITSM/shared/deploy/api.php', 'ITSM/shared/deploy/lib.php', 'ITSM/assets/js/deploy.js', 'ITSM/assets/css/deploy.css',
    'scripts/deploy/worker.php', 'scripts/deploy/worker.sh', 'scripts/deploy/slots_setup.sh', 'scripts/deploy/lib.php', 'scripts/deploy/git_jobs.php', 'scripts/deploy/db_jobs.php', 'scripts/deploy/release_jobs.php', 'scripts/deploy/schedule_jobs.php', 'scripts/deploy/github_jobs.php', 'scripts/git', '.vscode'];
const SLOT_DATA = ['ITSM/uploads', 'ITSM/user/uploads', 'ITSM/admin/inventory/qrcodes', '.realtime'];

function slot_flag(string $f): string { return dp_conf('slots_dir') . "/$f"; }
function slot_ready(): bool { return is_dir(dp_conf('slots_dir')) && is_dir(dp_conf('slot_base') . '1') && is_dir(dp_conf('slot_base') . '2'); }
function slot_need(): void { if (!slot_ready()) throw new DeployFail('Production 1 and Production 2 are not set up yet. Run: sudo bash ' . dp_root() . '/scripts/deploy/slots_setup.sh'); }
function slot_active(): int { clearstatcache(); return file_exists(slot_flag('active2')) ? 2 : 1; }
function slot_dir(int $n): string { return dp_conf('slot_base') . $n; }
function slot_info(int $n): array { return (json_decode((string) @file_get_contents(slot_dir($n) . '/release.json'), true) ?: []) + ['sha' => '', 'subject' => '', 'version' => '', 'at' => 0, 'by' => '']; }
function slot_v2(int $n): bool { return is_file(slot_dir($n) . '/ITSM/shared/deploy/slot.php'); }
/* Puwede ang Gradual: v2 pataas, o v1 na may ITSM_SLOT cookie sa .htaccess (ITSM-SLOT-COOKIE) */
function slot_can_gradual(int $n): bool { return slot_v2($n) || strpos((string) @file_get_contents(slot_dir($n) . '/.htaccess'), '# ITSM-SLOT-COOKIE') !== false; }
function slot_state(?array $set = null): array
{
    $f = slot_flag('state.json');
    $s = (json_decode((string) @file_get_contents($f), true) ?: []) + ['ready' => 0, 'rollback' => 0, 'switched_at' => 0];
    if ($set !== null) { $s = $set + $s; file_put_contents("$f.tmp", json_encode($s)); chmod("$f.tmp", 0644); rename("$f.tmp", $f); }
    return $s;
}
function slot_set_flag(string $f, bool $on): void
{
    if ($on) { touch(slot_flag($f)); chmod(slot_flag($f), 0644); } else @unlink(slot_flag($f));
    clearstatcache();
    if (file_exists(slot_flag($f)) !== $on) throw new DeployFail("The router flag $f could not be changed.");
}
/* Users na aktibo sa slot (huling 15 minuto). null = hindi nag-uulat (v1) */
function slot_users(int $n): ?int
{
    if (!slot_v2($n)) return null;
    $c = 0;
    foreach (glob(slot_flag("presence/$n") . '/*') ?: [] as $f) { $age = time() - (int) @filemtime($f); if ($age < 900) $c++; elseif ($age > 172800) @unlink($f); }
    return $c;
}
/* File na binago nang diretso sa production (wala sa GitHub) */
function slot_hot_edits(int $n): array
{
    $dir = slot_dir($n); $man = json_decode((string) @file_get_contents("$dir/release.manifest"), true);
    if (is_array($man)) {
        $bad = [];
        foreach ($man as $f => $h) if (!is_file("$dir/$f") || sha1_file("$dir/$f") !== $h) $bad[] = $f;
        return $bad;
    }
    if (!is_dir("$dir/.git")) return [];
    $o = [];
    foreach (explode("\0", dp_run(['git', '-c', 'core.quotepath=off', '-c', 'safe.directory=' . $dir, '-c', 'core.fileMode=false', 'status', '--porcelain', '-z', '--no-renames', '--untracked-files=no'], ['cwd' => $dir])[0]) as $l)
        if (preg_match('/^...(.+\.(php|js|css|htaccess))$/s', $l, $m)) $o[] = $m[1];
    return $o;
}
function slot_head(int $n): string
{
    $s = slot_info($n)['sha'];
    if ($s === '' && is_dir(slot_dir($n) . '/.git')) $s = trim(dp_run(['git', '-c', 'safe.directory=' . slot_dir($n), 'rev-parse', 'HEAD'], ['cwd' => slot_dir($n)])[0]);
    return $s;
}
function slots_status(): array
{
    if (!slot_ready()) return ['setup' => false, 'cmd' => 'sudo bash ' . dp_root() . '/scripts/deploy/slots_setup.sh'];
    $a = slot_active(); $st = slot_state();
    $o = ['setup' => true, 'active' => $a, 'target' => 3 - $a, 'ready' => (int) $st['ready'], 'rollback' => (int) $st['rollback'], 'switched_at' => (int) $st['switched_at'], 'slots' => []];
    $li = slot_info($a);
    $o['tag_missing'] = $li['sha'] !== '' && $li['version'] !== '' && ($st['tagged'] ?? '') !== $li['version'] . ':' . $li['sha'] ? $li['version'] : '';
    foreach ([1, 2] as $n) {
        $i = slot_info($n);
        $drain = $n !== $a && file_exists(slot_flag("drain$n"));
        $o['slots'][$n] = $i + ['users' => slot_users($n), 'v2' => slot_v2($n), 'gradual' => slot_can_gradual($n), 'state' => $n === $a ? 'live' : ($drain ? 'draining' : ((int) $st['ready'] === $n ? 'ready' : 'standby')), 'head' => slot_head($n)];
    }
    return $o;
}
/* Bukas ba ang login page ng slot na ito (dumadaan sa router) */
function slot_health(int $n, bool $preview): string
{
    $cookie = '';
    if ($preview) { $t = bin2hex(random_bytes(16)); slot_set_flag("preview-$t", true); $cookie = "ITSM_PREVIEW=$t"; }
    try {
        $seen = [];
        foreach (['user', 'admin'] as $p) {
            $a = ['curl', '-skL', '--max-redirs', '4', '-m', '20', '-D', '-', '-o', '/dev/null', dp_conf('url') . "/ITSM/$p/index.php?page=login"];
            if ($cookie !== '') array_splice($a, 1, 0, ['-H', "Cookie: $cookie"]);
            $h = dp_run($a, ['fail' => 'The site did not answer.'])[0];
            if (!preg_match('~^HTTP/\S+ 200~m', $h)) throw new DeployFail("The $p login page did not open: " . trim(strtok($h, "\n")));
            if (slot_v2($n) && !preg_match('~^X-ITSM-Slot: ' . $n . '\s*$~mi', $h)) throw new DeployFail("The $p login page did not come from Production $n. Check the router.");
            $seen[] = $p;
        }
        return implode(' and ', $seen) . ' login pages open';
    } finally { if ($preview) slot_set_flag("preview-$t", false); }
}

/* ---------------------------------------------------------------------------
 *  VERSION TAG: bawat version ay may sariling Git tag (hal. v2.00, v2.01)
 * ------------------------------------------------------------------------- */
const TAG_RE = '/^v\d{1,3}\.\d{1,3}$/';
/* [tag => commit] sa GitHub (annotated: ang commit na itinuturo) */
function tags_remote(): array
{
    for ($i = 1; ; $i++) {
        try { $t = dp_git(['ls-remote', '--tags', dp_conf('remote')], ['timeout' => 45]); break; }
        catch (Throwable $e) { if ($i >= 3) throw new DeployFail('The version tags on GitHub could not be read. Try again.'); sleep(2); }
    }
    $o = [];
    foreach (explode("\n", trim($t)) as $l) if (preg_match('~^([0-9a-f]{40})\s+refs/tags/(.+?)(\^\{\})?$~', $l, $m) && (isset($m[3]) || !isset($o[$m[2]]))) $o[$m[2]] = $m[1];
    return $o;
}
/* Version sa change log ng commit na ito */
function release_log_version(string $sha): string
{
    $v = '';
    foreach (explode("\n", dp_git(['ls-tree', '--name-only', $sha, 'ITSM/shared/changelogs/'])) as $f) if (preg_match('~changelog-(v[\d.]+)\.txt$~', $f, $m) && version_compare(ltrim($m[1], 'v'), ltrim($v ?: 'v0', 'v'), '>')) $v = $m[1];
    return $v;
}
/* Susunod na version kapag nagamit na: v2.00 -> v2.01 */
function release_next_version(string $v, array $tags, string $sha): string
{
    if (!preg_match('/^v(\d+)\.(\d+)$/', $v, $m)) { $v = 'v1.00'; $m = [$v, '1', '00']; }
    for ($maj = (int) $m[1], $min = (int) $m[2], $w = strlen($m[2]); isset($tags[$v]) && $tags[$v] !== $sha && $min < 999; ) $v = 'v' . $maj . '.' . str_pad((string) ++$min, max(2, $w), '0', STR_PAD_LEFT);
    return $v;
}
function release_check_version(string $v, string $sha, array $tags): void
{
    if (!preg_match(TAG_RE, $v)) throw new DeployFail('Enter a version like v2.01.');
    if (isset($tags[$v]) && $tags[$v] !== $sha) throw new DeployFail("$v is already used by an earlier release. Use a new version, for example " . release_next_version($v, $tags, $sha) . '.');
    // dating anyo (v2.0 at v2.00 ay iisa)
    foreach ($tags as $t => $c) if ($t !== $v && $c !== $sha && preg_match(TAG_RE, $t) && version_compare(ltrim($t, 'v'), ltrim($v, 'v'), '==')) throw new DeployFail("$v is the same version as $t, which is already used.");
}
/* Tag na nasa commit na ito ('' kung wala) */
function release_tag_at(string $sha, array $tags): string
{
    $v = '';
    foreach ($tags as $t => $c) if ($c === $sha && preg_match(TAG_RE, (string) $t) && version_compare(ltrim($t, 'v'), ltrim($v ?: 'v0', 'v'), '>')) $v = (string) $t;
    return $v;
}
/* Gawin ang tag sa GitHub. Hindi inililipat o binubura ang dating tag. */
function tag_create(string $v, string $sha, string $notes, array $tags): string
{
    release_check_version($v, $sha, $tags);
    if (isset($tags[$v])) return "$v already exists";
    $had = release_tag_at($sha, $tags);
    if ($had !== '') throw new DeployFail("This commit is already tagged $had.");
    if (DeployAuth::$token === '') throw new DeployFail('Not signed in to GitHub.');
    $o = ga_repo('POST', '/git/tags', ['tag' => $v, 'message' => "Koppel ITSM $v" . ($notes !== '' ? "\n\n$notes" : ''), 'object' => $sha, 'type' => 'commit']);
    ga_repo('POST', '/git/refs', ['ref' => "refs/tags/$v", 'sha' => $o['sha']]);
    return $v;
}
function tag_notes(array $p): string
{
    $t = git_text($p, 'notes', 2000);
    if (git_secret_lines('+' . str_replace("\n", "\n+", $t))) throw new DeployFail('The version notes look like they contain a password or token. Remove it.');
    return preg_replace('/@(?=[A-Za-z0-9_-])/', "@\u{200B}", $t);
}
/* Pagka-live: siguraduhing may tag ang version (karaniwan, mayroon na mula sa merge) */
function release_tag(int $n): string
{
    $i = slot_info($n);
    if ($i['sha'] === '' || !preg_match(TAG_RE, (string) $i['version'])) return 'No version to tag';
    $title = '';
    if (preg_match('/^title:\s*(.+)$/mi', (string) @file_get_contents(slot_dir($n) . "/ITSM/shared/changelogs/changelog-{$i['version']}.txt"), $m)) $title = trim($m[1]);
    $r = tag_create($i['version'], $i['sha'], $title, tags_remote());
    slot_state(['tagged' => $i['version'] . ':' . $i['sha']]);
    return $r;
}
/* Lagyan ng tag ang main (kapag na-merge nang walang tag, o pumalya ang tag) */
function job_tag(array $p): array
{
    $v = trim((string) ($p['version'] ?? ''));
    $r = DeployJob::step('Create the version tag', static function () use ($v, $p) {
        $notes = tag_notes($p);
        dp_git(['fetch', '--quiet', '--prune', dp_conf('remote')], ['timeout' => 60, 'fail' => 'GitHub could not be reached.']);
        $sha = trim(dp_git(['rev-parse', git_ref()]));
        if (($p['sha'] ?? '') !== $sha) throw new DeployFail('GitHub has a newer commit. Refresh and try again.');
        return tag_create($v, $sha, $notes, tags_remote());
    });
    return ['message' => "Version tag: $r."];
}

function release_preflight(bool $fetch): array
{
    slot_need();
    if ($fetch) dp_git(['fetch', '--quiet', '--prune', dp_conf('remote')], ['timeout' => 60, 'fail' => 'GitHub could not be reached.']);
    $a = slot_active(); $n = 3 - $a;
    $sha = trim(dp_git(['rev-parse', git_ref()]));
    $o = ['slot' => $n, 'sha' => $sha, 'subject' => trim(dp_git(['log', '-1', '--format=%s', $sha])), 'block' => [], 'warn' => [], 'ok' => []];
    if (file_exists(slot_flag("drain$n"))) $o['block'][] = "Production $n still has users. Finish the transfer first.";
    else $o['ok'][] = "Production $n is free";
    $live = slot_head($a);
    if ($live !== '') {
        [, , $c] = dp_run(['git', 'merge-base', '--is-ancestor', $live, $sha], ['ok' => [0, 1, 128]]);
        if ($c !== 0) $o['block'][] = 'The commit running in production (' . substr($live, 0, 7) . ') is not part of this release. Users would lose features. Merge it first.';
        elseif ($live === $sha) $o['warn'][] = 'Production already runs this commit.';
        else $o['ok'][] = 'Includes everything that is live now';
    }
    // Nasa release ba ang mga kailangang file (gitignore, hindi pa naka-merge)
    $tree = array_flip(explode("\n", trim(dp_git(['ls-tree', '-r', '--name-only', $sha]))));
    $need = ['ITSM/shared/deploy/slot.php', 'ITSM/shared/logs/ui_log.php', 'ITSM/shared/config/permissions.php', 'scripts/deploy/schema_boot.php'];
    $miss = array_values(array_filter($need, static fn($f) => !isset($tree[$f])));
    if ($miss) $o['block'][] = 'Not on GitHub yet: ' . implode(', ', $miss) . '. Commit and merge first.'; else $o['ok'][] = 'All required files are on GitHub';
    // Mga file na kinakain ng .gitignore
    $ig = array_values(array_filter(explode("\n", dp_git(['ls-files', '-o', '-i', '--exclude-standard', '--', 'ITSM'])), static fn($f) => preg_match('~\.(php|js|css)$~', $f) && !preg_match('~(^|/)(db|mail)\.php$|/uploads/~', $f)));
    if ($ig) $o['warn'][] = 'Code hidden by .gitignore, so it is not released: ' . implode(', ', array_slice($ig, 0, 5));
    $hot = slot_hot_edits($a);
    if ($hot) $o['warn'][] = count($hot) . ' ' . (count($hot) === 1 ? 'file was' : 'files were') . ' edited directly in Production ' . $a . ' and are not on GitHub: ' . implode(', ', array_slice($hot, 0, 6)) . '. These edits will not be in the new version.';
    $s = git_status(false);
    if ($s['files']) $o['warn'][] = count($s['files']) . ' changed files on staging are not committed, so they are not in this release.';
    $d = dp_schema_diff(dp_schema(dp_db('staging'), dp_db_conf('staging')['db']), dp_schema(dp_db('prod'), dp_db_conf('prod')['db']));
    foreach ($d['review'] as $r) $o['block'][] = "Database: $r";
    $tags = tags_remote();
    $lv = release_log_version($sha);
    $o['log_version'] = $lv;
    $at = release_tag_at($sha, $tags);                                                   // tag mula sa merge
    $o['tag'] = $at;
    $o['version'] = $at !== '' ? $at : release_next_version($lv, $tags, $sha);
    $o['tags'] = array_keys($tags);
    if ($lv !== '' && $o['version'] !== $lv) $o['warn'][] = "The newest change log is $lv, but this release is {$o['version']}. Add changelog-{$o['version']}.txt, so users see the right version in the app.";
    if ($at !== '') $o['ok'][] = "Tagged $at on GitHub"; else $o['warn'][] = 'The code on main has no version tag yet. It is created when this goes live.';
    $o['content'] = array_values(array_intersect(RELEASE_CONTENT, $d['create']));
    $o['db'] = ['create' => $d['create'], 'changes' => array_column($d['sql'], 2)];
    if (!$d['review']) $o['ok'][] = 'Database changes only add (' . count($d['create']) . ' tables, ' . count($d['sql']) . ' columns and indexes)';
    if (!is_readable(dp_conf('prod_db'))) $o['block'][] = 'The production settings folder is missing. Run slots_setup.sh.';
    if (disk_free_space(dirname(dp_conf('slots_dir'))) < 2 * 1073741824) $o['block'][] = 'Less than 2 GB of free disk space.';
    return $o;
}
function job_preflight(array $p): array { return DeployJob::step('Check the release', static fn() => release_preflight(true)); }

function job_release(array $p): array
{
    $pf = DeployJob::step('Check the release', static fn() => release_preflight(true));
    if ($pf['block']) throw new DeployFail(implode(' ', $pf['block']));
    if (($p['sha'] ?? '') !== $pf['sha']) throw new DeployFail('GitHub has a newer commit than the one you reviewed. Check the release again.');
    if (isset($p['_sched_warn'])) {
        // Naka-schedule: walang pipindot. Bagong edit sa live production lang ang humaharang; ang iba ay nakatala lang.
        foreach ($pf['warn'] as $w) {
            DeployJob::log("   warning: $w");
            if (strpos($w, 'edited directly in Production') !== false && !in_array($w, $p['_sched_warn'], true)) throw new DeployFail("This is new since it was scheduled: $w Nothing was changed.");
        }
    } elseif ($pf['warn'] && empty($p['ack'])) throw new DeployFail('Confirm the warnings first.');
    $n = $pf['slot']; $dir = slot_dir($n); $sha = $pf['sha'];
    $ver = trim((string) ($p['version'] ?? ''));
    DeployJob::step('Check the version', static function () use ($ver, $sha) {
        $t = tags_remote();
        release_check_version($ver, $sha, $t);
        $at = release_tag_at($sha, $t);
        if ($at !== '' && $at !== $ver) throw new DeployFail("This code is tagged $at on GitHub. Release it as $at.");
        return $ver;
    });
    if (slot_active() === $n) throw new DeployFail("Production $n is live.");
    $build = sys_get_temp_dir() . '/dpbuild' . bin2hex(random_bytes(5));
    mkdir($build, 0755);
    try {
        slot_state(['ready' => 0] + (slot_state()['rollback'] === $n ? ['rollback' => 0] : []));
        DeployJob::step('Get the code from GitHub', static function () use ($build, $sha) {
            $tar = "$build.tar";
            dp_git(['archive', '--format=tar', '-o', $tar, $sha], ['timeout' => 120]);
            dp_run(array_merge(['tar', '-xf', $tar, '-C', $build], array_map(static fn($x) => "--exclude=$x", STAGING_ONLY)));
            unlink($tar);
            foreach (['ITSM/includes/db.php', 'ITSM/user/includes/db.php'] as $f) {          // loader lang, walang password
                $t = (string) file_get_contents(dp_root() . "/$f");
                if (strpos($t, 'itsm_config_file') === false && strpos($t, '/includes/db.php') === false) throw new DeployFail("$f is not the password-free loader.");
                if (preg_match('/\$(pass|password)\s*=\s*[\'"][^\'"]/', $t)) throw new DeployFail("$f contains a password.");
                if (!is_dir(dirname("$build/$f"))) mkdir(dirname("$build/$f"), 0755, true);
                file_put_contents("$build/$f", $t);
            }
            return substr($sha, 0, 7);
        });
        DeployJob::step('Check PHP syntax', static function () use ($build) {
            $c = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$build/ITSM", FilesystemIterator::SKIP_DOTS)) as $f)
                if ($f->getExtension() === 'php' && strpos($f->getPathname(), '/vendor/') === false) { dp_run(['php', '-l', $f->getPathname()], ['fail' => 'PHP syntax error: ' . substr($f->getPathname(), strlen($build) + 1)]); $c++; }
            return "$c files";
        });
        $bak = DeployJob::step('Back up the production database', static fn() => basename(dp_backup('prod')));
        DeployJob::step("Copy the code to Production $n", static function () use ($build, $dir, $sha, $pf, $p, $ver) {
            $man = [];
            foreach (explode("\n", trim(dp_run(['find', '.', '-type', 'f', '(', '-name', '*.php', '-o', '-name', '*.js', '-o', '-name', '*.css', '-o', '-name', '.htaccess', ')'], ['cwd' => $build])[0])) as $f) $man[substr($f, 2)] = sha1_file("$build/$f");
            $a = ['rsync', '-rlpt', '--delete', '--chmod=D755,Fu=rwX,Fgo=rX', '--exclude=/.git', '--exclude=/release.json', '--exclude=/release.manifest'];
            foreach (SLOT_DATA as $x) $a[] = "--exclude=/$x";
            dp_run(array_merge($a, ["$build/", "$dir/"]), ['timeout' => 300]);
            foreach (STAGING_ONLY as $x) if (file_exists("$dir/$x")) throw new DeployFail("$x must not be in production.");
            foreach (SLOT_DATA as $x) if (!is_link("$dir/$x")) throw new DeployFail("$x in this production is not connected to the shared folder.");
            foreach (glob("$dir/scripts/*.sh") ?: [] as $f) chmod($f, 0755);
            if (!is_file("$dir/.realtime/config.php")) dp_run(['bash', "$dir/scripts/realtime_hub.sh", 'init', '8791'], ['cwd' => $dir, 'ok' => [0, 1]]);
            file_put_contents("$dir/release.manifest", json_encode($man));
            file_put_contents("$dir/release.json", json_encode(['sha' => $sha, 'subject' => $pf['subject'], 'version' => $ver, 'at' => time(), 'by' => (string) ($p['_by_name'] ?? '')], JSON_UNESCAPED_UNICODE));
            chmod("$dir/release.json", 0644); chmod("$dir/release.manifest", 0644);
        });
        DeployJob::step('Add the database changes', static function () use ($dir, $p) {
            $P = dp_db_conf('prod')['db']; $S = dp_db_conf('staging')['db'];
            $m = dp_db('prod');
            $before = [];
            foreach (array_keys(dp_schema($m, $P)['t']) as $t) $before[$t] = (int) $m->query("SELECT COUNT(*) FROM `$P`.`$t`")->fetch_row()[0];
            $st = dp_db('staging');
            $moved = [];
            if (!empty($p['copy_content'])) foreach (array_intersect(RELEASE_CONTENT, array_keys(dp_schema($st, $S)['t'])) as $t) {
                if (isset($before[$t])) continue;
                $m->query(preg_replace('/ AUTO_INCREMENT=\d+/', '', $st->query("SHOW CREATE TABLE `$S`.`$t`")->fetch_row()[1]));
                $m->query("INSERT INTO `$P`.`$t` SELECT * FROM `$S`.`$t`");
                $moved[] = $t;
            }
            if ($moved) DeployJob::log('   content from staging: ' . implode(', ', $moved));
            $n = dp_migrate($dir, 'prod', $P);
            $d = dp_schema_diff(dp_schema($st, $S), dp_schema($m, $P));
            if ($d['review']) throw new DeployFail('Needs review: ' . implode(' | ', $d['review']));
            $x = dp_schema_apply($m, $S, $P, $d);
            foreach ($before as $t => $c) { $now = (int) $m->query("SELECT COUNT(*) FROM `$P`.`$t`")->fetch_row()[0]; if ($now < $c) DeployJob::log("   PANSIN: $t had $c rows, now $now (users may have deleted some)"); }
            return "$n; $x";
        });
        DeployJob::step("Test Production $n", static fn() => slot_health($n, true));
        slot_state(['ready' => $n]);
        return ['message' => "Production $n has the new version and is ready. Users are not affected yet. Backup: $bak", 'slot' => $n];
    } finally { dp_run(['rm', '-rf', '--', $build]); }
}
function job_switch(array $p): array
{
    slot_need();
    $a = slot_active(); $n = 3 - $a; $gradual = ($p['mode'] ?? '') === 'gradual';
    DeployJob::step('Check the new version', static function () use ($a, $n, $gradual, $p) {
        if ((int) slot_state()['ready'] !== $n) throw new DeployFail("Production $n is not ready. Release to it first.");
        if ((int) ($p['slot'] ?? 0) !== $n) throw new DeployFail('The live production changed. Open the panel again.');
        if ($gradual && !slot_can_gradual($a)) throw new DeployFail('The version that is live now cannot run together with the new one. Use "Everyone now" for this release.');
        return slot_health($n, true);
    });
    DeployJob::step('Install audit logging', static function () use ($n) {
        dp_run(['php', slot_dir($n) . '/ITSM/shared/helpers/audit_install.php'], ['env' => ['ITSM_CONFIG_DIR' => dp_conf_dir('prod', dp_db_conf('prod')['db'])], 'timeout' => 180]);
    });
    DeployJob::step("Send new logins to Production $n", static function () use ($a, $n, $gradual) {
        slot_set_flag("drain$n", false);
        slot_set_flag("drain$a", $gradual);
        slot_set_flag('active2', $n === 2);
        slot_state(['ready' => 0, 'rollback' => $a, 'switched_at' => time()]);
    });
    try { DeployJob::step('Test the live site', static fn() => slot_health($n, false)); }
    catch (Throwable $e) {
        DeployJob::step("Go back to Production $a", static function () use ($a, $n) { slot_set_flag('active2', $a === 2); slot_set_flag("drain$a", false); slot_state(['ready' => $n, 'rollback' => 0]); });
        throw new DeployFail($e->getMessage() . " Production $a is live again.");
    }
    $note = '';
    try { $t = DeployJob::step('Create the version tag', static fn() => release_tag($n)); $note = " Version tag: $t."; $i = slot_info($n); slot_state(['tagged' => $i['version'] . ':' . $i['sha']]); }
    catch (Throwable $e) { $note = ' The site is live, but the version tag was not created. Use Add version tag.'; }
    return ['message' => $gradual ? "Production $n is live for new logins. People already logged in stay on Production $a until they log in again.$note" : "Production $n is live for everyone. They need to log in again.$note"];
}
function job_transfer(array $p): array
{
    slot_need();
    $a = slot_active(); $o = 3 - $a;
    if (!file_exists(slot_flag("drain$o"))) throw new DeployFail('There is no transfer to finish.');
    DeployJob::step("Close Production $o", static function () use ($o) { slot_set_flag("drain$o", false); slot_state(['rollback' => $o]); });
    return ['message' => "Everyone is on Production $a. Production $o is free for the next release."];
}
function job_rollback(array $p): array
{
    slot_need();
    $a = slot_active(); $o = 3 - $a;
    if ((int) slot_state()['rollback'] !== $o) throw new DeployFail('There is no earlier version to go back to.');
    DeployJob::step("Test Production $o", static function () use ($o, $a) {
        $d = slot_dir($o);
        if (!is_file("$d/ITSM/user/index.php")) throw new DeployFail("Production $o has no code.");
        if (slot_v2($o)) slot_health($o, true);
        return 'ok';
    });
    DeployJob::step("Make Production $o live", static function () use ($a, $o) {
        slot_set_flag("drain$a", false); slot_set_flag("drain$o", false);
        slot_set_flag('active2', $o === 2);
        slot_state(['ready' => 0, 'rollback' => 0, 'switched_at' => time()]);
    });
    DeployJob::step('Test the live site', static fn() => slot_health($o, false));
    return ['message' => "Production $o is live again. Everyone needs to log in again. No data was removed."];
}
/* Preview cookie ng admin (2 oras) */
function job_preview(array $p): array
{
    slot_need();
    $n = 3 - slot_active();
    $t = bin2hex(random_bytes(16));
    slot_set_flag("preview-$t", true);
    return ['token' => $t, 'slot' => $n];
}
/* ---------------------------------------------------------------------------
 *  QUICK FIX: maliliit na ayos, diretso sa LIVE na production
 * ---------------------------------------------------------------------------
 *  ANO ITO : Ang mga file lang na nagbago mula sa version na live hanggang sa
 *            main ang pinapalitan sa live na production. Walang switch, walang
 *            banner, walang logout (nananatiling "live" ang slot).
 *            Para lang sa maliit na ayos: walang database change, hindi
 *            ginagalaw ang .htaccess / scripts / slot.php, at hanggang
 *            QUICK_MAX na file. Kung hindi pasok: gamitin ang Release.
 *  GAMIT   : quick_preflight() (check, walang binabago), job_quickfix()
 *  DATA    : git diff <live sha>..<main> ; backup ng lumang file sa
 *            backup_dir/quickfix/<petsa> (para maibalik kapag pumalya)
 *  OUTPUT  : Nagta-throw ng DeployFail kapag hindi puwede.
 * ------------------------------------------------------------------------- */
const QUICK_MAX = 40;
/* Kailangan ng buong Release (hindi "maliit") */
const QUICK_DENY = ['~(^|/)\.htaccess$~' => '.htaccess', '~^scripts/~' => 'scripts and migrations', '~^ITSM/shared/deploy/~' => 'deploy files'];
/* Hindi kinokopya (gaya ng Release): staging lang, data, at mga db loader */
function quick_skip(string $f): bool
{
    foreach (array_merge(STAGING_ONLY, SLOT_DATA) as $x) if ($f === $x || strncmp($f, "$x/", strlen($x) + 1) === 0) return true;
    return in_array($f, ['ITSM/includes/db.php', 'ITSM/user/includes/db.php'], true);
}
/* [file => 'A' | 'M' | 'D'] mula sa live hanggang sa bago */
function quick_files(string $from, string $to): array
{
    $p = explode("\0", rtrim(dp_git(['diff', '--name-status', '--no-renames', '-z', $from, $to]), "\0"));
    $o = [];
    for ($i = 0; $i + 1 < count($p); $i += 2) {
        $f = $p[$i + 1];
        if ($f === '' || quick_skip($f)) continue;
        $o[$f] = $p[$i][0] === 'D' ? 'D' : ($p[$i][0] === 'A' ? 'A' : 'M');
    }
    ksort($o);
    return $o;
}
function quick_preflight(bool $fetch): array
{
    slot_need();
    if ($fetch) dp_git(['fetch', '--quiet', '--prune', dp_conf('remote')], ['timeout' => 60, 'fail' => 'GitHub could not be reached.']);
    $a = slot_active(); $n = 3 - $a;
    $sha = trim(dp_git(['rev-parse', git_ref()]));
    $o = ['slot' => $a, 'sha' => $sha, 'subject' => trim(dp_git(['log', '-1', '--format=%s', $sha])), 'block' => [], 'warn' => [], 'ok' => [], 'files' => []];
    $live = slot_info($a)['sha'];
    if (!slot_v2($a)) $o['block'][] = "Production $a runs the old version (v1). Quick fix works only on v2 and up. Use Release.";
    elseif ($live === '' || !is_file(slot_dir($a) . '/release.manifest')) $o['block'][] = "Production $a was not released from the Control Panel. Use Release.";
    elseif ($live === $sha) $o['block'][] = "Production $a already runs this commit. Nothing to fix.";
    else {
        [, , $c] = dp_run(['git', 'merge-base', '--is-ancestor', $live, $sha], ['ok' => [0, 1, 128]]);
        if ($c !== 0) $o['block'][] = 'The commit running in production (' . substr($live, 0, 7) . ') is not part of main. Use Release.';
        else {
            $o['files'] = quick_files($live, $sha);
            // schema_boot.php: puwede kapag nasa database na ang lahat (walang DB diff); sa Release lang ito tumatakbo
            $dd = dp_schema_diff(dp_schema(dp_db('staging'), dp_db_conf('staging')['db']), dp_schema(dp_db('prod'), dp_db_conf('prod')['db']));
            $dbDone = !$dd['create'] && !$dd['sql'] && !$dd['review'];
            $deny = [];
            foreach (array_keys($o['files']) as $f) {
                if ($f === 'scripts/deploy/schema_boot.php' && $dbDone) { $o['ok'][] = 'schema_boot.php changed, but the database already has these changes'; continue; }
                foreach (QUICK_DENY as $re => $why) if (preg_match($re, $f)) $deny[$why][] = $f;
            }
            if (!$o['files']) $o['block'][] = 'No app files changed. Nothing to fix.';
            elseif (count($o['files']) > QUICK_MAX) $o['block'][] = count($o['files']) . ' files changed. Quick fix is for up to ' . QUICK_MAX . ' files. Use Release.';
            else $o['ok'][] = count($o['files']) . ' ' . (count($o['files']) === 1 ? 'file changes' : 'files change') . ' (from ' . (slot_info($a)['version'] ?: substr($live, 0, 7)) . ')';
            foreach ($deny as $why => $fs) $o['block'][] = "Changes $why (" . implode(', ', array_slice($fs, 0, 4)) . '). Use Release.';
        }
    }
    if (function_exists('sched_get') && sched_get()) $o['block'][] = 'A release is scheduled. Cancel it first.';
    $d = dp_schema_diff(dp_schema(dp_db('staging'), dp_db_conf('staging')['db']), dp_schema(dp_db('prod'), dp_db_conf('prod')['db']));
    $dbn = count($d['create']) + count($d['sql']) + count($d['review']);
    if ($dbn) $o['block'][] = "The database needs $dbn change" . ($dbn === 1 ? '' : 's') . '. Quick fix does not change the database. Use Release.';
    else $o['ok'][] = 'No database changes';
    // File na binago nang diretso sa live at papalitan ng fix
    $hot = array_values(array_intersect(slot_hot_edits($a), array_keys($o['files'])));
    if ($hot) $o['warn'][] = 'Edited directly in Production ' . $a . ' and will be replaced: ' . implode(', ', array_slice($hot, 0, 6)) . '.';
    // Ready na standby na walang fix: ibabalik sa standby (kapag ini-switch, mawawala ang fix)
    $st = slot_state();
    if ((int) $st['ready'] === $n && slot_head($n) !== $sha) $o['warn'][] = "Production $n has " . (slot_info($n)['version'] ?: 'a version') . " ready, without this fix. It goes back to standby. Release again later.";
    if (file_exists(slot_flag("drain$n"))) $o['ok'][] = "People still on Production $n are not changed";
    $s = git_status(false);
    if ($s['files']) $o['warn'][] = count($s['files']) . ' changed files on staging are not committed, so they are not in this fix.';
    $tags = tags_remote();
    $lv = release_log_version($sha);
    $at = release_tag_at($sha, $tags);
    $o['tag'] = $at;
    $o['version'] = $at !== '' ? $at : release_next_version($lv, $tags, $sha);
    $o['tags'] = array_keys($tags);
    if ($lv !== '' && $o['version'] !== $lv) $o['warn'][] = "The newest change log is $lv, but this fix is {$o['version']}. Add changelog-{$o['version']}.txt, so users see the right version in the app.";
    $o['ok'][] = 'Users stay logged in and see no message';
    return $o;
}
function job_quickfix_check(array $p): array { return DeployJob::step('Check the quick fix', static fn() => quick_preflight(true)); }

/* Ibalik ang mga file mula sa backup (kapag pumalya) */
function quick_restore(string $dir, string $bak, array $files): void
{
    foreach ($files as $f => $k) {
        if (is_file("$bak/code/$f")) { copy("$bak/code/$f", "$dir/$f.qf-tmp"); chmod("$dir/$f.qf-tmp", 0644); rename("$dir/$f.qf-tmp", "$dir/$f"); }
        elseif ($k === 'A' && is_file("$dir/$f")) unlink("$dir/$f");
    }
    foreach (['release.json', 'release.manifest'] as $x) if (is_file("$bak/$x")) { copy("$bak/$x", "$dir/$x"); chmod("$dir/$x", 0644); }
}
function job_quickfix(array $p): array
{
    $pf = DeployJob::step('Check the quick fix', static fn() => quick_preflight(true));
    if ($pf['block']) throw new DeployFail(implode(' ', $pf['block']));
    if (($p['sha'] ?? '') !== $pf['sha']) throw new DeployFail('GitHub has a newer commit than the one you reviewed. Check again.');
    if ($pf['warn'] && empty($p['ack'])) throw new DeployFail('Confirm the warnings first.');
    $a = $pf['slot']; $dir = slot_dir($a); $sha = $pf['sha']; $files = $pf['files'];
    $ver = trim((string) ($p['version'] ?? ''));
    DeployJob::step('Check the version', static function () use ($ver, $sha) {
        $t = tags_remote();
        release_check_version($ver, $sha, $t);
        $at = release_tag_at($sha, $t);
        if ($at !== '' && $at !== $ver) throw new DeployFail("This code is tagged $at on GitHub. Use $at.");
        return $ver;
    });
    if (slot_active() !== $a) throw new DeployFail('The live production changed. Open the panel again.');
    $put = array_keys(array_filter($files, static fn($k) => $k !== 'D'));
    $build = sys_get_temp_dir() . '/dpquick' . bin2hex(random_bytes(5));
    mkdir($build, 0755);
    try {
        DeployJob::step('Get the changed files from GitHub', static function () use ($build, $sha, $put) {
            if (!$put) return 'only removed files';
            $tar = "$build.tar";
            dp_git(array_merge(['archive', '--format=tar', '-o', $tar, $sha, '--'], $put), ['timeout' => 120]);
            dp_run(['tar', '-xf', $tar, '-C', $build]);
            unlink($tar);
            foreach ($put as $f) if (!is_file("$build/$f")) throw new DeployFail("$f was not found in the commit.");
            return count($put) . ' files';
        });
        DeployJob::step('Check PHP syntax', static function () use ($build, $put) {
            $c = 0;
            foreach ($put as $f) if (substr($f, -4) === '.php') { dp_run(['php', '-l', "$build/$f"], ['fail' => "PHP syntax error: $f"]); $c++; }
            return "$c files";
        });
        $bak = dp_conf('backup_dir') . '/quickfix/' . date('Ymd_His') . '_p' . $a;
        DeployJob::step('Back up the files that will change', static function () use ($dir, $bak, $files) {
            mkdir("$bak/code", 0700, true);
            foreach ($files as $f => $k) if (is_file("$dir/$f")) {
                if (!is_dir(dirname("$bak/code/$f"))) mkdir(dirname("$bak/code/$f"), 0700, true);
                copy("$dir/$f", "$bak/code/$f");
            }
            foreach (['release.json', 'release.manifest'] as $x) copy("$dir/$x", "$bak/$x");
            file_put_contents("$bak/files.json", json_encode($files, JSON_PRETTY_PRINT));
            return basename($bak);
        });
        try {
            DeployJob::step("Put the fix in Production $a", static function () use ($build, $dir, $files, $put, $sha, $pf, $p, $ver) {
                // 1) ilagay muna sa tabi (.qf-tmp), 2) palitan nang sabay-sabay (rename = buo agad)
                foreach ($put as $f) {
                    if (is_link("$dir/$f") || is_link(dirname("$dir/$f"))) throw new DeployFail("$f is a link in production. Use Release.");
                    if (!is_dir(dirname("$dir/$f"))) mkdir(dirname("$dir/$f"), 0755, true);
                    copy("$build/$f", "$dir/$f.qf-tmp");
                    chmod("$dir/$f.qf-tmp", 0644);
                }
                foreach ($put as $f) rename("$dir/$f.qf-tmp", "$dir/$f");
                foreach ($files as $f => $k) if ($k === 'D' && is_file("$dir/$f") && !is_link("$dir/$f")) unlink("$dir/$f");
                $man = json_decode((string) file_get_contents("$dir/release.manifest"), true) ?: [];
                foreach ($files as $f => $k) {
                    unset($man[$f]);
                    if ($k !== 'D' && preg_match('~(\.(php|js|css)|(^|/)\.htaccess)$~', $f)) $man[$f] = sha1_file("$dir/$f");
                }
                file_put_contents("$dir/release.manifest", json_encode($man));
                file_put_contents("$dir/release.json", json_encode(['sha' => $sha, 'subject' => $pf['subject'], 'version' => $ver, 'at' => time(), 'by' => (string) ($p['_by_name'] ?? ''), 'quick' => count($files)], JSON_UNESCAPED_UNICODE));
                chmod("$dir/release.json", 0644); chmod("$dir/release.manifest", 0644);
                return count($put) . ' replaced or added, ' . (count($files) - count($put)) . ' removed';
            });
            DeployJob::step('Test the live site', static fn() => slot_health($a, false));
        } catch (Throwable $e) {
            DeployJob::step('Put back the old files', static function () use ($dir, $bak, $files) { quick_restore($dir, $bak, $files); foreach (array_keys($files) as $f) @unlink("$dir/$f.qf-tmp"); });
            throw new DeployFail($e->getMessage() . ' The old files are back. Users were not affected.');
        }
        $n = 3 - $a;
        if ((int) slot_state()['ready'] === $n && slot_head($n) !== $sha) slot_state(['ready' => 0]);
        $note = '';
        try { $t = DeployJob::step('Create the version tag', static fn() => release_tag($a)); $note = " Version tag: $t."; }
        catch (Throwable $e) { $note = ' The fix is live, but the version tag was not created. Use Add version tag.'; }
        return ['message' => "The fix is live in Production $a ($ver). Users stayed logged in.$note Backup: " . basename($bak)];
    } finally { dp_run(['rm', '-rf', '--', $build]); }
}
function slots_tidy(): void
{
    if (!slot_ready()) return;
    foreach (glob(slot_flag('preview-*')) ?: [] as $f) if (time() - (int) @filemtime($f) > 7200) @unlink($f);
    $hub = slot_dir(slot_active()) . '/scripts/realtime_hub.sh';                                // realtime ng production
    if (is_file($hub) && is_file(slot_dir(slot_active()) . '/.realtime/config.php')) { try { dp_run(['bash', $hub, 'ensure'], ['timeout' => 15, 'ok' => [0, 1]]); } catch (Throwable $e) {} }
}
