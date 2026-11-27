<?php
/*
 * ============================================================================
 *  DESKTOP ROW
 * ============================================================================
 *  ANO ITO : Iisang pinagmumulan ng query at HTML ng isang row sa Desktops
 *            table. Ginagamit ng page (desktops.php) at ng mga AJAX save,
 *            kaya pareho ang itsura ng row pagka-load at pagka-save.
 *
 *  GAMIT   : require_once __DIR__ . '/desktop_row.php';
 *              $sql  = desktop_base_sql() . ' WHERE d.desktop_id = ?';
 *              echo desktop_row_html($row);
 *              $html = desktop_row_html_by_id($conn, 5);
 *
 *  DATA    : desktop_tb, desktop_area_tb, user_desktop_tb, user_tb,
 *            qr_desktop_tb
 *
 *  OUTPUT  : SQL string / HTML ng <tr> (lahat ng detalye ay nasa data-*,
 *            para sa Details pop-up, Export CSV at search)
 * ============================================================================
 */

if (!function_exists('desktop_base_sql')) {

    /**
     * SELECT ng desktop + area + naka-assign na user + QR.
     * Walang WHERE / ORDER BY para madagdagan ng tumatawag.
     */
    function desktop_base_sql(): string
    {
        return "
            SELECT
                d.*,
                a.area        AS area_name,
                u.user_id,
                u.fullname    AS user_name,
                u.position    AS user_position,
                u.department  AS user_department,
                q.qr_code_path
            FROM desktop_tb d
            LEFT JOIN desktop_area_tb a  ON d.desktop_area_id = a.desktop_area_id
            LEFT JOIN user_desktop_tb ud ON d.desktop_id = ud.desktop_id
            LEFT JOIN user_tb u          ON ud.user_id = u.user_id
            LEFT JOIN qr_desktop_tb q    ON d.desktop_id = q.desktop_id
        ";
    }

    /**
     * HTML ng isang <tr>.
     * Mga column: select | id* | qr | user | department | position | pc |
     *             area X | cpu X | ram X | rom X | ip X | mac X | area* | specs*
     * (* = nakatago; ginagamit sa sort, area filter at search)
     * (X = Expand lang, class inv-xcol; tingnan ang table_view_mode.js)
     */
    function desktop_row_html(array $row): string
    {
        $e  = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
        $id = (int) $row['desktop_id'];

        $data = [
            'id'          => $id,
            'area'        => $row['area_name'] ?? '',
            'area-id'     => $row['desktop_area_id'] ?? '',
            'qr'          => $row['qr_code_path'] ?? '',
            'user-id'     => $row['user_id'] ?? '',
            'user'        => $row['user_name'] ?? '',
            'department'  => $row['user_department'] ?? '',
            'position'    => $row['user_position'] ?? '',
            'cpu'         => $row['cpu'] ?? '',
            'ram'         => $row['ram'] ?? '',
            'rom'         => $row['rom_w_serial'] ?? '',
            'motherboard' => $row['motherboard'] ?? '',
            'monitor'     => $row['monitor_w_serial'] ?? '',
            'ip'          => $row['ip_address'] ?? '',
            'mac'         => $row['mac_address'] ?? '',
            'computer'    => $row['computer_name'] ?? '',
            'windows-key' => $row['windows_key'] ?? '',
            'keyboard'    => $row['keyboard'] ?? '',
            'mouse'       => $row['mouse'] ?? '',
            'avr'         => $row['avr'] ?? '',
            'antivirus'   => $row['antivirus'] ?? '',
            'tag'         => $row['tag_number'] ?? '',
            'remarks'     => $row['remarks'] ?? '',
        ];
        $attrs = '';
        foreach ($data as $k => $v) {
            $attrs .= ' data-' . $k . '="' . $e($v) . '"';
        }

        // QR
        $qr = $row['qr_code_path'] ?? '';
        $qrCell = $qr !== ''
            ? '<a href="inventory/qrcodes/' . $e($qr) . '" target="_blank" class="dt-stop dsk-qr-link" title="View QR">'
              . '<img src="inventory/qrcodes/' . $e($qr) . '" alt="QR" loading="lazy"></a>'
            : '<span class="inv-muted">No QR</span>';

        // User (link papunta sa assets ng user)
        $userCell = !empty($row['user_id'])
            ? '<a href="index.php?page=organization/includes/user_assets&user_id=' . (int) $row['user_id']
              . '" class="dsk-user dt-stop">' . $e($row['user_name']) . '</a>'
            : '<span class="dsk-unassigned">Unassigned</span>';

        $dash = '<span class="inv-muted">—</span>';
        $dept = trim((string) ($row['user_department'] ?? ''));
        $pos  = trim((string) ($row['user_position'] ?? ''));
        $pc   = trim((string) ($row['computer_name'] ?? ''));
        $orDash = static fn($v) => trim((string) $v) !== '' ? $e($v) : $dash;

        // Para sa search: specs na hindi nakikita sa table
        $specs = implode(' ', array_filter([
            $row['cpu'] ?? '', $row['ram'] ?? '', $row['ip_address'] ?? '', $row['mac_address'] ?? '',
            $row['tag_number'] ?? '', $row['windows_key'] ?? '', $row['monitor_w_serial'] ?? '',
            $row['rom_w_serial'] ?? '', $row['remarks'] ?? '',
        ]));

        return '<tr class="desktop-row"' . $attrs . '>'
            . '<td class="inv-check-cell"><input type="checkbox" class="form-check-input dsk-row-check" value="' . $id . '" aria-label="Select desktop"></td>'
            . '<td>' . $id . '</td>'
            . '<td class="inv-qr">' . $qrCell . '</td>'
            . '<td>' . $userCell . '</td>'
            . '<td>' . ($dept !== '' ? $e($dept) : $dash) . '</td>'
            . '<td class="dsk-trunc" title="' . $e($pos) . '">' . ($pos !== '' ? $e($pos) : $dash) . '</td>'
            . '<td><span class="inv-code">' . ($pc !== '' ? $e($pc) : '—') . '</span></td>'
            // Expand lang (inv-xcol): Area, CPU, RAM, ROM, IP, MAC
            . '<td class="inv-xcol">' . $orDash($row['area_name'] ?? '') . '</td>'
            . '<td class="inv-xcol">' . $orDash($row['cpu'] ?? '') . '</td>'
            . '<td class="inv-xcol">' . $orDash($row['ram'] ?? '') . '</td>'
            . '<td class="inv-xcol">' . $orDash($row['rom_w_serial'] ?? '') . '</td>'
            . '<td class="inv-xcol inv-code">' . $orDash($row['ip_address'] ?? '') . '</td>'
            . '<td class="inv-xcol inv-code">' . $orDash($row['mac_address'] ?? '') . '</td>'
            . '<td>' . $e($row['area_name'] ?? '') . '</td>'
            . '<td>' . $e($specs) . '</td>'
            . '</tr>';
    }

    /**
     * Kunin ulit ang isang desktop at ibalik ang <tr> nito ('' kapag wala).
     */
    function desktop_row_html_by_id(mysqli $conn, int $desktopId): string
    {
        $stmt = $conn->prepare(desktop_base_sql() . ' WHERE d.desktop_id = ?');
        $stmt->bind_param('i', $desktopId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? desktop_row_html($row) : '';
    }

    /**
     * Sagot na JSON para sa mga desktop AJAX endpoint, tapos exit.
     * Tinatapon muna ang ligaw na output para malinis na JSON lang.
     */
    function desktop_respond(array $data, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
