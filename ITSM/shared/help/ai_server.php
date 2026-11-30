<?php
/*
 * ============================================================================
 *  HELP CENTER - AI SERVER (hardware at restart)
 * ============================================================================
 *  ANO ITO : (1) Anong CPU / GPU ang puwedeng gamitin ng AI (para sa dropdown).
 *            (2) Settings na sa Ollama service mismo (GPU, memory, CPU threads):
 *                kailangan ng RESTART bago magkabisa. Hindi puwedeng mag-restart
 *                ang web server, kaya nag-iiwan lang ito ng request; ang root
 *                helper (scripts/ai_control_setup.sh) ang gumagawa.
 *  GAMIT   : help_ai_devices()      -> [ ['value','label','usable','why'] ]
 *            help_ai_server($cfg)   -> estado ng restart
 *            help_ai_restart($cfg)  -> '' kung naipadala, o ang dahilan
 *  DATA    : /proc/cpuinfo, /proc/driver/nvidia, /sys (basa lang)
 *            /var/lib/itsm-ai/in/request  (isinusulat dito)
 *            /var/lib/itsm-ai/applied     (isinusulat ng root helper)
 *  OUTPUT  : mga function lang
 * ============================================================================
 */
if (!defined('HELP_AI_DIR')) define('HELP_AI_DIR', '/var/lib/itsm-ai');
if (!defined('HELP_AI_SYS')) define('HELP_AI_SYS', '');                  // pang-test: ibang ugat ng /proc at /sys

