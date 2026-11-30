#!/usr/bin/env bash
# ============================================================================
#  DEPLOY WORKER CONTROL
# ============================================================================
#  ANO ITO : Pag-setup at pagpapatakbo ng worker ng Control Panel (walang sudo).
#  GAMIT   : scripts/deploy/worker.sh init      # gawin ang .deploy/ + i-ON (crontab)
#            scripts/deploy/worker.sh off       # i-OFF (tanggal sa crontab)
#            scripts/deploy/worker.sh status
#            scripts/deploy/worker.sh run       # isang minutong takbo (crontab)
#  DATA    : .deploy/ (hindi naka-git): config.php, in/ (sinusulatan ng web),
#            jobs/ at status.json (binabasa lang ng web)
#  OUTPUT  : Mensahe sa terminal.
# ============================================================================
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
D="$ROOT/.deploy"; ME="$ROOT/scripts/deploy/worker.sh"
TAG="# itsm-deploy $ROOT"
case "${1:-}" in
    init)
        [ "$(id -u)" != 0 ] || { echo "Run as administrator, not root."; exit 1; }
        case "$ROOT" in *staging*) ;; *) echo "The control panel runs on staging only."; exit 1 ;; esac
        mkdir -p "$D/in" "$D/jobs"
        [ -f "$D/config.php" ] || printf "<?php\n// Control Panel (scripts/deploy/lib.php). Iwang walang laman = default.\nreturn [];\n" > "$D/config.php"
        chgrp apache "$D" "$D/in" "$D/jobs"; chmod 2750 "$D" "$D/jobs"; chmod 2770 "$D/in"; chmod 600 "$D/config.php"
        chcon -R -t httpd_sys_content_t "$D" 2>/dev/null || true
        chcon -R -t httpd_sys_rw_content_t "$D/in" 2>/dev/null || true
        [ "${2:-}" = --no-cron ] || { (crontab -l 2>/dev/null | grep -vF "$TAG" || true; echo "* * * * * $ME run >/dev/null 2>&1 $TAG") | crontab -; }
        gh auth status >/dev/null 2>&1 && echo "GitHub: signed in" || echo "GitHub: NOT signed in (run: gh auth login)"
        echo "Ready. Open the staging admin portal > Control Panel." ;;
    off)    (crontab -l 2>/dev/null | grep -vF "$TAG" || true) | crontab -; echo "Worker is off." ;;
    run)    exec php "$ROOT/scripts/deploy/worker.php" --for=58 ;;
    status) crontab -l 2>/dev/null | grep -qF "$TAG" && echo "On" || echo "Off"; [ -f "$D/jobs/.beat" ] && echo "Last beat: $(date -r "$D/jobs/.beat")" || true ;;
    *) grep '^#  GAMIT' -A4 "$ME" | sed 's/^# *//'; exit 1 ;;
esac
