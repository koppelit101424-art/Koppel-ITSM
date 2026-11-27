<?php
/*
 * ============================================================================
 *  USERS - DATA + ROW HTML
 * ============================================================================
 *  ANO ITO : Iisang pinanggagalingan ng:
 *              user_types()         -> user, agent, manager, admin
 *              user_lists($conn)    -> pagpipilian (company, department,
 *                                      position, area) para sa filter at form
 *              user_row_html($r)    -> isang <tr> ng Users table (ginagamit
 *                                      ng page at ng AJAX pagka-save)
 *              user_extras($conn, $id?) -> dagdag na positions / departments
 *                                      (para sa permissions lang; perm_user_role_tb,
 *                                      perm_user_dept_tb)
 *              user_history($conn, $id) -> ilang record ang nakakabit sa user
 *                                      (para sa harang ng Delete)
 *
 *  GAMIT   : require_once __DIR__ . '/user_data.php';
 *            (admin/organization/users.php, includes/user_api.php)
 *
 *  DATA    : user_tb, master_file_deptlist, transaction_tb, ticket_tb,
 *            request_tb, purch_request_tb, user_desktop_tb, request_recommendations
 *
 *  OUTPUT  : Mga function lang.
 *
 *  PAALALA : Ang user_tb.date_hired ay may "ON UPDATE CURRENT_TIMESTAMP".
 *            Kaya LAHAT ng UPDATE sa user_tb ay dapat may "date_hired = date_hired"
 *            (o bagong petsa), kung hindi ay mapapalitan ito ng petsa ngayon.
 * ============================================================================
 */
require_once __DIR__ . '/../../../shared/helpers/text_utf8.php';   // ñ / é: tamang UTF-8

