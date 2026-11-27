<?php
/*
 * ============================================================================
 *  ITEM GROUPS (helpers)
 * ============================================================================
 *  ANO ITO : Ang "group" ay uri ng item na may maraming unit / variant,
 *            hal. "Keyboard" (Peripherals) na may iba-ibang brand, model at
 *            serial. Ang bawat unit ay row pa rin sa item_tb (gaya ng dati),
 *            may item_tb.group_id lang. group_id = NULL -> mag-isang item.
 *
 *            Tuntunin: ang name at type_id ng unit ay laging kapareho ng
 *            group (kaya gumagana pa rin ang Issuance, LMR, Dashboard at iba
 *            pang gumagamit ng item_tb.name nang walang binago).
 *
 *  GAMIT   : require_once __DIR__ . '/item_groups.php';
 *            item_groups_ready($conn)                       -> may table na ba
 *            item_group_find($conn, $typeId, $name)         -> group o null
 *            item_group_get($conn, $groupId)                -> group o null
 *            item_group_create($conn, $typeId, $name, $uid) -> group_id
 *            item_group_list($conn)                         -> lahat (may bilang)
 *            item_group_absorb($conn, $groupId)             -> ilang mag-isang item ang naisama
 *            item_group_cleanup($conn, $groupId)            -> bura kapag wala nang unit
 *
 *  DATA    : item_group_tb, item_tb.group_id
 *            (ginawa ng scripts/migrate_item_groups.php)
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */

if (!function_exists('item_groups_ready')) {

    /* May item_group_tb at item_tb.group_id na ba (pagkatapos ng migration) */
    function item_groups_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            $r = $conn->query("SELECT COUNT(*) FROM information_schema.COLUMNS
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'item_tb' AND COLUMN_NAME = 'group_id'");
            $ready = $r && (int) $r->fetch_row()[0] > 0;
        }
        return $ready;
    }

    /* Group ayon sa type + pangalan (hindi case-sensitive), o null */
    function item_group_find(mysqli $conn, int $typeId, string $name): ?array
    {
        $name = trim($name);
        $s = $conn->prepare('SELECT * FROM item_group_tb WHERE type_id = ? AND LOWER(group_name) = LOWER(?) LIMIT 1');
        $s->bind_param('is', $typeId, $name);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        $s->close();
        return $row ?: null;
    }

    /* Isang group ayon sa id, o null */
    function item_group_get(mysqli $conn, int $groupId): ?array
    {
        $s = $conn->prepare('SELECT * FROM item_group_tb WHERE group_id = ?');
        $s->bind_param('i', $groupId);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        $s->close();
        return $row ?: null;
    }

    /* Bagong group (o ang dati na kapag mayroon nang ganito) -> group_id */
    function item_group_create(mysqli $conn, int $typeId, string $name, ?int $userId = null): int
    {
        $name = trim($name);
        if ($g = item_group_find($conn, $typeId, $name)) {
            return (int) $g['group_id'];
        }
        $s = $conn->prepare('INSERT INTO item_group_tb (group_name, type_id, created_by) VALUES (?, ?, ?)');
        $s->bind_param('sii', $name, $typeId, $userId);
        $s->execute();
        $id = (int) $s->insert_id;
        $s->close();
        return $id;
    }

    /*
     * Lahat ng group, para sa pagpili sa Add / Edit pop-up.
     * OUTPUT : [ ['group_id','group_name','type_id','type_name','units','in_stock'], ... ]
     */
    function item_group_list(mysqli $conn): array
    {
        if (!item_groups_ready($conn)) return [];
        $r = $conn->query('SELECT g.group_id, g.group_name, g.type_id, t.type_name,
                                  COUNT(i.item_id) units, SUM(i.quantity > 0) in_stock
                             FROM item_group_tb g
                             LEFT JOIN item_type t ON t.type_id = g.type_id
                             LEFT JOIN item_tb i   ON i.group_id = g.group_id
                            GROUP BY g.group_id
                            ORDER BY g.group_name, t.type_name');
        $out = [];
        while ($r && $row = $r->fetch_assoc()) {
            $row['group_id'] = (int) $row['group_id'];
            $row['type_id']  = (int) $row['type_id'];
            $row['units']    = (int) $row['units'];
            $row['in_stock'] = (int) $row['in_stock'];
            $out[] = $row;
        }
        return $out;
    }

    /*
     * Isama sa group ang mga MAG-ISANG item na pareho ang type at pangalan
     * (hal. may 1 "Keyboard" na dati, nagdagdag ng 5 pa -> iisang group na).
     * Hindi binabago ang name / ibang value; group_id lang.
     * OUTPUT : ilang item ang naisama
     */
    function item_group_absorb(mysqli $conn, int $groupId): int
    {
        $g = item_group_get($conn, $groupId);
        if (!$g) return 0;
        $s = $conn->prepare('UPDATE item_tb SET group_id = ?, updated_at = updated_at
                              WHERE group_id IS NULL AND type_id = ? AND LOWER(TRIM(name)) = LOWER(?)');
        $s->bind_param('iis', $groupId, $g['type_id'], $g['group_name']);
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        return max(0, $n);
    }

    /* Burahin ang group kapag wala nang unit (hal. na-delete / nailipat lahat) */
    function item_group_cleanup(mysqli $conn, ?int $groupId): void
    {
        if (!$groupId) return;
        $s = $conn->prepare('DELETE g FROM item_group_tb g
                              LEFT JOIN item_tb i ON i.group_id = g.group_id
                             WHERE g.group_id = ? AND i.item_id IS NULL');
        $s->bind_param('i', $groupId);
        $s->execute();
        $s->close();
    }
}
