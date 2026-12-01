<?php
/*
 * ============================================================================
 *  ITEM INSERT (iisang paraan ng pagdagdag ng item)
 * ============================================================================
 *  ANO ITO : Nagdadagdag ng isang unit sa item_tb kasama ang QR (qr_tb + PNG)
 *            at specs (laptop / system unit / tablet). Ginagamit ng:
 *              - crud/add_item_sql.php   (luma: isang item, Copy, Scanner)
 *              - crud/add_items_bulk.php (bago: isa o maraming unit / group)
 *
 *  GAMIT   : require_once __DIR__ . '/item_insert.php';
 *            $r = item_insert($conn, [
 *                'name' => 'Keyboard', 'brand' => 'Logitech', 'model' => 'K120',
 *                'serial' => 'SN1', 'description' => '', 'quantity' => 1,
 *                'date_received' => '2026-11-27', 'type_id' => 2,
 *                'date_purchased' => '2026-11-20',            // '' = hindi alam
 *                'condition_id' => 1, 'group_id' => 5,        // null = mag-isa
 *                'specs' => ['cpu' => ...] ], $writeQrFile);
 *            item_write_qr($itemId);   // PNG lang (hal. pagkatapos ng COMMIT)
 *
 *  DATA    : item_tb, qr_tb, laptop_pc_specs, phpqrcode
 *  OUTPUT  : ['ok' => true, 'item_id' => 12, 'item_code' => 'KEY1234003']
 *            ['ok' => false, 'error' => 'Serial Number already exists.']
 *            (walang die() / redirect; hindi nagbabasa ng $_POST)
 * ============================================================================
 */
require_once __DIR__ . '/serial_helper.php';
require_once __DIR__ . '/item_purchased.php';