if (!function_exists('user_row_html')) {

    function user_types(): array
    {
        return ['user' => 'User', 'agent' => 'Agent', 'manager' => 'Manager', 'admin' => 'Admin'];
    }

    /* Mga company: ang laging nandiyan + ang nasa user_tb */
    function user_companies(mysqli $conn): array
    {
        $list = ['Koppel Inc.', 'HIMC', 'HEEC', 'HI-AIRE', 'Others'];
        $res = $conn->query("SELECT DISTINCT TRIM(company) FROM user_tb WHERE TRIM(company) <> '' ORDER BY 1");
        while ($res && [$c] = $res->fetch_row()) { $c = itsm_utf8($c); if (!in_array($c, $list, true)) $list[] = $c; }
        return $list;
    }

    /* Pagpipilian ng filter at form:
       [company => [...], department => [...], position => [...], area => [...],
        counts => [department => [lower => bilang], position => [...], area => [...]]]
       Bilang = ilang user ang may ganito sa account; kasama ang mga idinagdag sa
       Permissions page (0 user) para mapili rin. */
    function user_lists(mysqli $conn): array
    {
        $out = ['company' => user_companies($conn), 'counts' => []];
        foreach (['department', 'position', 'area'] as $col) {
            $vals = [];
            $cnt  = [];
            $res = $conn->query("SELECT TRIM($col), COUNT(*) FROM user_tb WHERE TRIM($col) <> '' GROUP BY TRIM($col)");
            while ($res && [$v, $n] = $res->fetch_row()) {
                $v = itsm_utf8($v);
                $k = mb_strtolower($v);
                $vals[$k] ??= $v;
                $cnt[$k] = ($cnt[$k] ?? 0) + (int) $n;
            }
            $more = [];
            if ($col === 'department') $more[] = "SELECT TRIM(dept_name) FROM master_file_deptlist WHERE TRIM(dept_name) <> ''";
            if ($col !== 'area') $more[] = "SELECT TRIM(name) FROM perm_subject_tb WHERE scope = '$col'";     // idinagdag sa Permissions
            foreach ($more as $sql) {
                $res = @$conn->query($sql);
                while ($res && [$v] = $res->fetch_row()) { $v = itsm_utf8($v); $vals[mb_strtolower($v)] ??= $v; }
            }
            foreach ($vals as $k => $v) if (perm_is_blank_name($v)) unset($vals[$k]);
            natcasesort($vals);
            $out[$col] = array_values($vals);
            $out['counts'][$col] = $cnt;
        }
        return $out;
    }

    /* Blangko / N/A na pangalan (hindi grupo) */
    function perm_is_blank_name(string $v): bool
    {
        return in_array(strtolower(trim($v)), ['', 'n/a', 'na', '-', 'none'], true);
    }

    /* Dagdag na positions / departments (permissions lang): [user_id => ['pos' => [...], 'dept' => [...]]] */
    function user_extras(mysqli $conn, ?int $id = null): array
    {
        $out = [];
        if (function_exists('perm_schema')) perm_schema($conn);
        foreach (['pos' => 'SELECT user_id, TRIM(role_name) FROM perm_user_role_tb', 'dept' => 'SELECT user_id, TRIM(dept_name) FROM perm_user_dept_tb'] as $k => $sql) {
            $res = @$conn->query($sql . ($id !== null ? ' WHERE user_id = ' . (int) $id : '') . ' ORDER BY 2');
            while ($res && [$uid, $n] = $res->fetch_row()) $out[(int) $uid][$k][] = itsm_utf8($n);
        }
        return $out;
    }

    /* Petsa (Y-m-d) o '' */
    function user_ymd($v): string
    {
        $v = trim((string) $v);
        if ($v === '' || str_starts_with($v, '0000')) return '';
        $t = strtotime($v);
        return $t ? date('Y-m-d', $t) : '';
    }

    /* Inisyal para sa avatar ("Juan Dela Cruz" -> "JC") */
    function user_initials(string $name): string
    {
        $p = preg_split('/[\s,]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$p) return '?';
        return strtoupper(mb_substr($p[0], 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
    }

    /*
     * ------------------------------------------------------------------------
     *  user_row_html()
     * ------------------------------------------------------------------------
     *  Mga column (dapat tugma sa <thead> ng users.php at COL sa users.js):
     *    0 ☐ | 1 ID (nakatago) | 2 Name (+ Employee ID sa ilalim) | 3 Emp ID (expand) | 4 Email (expand)
     *    5 Position | 6 Department | 7 Company | 8 Area (expand) | 9 Type (expand)
     *    10 Date Hired (expand) | 11 Status | 12 ⋮ | 13 Search (nakatago)
     * ------------------------------------------------------------------------
     */
    function user_row_html(array $r, bool $showActions): string
    {
        $r = itsm_utf8_deep($r);                                      // latin1 na koneksyon: ayusin ang ñ / é
        $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE);
        $id   = (int) $r['user_id'];
        $name = trim((string) $r['fullname']);
        $emp  = trim((string) $r['emp_id']);
        $mail = trim((string) $r['email']);
        $pos  = trim((string) $r['position']);
        $dept = trim((string) $r['department']);
        $comp = trim((string) $r['company']);
        $area = trim((string) $r['area']);
        $type = strtolower(trim((string) $r['user_type']));
        $hired = user_ymd($r['date_hired'] ?? '');
        $resigned = user_ymd($r['date_resigned'] ?? '');
        $active = (int) $r['is_active'] === 1;
        $status = !$active ? 'disabled' : ($resigned !== '' ? 'resigned' : 'active');
        $typeLabel = user_types()[$type] ?? ucfirst($type);
        $dash = '<span class="usr-none">—</span>';
        $hue = abs(crc32($name)) % 360;

        $h  = '<tr class="usr-row" data-id="' . $id . '" data-name="' . $e($name) . '" data-company="' . $e($comp) . '"'
            . ' data-department="' . $e($dept) . '" data-area="' . $e($area) . '" data-type="' . $e($type) . '"'
            . ' data-status="' . $status . '" data-hired="' . $e($hired) . '" data-has-email="' . ($mail !== '' ? 1 : 0) . '">';
        $h .= '<td class="inv-check-cell"><input type="checkbox" class="form-check-input usr-row-check" value="' . $id . '" aria-label="Select ' . $e($name) . '"></td>';
        $h .= '<td>' . $id . '</td>';
        $h .= '<td data-order="' . $e(strtolower($name)) . '"><div class="usr-name-cell">'
            . '<span class="usr-avatar" style="--h:' . $hue . '" aria-hidden="true">' . $e(user_initials($name)) . '</span>'
            . '<span class="usr-name-text"><span class="usr-name">' . $e($name) . '</span>'
            . '<span class="usr-sub">' . ($emp !== '' ? $e($emp) : 'No Emp ID') . '</span></span></div></td>';   // Pangalan + Employee ID lang
        $h .= '<td class="inv-xcol usr-mono" data-order="' . $e(strtolower($emp)) . '">' . ($emp !== '' ? $e($emp) : $dash) . '</td>';
        $h .= '<td class="inv-xcol" data-order="' . $e(strtolower($mail)) . '">' . ($mail !== '' ? '<a href="mailto:' . $e($mail) . '" class="usr-mail">' . $e($mail) . '</a>' : $dash) . '</td>';
        // +N = iba pang positions / departments (para sa permissions lang); listahan sa tooltip
        $side = static function (array $list, string $what) use ($e): string {
            if (!$list) return '';
            return ' <span class="usr-more-pill" title="' . $e('Also assigned (permissions only): ' . implode(', ', $list)) . '"'
                 . ' aria-label="' . $e(count($list) . ' more ' . $what . (count($list) > 1 ? 's' : '')) . '">+' . count($list) . '</span>';
        };
        $xPos  = (array) ($r['extra_pos'] ?? []);
        $xDept = (array) ($r['extra_dept'] ?? []);
        $h .= '<td data-order="' . $e(strtolower($pos)) . '">' . ($pos !== '' ? $e($pos) : $dash) . $side($xPos, 'position') . '</td>';
        $h .= '<td data-order="' . $e(strtolower($dept)) . '">' . ($dept !== '' ? $e($dept) : $dash) . $side($xDept, 'department') . '</td>';
        $h .= '<td data-order="' . $e(strtolower($comp)) . '">' . ($comp !== '' ? '<span class="usr-comp">' . $e($comp) . '</span>' : $dash) . '</td>';
        $h .= '<td class="inv-xcol" data-order="' . $e(strtolower($area)) . '">' . ($area !== '' ? $e($area) : $dash) . '</td>';
        $h .= '<td class="inv-xcol" data-order="' . $e($type) . '"><span class="usr-type usr-type-' . $e($type) . '">' . $e($typeLabel) . '</span></td>';
        $h .= '<td class="inv-xcol" data-order="' . $e($hired) . '">' . ($hired !== '' ? date('M j, Y', strtotime($hired)) : $dash) . '</td>';
        $h .= '<td data-order="' . ['active' => 1, 'resigned' => 2, 'disabled' => 3][$status] . '">'
            . '<span class="usr-status usr-status-' . $status . '"' . ($resigned !== '' ? ' title="Resigned ' . $e(date('M j, Y', strtotime($resigned))) . '"' : '') . '>'
            . ['active' => 'Active', 'resigned' => 'Resigned', 'disabled' => 'Disabled'][$status] . '</span></td>';
        // ⋮ Mga action (naka-gray kapag walang permission: data-perm)
        $h .= '<td class="usr-act-cell"><div class="dropdown">'
            . '<button type="button" class="usr-ico usr-more" data-bs-toggle="dropdown" data-bs-boundary="viewport" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="Actions for ' . $e($name) . '" title="Actions"><i class="bi bi-three-dots-vertical"></i></button>'
            . '<ul class="dropdown-menu dropdown-menu-end shadow-sm usr-menu">'
            . '<li><button type="button" class="dropdown-item usr-act-profile"><i class="bi bi-person-circle me-2"></i>View profile</button></li>'
            . ($showActions
                ? '<li><hr class="dropdown-divider"></li>'
                  . '<li><button type="button" data-perm="users.edit" class="dropdown-item usr-act-edit"><i class="bi bi-pencil me-2"></i>Edit</button></li>'
                  . '<li><button type="button" data-perm="users.password" class="dropdown-item usr-act-pw"><i class="bi bi-key me-2"></i>Change password</button></li>'
                  . '<li><button type="button" data-perm="users.edit" class="dropdown-item usr-act-status"><i class="bi ' . ($active ? 'bi-person-slash' : 'bi-person-check') . ' me-2"></i>' . ($active ? 'Disable account' : 'Enable account') . '</button></li>'
                  . '<li><hr class="dropdown-divider"></li>'
                  . '<li><button type="button" data-perm="users.delete" class="dropdown-item text-danger usr-act-delete"><i class="bi bi-trash me-2"></i>Delete</button></li>'
                : '')
            . '</ul></div></td>';
        $h .= '<td>' . $e($typeLabel . ' ' . $status . ' ' . $hired . ' ' . implode(' ', $xPos) . ' ' . implode(' ', $xDept)) . '</td>';
        return $h . '</tr>';
    }

    /* Ilang record ang nakakabit sa user: [label => bilang] (bilang > 0 lang) */
    function user_history(mysqli $conn, int $id): array
    {
        $checks = [
            'items still issued / borrowed' => "SELECT COUNT(*) FROM transaction_tb WHERE user_id = ? AND action IN ('issued','borrowed')",
            'issuance records'              => "SELECT COUNT(*) FROM transaction_tb WHERE user_id = ?",
            'tickets'                       => "SELECT COUNT(*) FROM ticket_tb WHERE user_id = ?",
            'IT LMR requests'               => "SELECT COUNT(*) FROM request_tb WHERE user_id = ? OR created_by = ?",
            'purchase requests'             => "SELECT COUNT(*) FROM purch_request_tb WHERE user_id = ? OR created_by = ?",
            'desktop assignments'           => "SELECT COUNT(*) FROM user_desktop_tb WHERE user_id = ?",
            'IT LMR recommendations'        => "SELECT COUNT(*) FROM request_recommendations WHERE recommended_by = ?",
        ];
        $out = [];
        foreach ($checks as $label => $sql) {
            $st = $conn->prepare($sql);
            if (!$st) continue;
            substr_count($sql, '?') === 2 ? $st->bind_param('ii', $id, $id) : $st->bind_param('i', $id);
            $st->execute();
            $n = (int) $st->get_result()->fetch_row()[0];
            $st->close();
            if ($n > 0) $out[$label] = $n;
        }
        return $out;
    }
}
