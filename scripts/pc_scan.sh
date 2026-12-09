#!/usr/bin/env bash
# ============================================================================
#  PC INVENTORY SCANNER CONTROL
# ============================================================================
#  ANO ITO : Pagpapatakbo ng scripts/pc_scan.php (network scan ng PC Inventory)
#            at paglalagay nito sa cron (bawat 5 minuto bilang default).
#
#  GAMIT   : scripts/pc_scan.sh run              # isang scan ngayon
#            scripts/pc_scan.sh dry              # ipakita lang, walang save
#            scripts/pc_scan.sh install-cron [N] # bawat N minuto (default 5)
#            scripts/pc_scan.sh uninstall-cron
#            scripts/pc_scan.sh logs             # huling 50 linya
#            scripts/pc_scan.sh install-nmap     # (sudo) i-install ang nmap para sa active scan
#
#  PAALALA : Para makuha ang MAC sa nmap, kailangang root ang tumatakbo. Kaya
#            nga ang ARP-based scan (walang install, walang root) ang default.
# ============================================================================
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="$ROOT/.realtime"
LOG="$DIR/pc_scan.log"
SCRIPT="$ROOT/scripts/pc_scan.php"
PHP_BIN="${PHP_BIN:-$(command -v php)}"
mkdir -p "$DIR"

case "${1:-}" in
    run)
        if [[ -f "$LOG" ]] && (( $(stat -c %s "$LOG") > 5242880 )); then mv -f "$LOG" "$LOG.1"; fi
        "$PHP_BIN" "$SCRIPT" 2>&1 | tee -a "$LOG"
        ;;
    dry)
        "$PHP_BIN" "$SCRIPT" --dry-run
        ;;
    install-cron)
        MIN="${2:-5}"
        SELF="$ROOT/scripts/pc_scan.sh"
        TAG="# itsm-pcscan $ROOT"
        CUR="$(crontab -l 2>/dev/null | grep -vF "$TAG" || true)"
        printf "%s\n*/%s * * * * %s run >/dev/null 2>&1 %s\n" "$CUR" "$MIN" "$SELF" "$TAG" | sed '/^$/d' | crontab -
        echo "Cron installed (every ${MIN} min) for $(whoami):"
        crontab -l | grep -F "$TAG"
        ;;
    uninstall-cron)
        TAG="# itsm-pcscan $ROOT"
        crontab -l 2>/dev/null | grep -vF "$TAG" | crontab - || true
        echo "Cron removed."
        ;;
    logs)
        tail -50 "$LOG" 2>/dev/null || echo "No log yet: $LOG"
        ;;
    install-nmap)
        if command -v nmap >/dev/null; then echo "nmap already installed: $(command -v nmap)"; exit 0; fi
        if command -v dnf >/dev/null; then sudo dnf install -y nmap
        elif command -v yum >/dev/null; then sudo yum install -y nmap
        elif command -v apt-get >/dev/null; then sudo apt-get update && sudo apt-get install -y nmap
        else echo "Install nmap manually (no dnf/yum/apt found)."; exit 1; fi
        echo "Done: $(command -v nmap)"
        ;;
    *)
        echo "Usage: $0 run|dry|install-cron [minutes]|uninstall-cron|logs|install-nmap"
        exit 1
        ;;
esac
