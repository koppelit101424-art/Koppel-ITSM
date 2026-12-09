#!/usr/bin/env bash
# ============================================================================
#  TICKET AUTO CONTROL
# ============================================================================
#  ANO ITO : Pagpapatakbo ng scripts/ticket_auto.php (automatic na status ng
#            ticket na nakadepende sa oras) para sa environment na ito.
#
#  GAMIT   : scripts/ticket_auto.sh run            # isang ikot (ito ang nasa cron)
#            scripts/ticket_auto.sh dry-run        # ipakita lang kung alin ang mapapalitan
#            scripts/ticket_auto.sh install-cron   # kada minuto (crontab ng user na ito)
#            scripts/ticket_auto.sh logs           # huling 50 linya ng log
#
#  DATA    : .realtime/ticket_auto.log
#  OUTPUT  : Mga mensahe sa terminal. Exit 0 kapag ok.
#
#  PAALALA : Kahit walang cron, nangyayari pa rin ito tuwing may magbubukas ng
#            ticket o ng listahan ng tickets; ang cron ay para eksakto sa oras.
# ============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="$ROOT/.realtime"
LOG="$DIR/ticket_auto.log"
PHP_BIN="${PHP_BIN:-$(command -v php)}"

case "${1:-}" in
    run)
        mkdir -p "$DIR"
        "$PHP_BIN" "$ROOT/scripts/ticket_auto.php" >>"$LOG" 2>&1 || true
        # Huwag hayaang lumaki ang log
        if [[ -f "$LOG" && $(wc -l <"$LOG") -gt 5000 ]]; then tail -n 2000 "$LOG" >"$LOG.tmp" && mv "$LOG.tmp" "$LOG"; fi
        ;;
    dry-run)
        "$PHP_BIN" "$ROOT/scripts/ticket_auto.php" --dry-run
        ;;
    logs)
        tail -n 50 "$LOG" 2>/dev/null || echo "No log yet"
        ;;
    install-cron)
        SELF="$ROOT/scripts/ticket_auto.sh"
        TAG="# itsm-ticket-auto $ROOT"
        CUR="$(crontab -l 2>/dev/null | grep -vF "$TAG" || true)"
        printf "%s\n* * * * * %s run >/dev/null 2>&1 %s\n" "$CUR" "$SELF" "$TAG" | sed '/^$/d' | crontab -
        echo "Cron installed for $(whoami):"
        crontab -l | grep -F "$TAG"
        ;;
    *)
        echo "Usage: $0 run|dry-run|logs|install-cron"
        exit 2
        ;;
esac
