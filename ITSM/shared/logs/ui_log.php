<?php
/*
 * ============================================================================
 *  UI LOG  (bawat galaw ng user sa screen -> Logs)
 * ============================================================================
 *  ANO ITO : Tinatanggap ang mga naka-batch na galaw mula sa
 *            assets/js/ui_tracker.js at ginagawang detalyadong user log:
 *              click      -> clicked the "Save" button (pop-up "Edit credential") on "Inventory › Credentials"
 *              input      -> changed "Username" from "a" to "b" ...
 *              select     -> selected "Network" in "Category" (was "Uncategorized") ...
 *              check      -> ticked / unticked "Remember me" ...
 *              search     -> searched for "abc" in "Search logs" ...
 *              submit     -> submitted the form "Edit credential" ...
 *              validation -> got a form error on "Username": "Enter a username." ...
 *              message    -> was shown the message "Saved." ...
 *              open       -> opened the pop-up "Edit credential" ...
 *            Ang sikretong value (password, token, ...) ay HINDI ipinapadala
 *            ng browser; dito ay tinatakpan pa rin bilang dagdag na ingat.
 *
 *  GAMIT   : POST index.php?ajax=ui_log   (admin at user portal; naka-login lang)
 *            events = JSON [ { t, label, kind, field, from, to, ctx, page, at }, ... ]
 *
 *  DATA    : shared/helpers/logger.php (log_activity)
 *  OUTPUT  : HTTP 204 (walang laman)
 * ============================================================================
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_SESSION['user_id'])) {
    http_response_code(204);
    exit;
}
$events = json_decode((string) ($_POST['events'] ?? ''), true);
if (!is_array($events)) {
    http_response_code(204);
    exit;
}

$cut = static fn($v, int $n = 200) => itsm_log_cut(preg_replace('/\s+/u', ' ', trim((string) (is_scalar($v) ? $v : ''))), $n);
$q   = static fn($v) => '"' . $v . '"';
$secretWord = '/pass|pwd|token|secret|otp|csrf|api_?key|hash|salt/i';

$levels = ['validation' => 'warning', 'message' => 'info'];
foreach (array_slice($events, 0, 60) as $ev) {
    if (!is_array($ev)) continue;
    $t     = (string) ($ev['t'] ?? '');
    $label = $cut($ev['label'] ?? '', 120);
    $field = $cut($ev['field'] ?? '', 120);
    $kind  = $cut($ev['kind'] ?? '', 30);
    $from  = $cut($ev['from'] ?? '', 300);
    $to    = $cut($ev['to'] ?? '', 300);
    $ctx   = $cut($ev['ctx'] ?? '', 120);
    $page  = $cut($ev['page'] ?? '', 120);
    $at    = $cut($ev['at'] ?? '', 30);
    if (preg_match($secretWord, $field . ' ' . ($ev['name'] ?? ''))) { $from = $from !== '' ? '(hidden)' : ''; $to = $to !== '' ? '(hidden)' : ''; }

    $where = ($ctx !== '' ? ' (' . $ctx . ')' : '') . ($page !== '' ? ' on the ' . $q($page) . ' page' : '');
    $show  = static fn($v) => $v === '' ? '(blank)' : '"' . $v . '"';
    $level = 'info';
    switch ($t) {
        case 'click':
            if ($label === '') continue 2;
            $desc = 'clicked the ' . $q($label) . ' ' . ($kind !== '' ? $kind : 'button') . $where;
            break;
        case 'input':
            $desc = 'changed ' . $q($field ?: 'a field') . ' from ' . $show($from) . ' to ' . $show($to) . $where;
            break;
        case 'select':
            $desc = 'selected ' . $show($to) . ' in ' . $q($field ?: 'a dropdown') . ($from !== '' ? ' (was ' . $show($from) . ')' : '') . $where;
            break;
        case 'check':
            $desc = ($to === 'on' ? 'ticked ' : 'unticked ') . $q($field ?: 'a checkbox') . $where;
            break;
        case 'radio':
            $desc = 'chose ' . $show($to) . ' for ' . $q($field ?: 'an option') . $where;
            break;
        case 'file':
            $desc = 'picked the file(s) ' . $show($to) . ' for ' . $q($field ?: 'an upload') . $where;
            break;
        case 'search':
            $desc = ($to === '' ? 'cleared the search in ' : 'searched for ' . $show($to) . ' in ') . $q($field ?: 'search') . $where;
            break;
        case 'submit':
            $desc = 'submitted the form ' . $q($label ?: 'form') . $where;
            break;
        case 'js_error':                                            // page_nav.js: error ng script pagkatapos lumipat ng page (kaya nag-reload)
            $level = 'error';
            $desc = 'had a page script error (the page reloaded): ' . $show($to) . $where;
            break;
        case 'validation':
            $level = 'warning';
            $desc = 'got a form error on ' . $q($field ?: 'a field') . ': ' . $show($to) . $where;
            break;
        case 'message':
            $lv = (string) ($ev['level'] ?? '');
            $level = $lv === 'danger' || $lv === 'error' ? 'error' : ($lv === 'warning' ? 'warning' : 'info');
            $desc = 'was shown the message ' . $show($to) . $where;
            break;
        case 'open':
            $desc = 'opened the pop-up ' . $q($label ?: 'pop-up') . ($page !== '' ? ' on the ' . $q($page) . ' page' : '');
            break;
        default:
            continue 2;
    }
    $key    = preg_replace('/[^a-z0-9_\/-]/i', '', (string) ($ev['key'] ?? ''));
    $module = $key !== '' ? explode('/', $key)[0] : 'ui';
    log_activity($t === 'click' ? 'click' : ($t === 'message' ? 'ui_message' : $t), $module, $desc,
        array_filter(['event' => $t, 'element' => $kind, 'label' => $label, 'field' => $field, 'from' => $from, 'to' => $to,
                      'context' => $ctx, 'page' => $page, 'url' => $cut($ev['url'] ?? '', 300), 'time_in_browser' => $at],
                     static fn($v) => $v !== ''), $level);
}
http_response_code(204);