if (!function_exists('help_ai_devices')) {
    function help_ai_read(string $p): string { return trim((string) @file_get_contents(HELP_AI_SYS . $p)); }
    function help_ai_cpus(): int { return max(1, (int) preg_match_all('/^processor\s*:/m', help_ai_read('/proc/cpuinfo'))); }
    function help_ai_ram_mb(): int { return preg_match('/MemTotal:\s+(\d+)/', help_ai_read('/proc/meminfo'), $m) ? (int) ($m[1] / 1024) : 0; }

    /* CPU ang laging una. GPU: lalabas lang kung may driver at sariling memory. */
    function help_ai_devices(): array
    {
        $cpu = preg_match('/^model name\s*:\s*(.+)$/m', help_ai_read('/proc/cpuinfo'), $m) ? trim($m[1]) : 'this server';
        $out = [['value' => 'cpu', 'label' => 'CPU only (' . $cpu . ', ' . help_ai_cpus() . ' threads)', 'usable' => true, 'why' => '']];
        $nv = 0;
        foreach (glob(HELP_AI_SYS . '/proc/driver/nvidia/gpus/*/information') ?: [] as $f) {
            $t = (string) @file_get_contents($f);
            if (!preg_match('/GPU UUID:\s*(GPU-[0-9a-f-]{36})\b/i', $t, $u)) continue;
            $name = preg_match('/^Model:\s*(.+)$/m', $t, $n) ? trim($n[1]) : 'NVIDIA GPU';
            $out[] = ['value' => 'nvidia:' . $u[1], 'label' => 'GPU: ' . $name, 'usable' => true, 'why' => ''];
            $nv++;
        }
        foreach (glob(HELP_AI_SYS . '/sys/bus/pci/devices/*', GLOB_ONLYDIR) ?: [] as $d) {
            $get = static fn(string $k) => trim((string) @file_get_contents("$d/$k"));
            $cls = substr($get('class'), 0, 6);
            if (!in_array($cls, ['0x0300', '0x0302', '0x0380', '0x1200'], true)) continue;
            $ven = $get('vendor');
            $id  = basename($d);
            if ($ven === '0x10de' && !$nv) {
                $out[] = ['value' => '', 'label' => "NVIDIA GPU ($id)", 'usable' => false, 'why' => 'Its driver is not installed or the server needs a reboot.'];
            } elseif ($ven === '0x1002') {
                $vram = (int) ($get('mem_info_vram_total') / 1048576);
                $uid  = strtolower(preg_replace('/^0x/', '', $get('unique_id')));
                if ($vram > 0 && $vram < 3000) $out[] = ['value' => '', 'label' => 'AMD Radeon built in to the CPU', 'usable' => false, 'why' => 'Ollama does not use it, and it shares the memory of the server.'];
                elseif ($vram <= 0)            $out[] = ['value' => '', 'label' => "AMD GPU ($id)", 'usable' => false, 'why' => 'Its driver is not installed or the server needs a reboot.'];
                elseif (!preg_match('/^[0-9a-f]{8,16}$/', $uid) || !is_dir(HELP_AI_SYS . '/sys/class/kfd')) $out[] = ['value' => '', 'label' => "AMD GPU ($id)", 'usable' => false, 'why' => 'This model is not supported.'];
                else $out[] = ['value' => 'amd:GPU-' . $uid, 'label' => 'GPU: AMD ' . ($get('product_name') ?: "Radeon ($id)") . ', ' . round($vram / 1024) . ' GB', 'usable' => true, 'why' => ''];
            }
        }
        return $out;
    }
    /* Nakalista at magagamit pa ba ang napili */
    function help_ai_device_ok(string $v): bool
    {
        foreach (help_ai_devices() as $d) if ($d['usable'] && $d['value'] === $v) return true;
        return false;
    }

    /* Ollama ba ng server na ito ang nasa address */
    function help_ai_local(array $cfg): bool
    {
        return in_array(strtolower((string) parse_url($cfg['url'], PHP_URL_HOST)), ['localhost', '127.0.0.1'], true) && (int) (parse_url($cfg['url'], PHP_URL_PORT) ?: 11434) === 11434;
    }
    function help_ai_kv(string $file): array
    {
        $o = [];
        foreach (explode("\n", (string) @file_get_contents($file, false, null, 0, 4096)) as $l) {
            if (strpos($l, '=')) { [$k, $v] = explode('=', trim($l), 2); $o[$k] = $v; }
        }
        return $o;
    }
    /*
     * OUTPUT : state = remote | setup | pending | restarting | failed | ok
     *          diff  = mga setting na hindi pa umeepekto
     */
    function help_ai_server(array $cfg): array
    {
        if (!help_ai_local($cfg)) return ['state' => 'remote', 'diff' => [], 'at' => '', 'msg' => ''];
        if (!is_writable(HELP_AI_DIR . '/in')) return ['state' => 'setup', 'diff' => [], 'at' => '', 'msg' => '', 'cmd' => 'sudo bash ' . dirname(__DIR__, 3) . '/scripts/ai_control_setup.sh'];
        clearstatcache();
        $a = help_ai_kv(HELP_AI_DIR . '/applied');
        $r = help_ai_kv(HELP_AI_DIR . '/in/request');
        $sent = (int) @filemtime(HELP_AI_DIR . '/in/request');
        $wait = !empty($r['id']) && $r['id'] !== ($a['id'] ?? '');
        $diff = [];
        foreach (['device' => 'Run on', 'mem_limit' => 'Memory limit', 'threads' => 'CPU threads'] as $k => $label) {
            if (($a[$k] ?? null) !== (string) $cfg[$k]) $diff[] = $label;
        }
        $state = $wait && time() - $sent < 60 ? 'restarting' : ($wait || ($a['ok'] ?? '1') !== '1' ? 'failed' : ($diff ? 'pending' : 'ok'));
        $msg = $state !== 'failed' ? '' : ($wait ? 'The restart request was not picked up. Run the setup command again.' : 'Ollama did not start with these settings, so the previous ones were put back.');
        return ['state' => $state, 'diff' => $diff, 'at' => (int) ($a['at'] ?? 0), 'msg' => $msg];
    }
    function help_ai_restart(array $cfg): string
    {
        $s = help_ai_server($cfg);
        if ($s['state'] === 'remote') return 'Ollama is on another server. Restart it there.';
        if ($s['state'] === 'setup')  return 'Run the one-time setup command first.';
        if ($s['state'] === 'restarting' || time() - (int) @filemtime(HELP_AI_DIR . '/in/request') < 10) return 'A restart is already in progress.';
        $txt = 'id=' . bin2hex(random_bytes(8)) . "\ndevice={$cfg['device']}\nmem_limit={$cfg['mem_limit']}\nthreads={$cfg['threads']}\n";
        return @file_put_contents(HELP_AI_DIR . '/in/request', $txt, LOCK_EX) === strlen($txt) ? '' : 'The restart request could not be saved.';
    }
}