if (!function_exists('item_insert')) {

    /* Laman ng QR: link sa item (parehong format ng dati) */
    function item_qr_value(int $itemId): string
    {
        return 'http://115.88.1.63/koppel-itsm/ITSM/admin/item_view.php?id=' . $itemId;
    }

    /* Item na may Specifications (parehong tuntunin ng dati) */
    function item_has_specs_name(string $name): bool
    {
        $n = strtolower($name);
        return strpos($n, 'laptop') !== false || strpos($n, 'system unit') !== false || strpos($n, 'tablet') !== false;
    }

    /* Gumawa ng PNG ng QR: inventory/qrcodes/item_<id>.png */
    function item_write_qr(int $itemId): bool
    {
        require_once __DIR__ . '/../../../phpqrcode/qrlib.php';
        $folder = __DIR__ . '/../qrcodes/';
        if (!is_dir($folder)) {
            @mkdir($folder, 0777, true);
        }
        QRcode::png(item_qr_value($itemId), $folder . 'item_' . $itemId . '.png', QR_ECLEVEL_L, 5);
        return is_file($folder . 'item_' . $itemId . '.png');
    }

    /*
     * Code: unang 3 letra ng item + huling 4 ng serial (o 0000) + bilang ng
     * kaparehong item (2 digit). Hal. "KEY1234" + "03".
     */
    function item_make_code(mysqli $conn, string $name, string $serial): string
    {
        $prefix = strtoupper(substr($name, 0, 3));
        $last4  = item_has_serial($serial) ? substr($serial, -4) : '0000';
        $s = $conn->prepare('SELECT COUNT(*) FROM item_tb WHERE LOWER(name) = LOWER(?)');
        $s->bind_param('s', $name);
        $s->execute();
        $count = (int) $s->get_result()->fetch_row()[0] + 1;
        $s->close();
        return $prefix . $last4 . str_pad((string) $count, 2, '0', STR_PAD_LEFT);
    }

    function item_insert(mysqli $conn, array $d, bool $writeQrFile = true): array
    {
        $name   = trim((string) ($d['name'] ?? ''));
        $brand  = trim((string) ($d['brand'] ?? ''));
        $model  = trim((string) ($d['model'] ?? ''));
        $serial = item_normalize_serial($d['serial'] ?? '');
        $desc   = (string) ($d['description'] ?? '');
        $qty    = (int) ($d['quantity'] ?? 1);
        $date   = (string) ($d['date_received'] ?? date('Y-m-d'));
        $typeId = (int) ($d['type_id'] ?? 0);
        $condId = (int) ($d['condition_id'] ?? 1) ?: 1;
        $group  = isset($d['group_id']) && $d['group_id'] !== null && (int) $d['group_id'] > 0 ? (int) $d['group_id'] : null;

        if ($name === '' || $brand === '' || $model === '' || $typeId <= 0) {
            return ['ok' => false, 'error' => 'Item, Brand, Model and Item Type are required.'];
        }

        // Serial: bawal ang kapareho (ang "N/A" / walang serial ay hindi duplicate)
        if (item_has_serial($serial)) {
            $s = $conn->prepare('SELECT item_code FROM item_tb WHERE serial_number = ? LIMIT 1');
            $s->bind_param('s', $serial);
            $s->execute();
            $dup = $s->get_result()->fetch_row();
            $s->close();
            if ($dup) {
                return ['ok' => false, 'error' => "Serial Number {$serial} already exists (item {$dup[0]})."];
            }
        }

        $code = item_make_code($conn, $name, $serial);

        $hasGroupCol = function_exists('item_groups_ready') ? item_groups_ready($conn) : false;
        if ($hasGroupCol) {
            $s = $conn->prepare('INSERT INTO item_tb (item_code, name, brand, model, serial_number, description,
                                                       quantity, date_received, type_id, condition_id, group_id)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $s->bind_param('ssssssisiii', $code, $name, $brand, $model, $serial, $desc, $qty, $date, $typeId, $condId, $group);
        } else {
            $s = $conn->prepare('INSERT INTO item_tb (item_code, name, brand, model, serial_number, description,
                                                       quantity, date_received, type_id, condition_id)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $s->bind_param('ssssssisii', $code, $name, $brand, $model, $serial, $desc, $qty, $date, $typeId, $condId);
        }
        if (!$s->execute()) {
            $err = $s->error;
            $s->close();
            return ['ok' => false, 'error' => 'Item could not be saved: ' . $err];
        }
        $itemId = (int) $s->insert_id;
        $s->close();
        item_purchased_save($conn, $itemId, (string) ($d['date_purchased'] ?? ''));

        // QR (row sa qr_tb ngayon; ang PNG ay ngayon din o pagkatapos ng COMMIT)
        $qrPath  = 'qrcodes/item_' . $itemId . '.png';
        $qrValue = item_qr_value($itemId);
        $s = $conn->prepare('INSERT INTO qr_tb (item_id, qr_code_path, qr_value) VALUES (?, ?, ?)');
        $s->bind_param('iss', $itemId, $qrPath, $qrValue);
        $s->execute();
        $s->close();
        if ($writeQrFile) {
            item_write_qr($itemId);
        }

        // Specs ng laptop / system unit / tablet
        if (item_has_specs_name($name)) {
            $sp = $d['specs'] ?? [];
            $f = [];
            foreach (['cpu', 'ram', 'rom', 'motherboard', 'os', 'key', 'antivirus', 'comp_name'] as $k) {
                $f[$k] = trim((string) ($sp[$k] ?? ''));
            }
            $s = $conn->prepare('INSERT INTO laptop_pc_specs (item_id, cpu, ram, rom, motherboard, os, `key`, antivirus, comp_name)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $s->bind_param('issssssss', $itemId, $f['cpu'], $f['ram'], $f['rom'], $f['motherboard'], $f['os'], $f['key'], $f['antivirus'], $f['comp_name']);
            $s->execute();
            $s->close();
        }

        return ['ok' => true, 'item_id' => $itemId, 'item_code' => $code];
    }
}
