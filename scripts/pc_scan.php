<?php
/*
 * ============================================================================
 *  PC INVENTORY - SCANNER (CLI / cron)
 * ============================================================================
 *  ANO ITO : Isang pass ng network scan para sa PC Inventory:
 *              1) ARP cache ng server (ip neigh / arp -n) -- walang install
 *              2) nmap -sn sa mga range sa Settings (kung may nmap; MAC kapag root)
 *            Pagkatapos: markahang offline ang matagal nang walang nakita.
 *            Ang agent (pcinv_agent.php) ang pangunahing pinagkukunan; ito ay
 *            pandagdag para sa walang agent (printer, IP phone).
 *
 *  GAMIT   : php scripts/pc_scan.php            # isang pass
 *            php scripts/pc_scan.php --dry-run  # ipakita lang, walang save
 *            (karaniwan: tinatawag ng scripts/pc_scan.sh mula sa cron)
 *
 *  OUTPUT  : Maikling buod sa stdout. Exit 0.
 * ============================================================================
 */
$dry = in_array('--dry-run', $argv, true);
$root = dirname(__DIR__);
require $root . '/ITSM/includes/db.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once $root . '/ITSM/shared/helpers/pcinv.php';

if (!pcinv_enabled($conn)) { fwrite(STDOUT, "PC Inventory is off (Settings).\n"); exit(0); }
pcinv_schema($conn);

$found = [];
$byMac = static function (array $row) use (&$found) {
    $m = $row['mac'] ?? '';
    if ($m === '') { $found[] = $row; return; }
    $found[$m] = array_merge($found[$m] ?? [], $row);
};

/* 1) ARP cache (laging gumagana) */
foreach (pcinv_arp_scan() as $r) $byMac($r);

/* 2) nmap -sn sa mga range (kung meron) */
$nmap = trim((string) @shell_exec('command -v nmap 2>/dev/null'));
$ranges = pcinv_scan_ranges($conn);
if ($nmap !== '' && $ranges) {
    foreach ($ranges as $range) {
        if (!preg_match('~^\d{1,3}(\.\d{1,3}){3}(/\d{1,2}|-\d{1,3})?$~', $range)) continue;
        $out = (string) @shell_exec(escapeshellarg($nmap) . ' -sn -n --max-retries 1 ' . escapeshellarg($range) . ' 2>/dev/null');
        // Bawat host: "Nmap scan report for <ip>" tapos minsan "MAC Address: <mac> (<vendor>)"
        $ip = '';
        foreach (preg_split('/\r?\n/', $out) as $line) {
            if (preg_match('/Nmap scan report for .*?(\d{1,3}(?:\.\d{1,3}){3})/', $line, $m)) { $ip = $m[1]; $byMac(['ip' => $ip, 'mac' => '', 'hostname' => pcinv_rdns($ip)]); }
            elseif (preg_match('/MAC Address:\s*((?:[0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2})\s*(?:\(([^)]*)\))?/', $line, $m) && $ip !== '') {
                $byMac(['ip' => $ip, 'mac' => pcinv_norm_mac($m[1]), 'vendor' => trim($m[2] ?? '')]);
            }
        }
    }
}

$rows = array_values($found);
fwrite(STDOUT, 'Discovered ' . count($rows) . ' device(s)' . ($nmap === '' ? ' (ARP only; install nmap for active scan)' : '') . ".\n");
if ($dry) { foreach ($rows as $r) fwrite(STDOUT, '  ' . json_encode($r) . "\n"); exit(0); }

$n = pcinv_upsert_scan($conn, $rows);
$off = pcinv_mark_offline($conn);
fwrite(STDOUT, "Saved/updated $n, marked $off offline.\n");
exit(0);
