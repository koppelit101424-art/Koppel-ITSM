<?php
/*
 * ============================================================================
 *  CHANGE LOGS - LISTAHAN AT LAMAN
 * ============================================================================
 *  ANO ITO : Dalawang column ng Change Logs pop-up: versions (kaliwa) at laman (kanan).
 *  GAMIT   : echo changelog_view_html(changelog_load('admin'), 'admin', $canEdit);
 *            (changelog_modal.php ; changelog_api.php pagkatapos mag-save)
 *  DATA    : changelog_load()
 *  OUTPUT  : HTML ng .cl-layout
 * ============================================================================
 */
require_once __DIR__ . '/helpers/changelog.php';

function changelog_view_html(array $versions, string $portal, bool $canEdit = false): string
{
    $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $upd = static fn(array $x, string $cls, string $more) => $x['update'] === '' ? '' : '<span class="cl-upd cl-upd-' . strtolower($x['update']) . $cls . '">' . $e($x['update']) . $more . '</span>';
    $side = $main = '';
    foreach ($versions as $i => $x) {
        $on = $i === 0 ? ' active' : '';
        $side .= '<button type="button" class="cl-ver' . $on . '" role="tab" data-cl="' . $i . '" data-version="' . $e($x['version']) . '" aria-selected="' . ($i === 0 ? 'true' : 'false') . '">'
            . '<span class="cl-ver-no">' . $e($x['version']) . '</span>' . ($i === 0 ? '<span class="cl-ver-latest">Latest</span>' : '') . $upd($x, '', '')
            . '<span class="cl-ver-title">' . $e($x['title']) . '</span><span class="cl-ver-date">' . $e(changelog_date($x, 'M j, Y', 'M j, Y g:i A')) . '</span></button>';
        $main .= '<div class="cl-pane' . $on . '" role="tabpanel" data-cl="' . $i . '"><h5>' . $e($x['title']) . '</h5>'
            . '<div class="cl-pane-meta">' . $e($x['version']) . ' &middot; ' . $e(changelog_date($x, 'F j, Y', 'F j, Y g:i A')) . ($x['update'] !== '' ? ' &middot; ' . $upd($x, ' ms-0', ' update') : '') . '</div>';
        foreach ($x['sections'] as $s) {
            [$class, $icon] = changelog_badge($s['label']);
            $main .= '<span class="cl-badge ' . $class . '"><i class="fas ' . $icon . '"></i>' . $e($s['label']) . '</span>' . changelog_items_html($s['items'], $canEdit);
        }
        $main .= '</div>';
    }
    if (!$versions) $main = '<div class="cl-empty">' . ($portal === 'user' ? 'Nothing new yet.' : 'No change logs yet.') . '</div>';
    return '<div class="cl-layout"><div class="cl-side" role="tablist" aria-label="Versions">' . $side . '</div><div class="cl-main">' . $main . '</div></div>';
}
