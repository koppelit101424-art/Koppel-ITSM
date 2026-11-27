#!/usr/bin/env bash
# ============================================================================
#  REALTIME HUB CONTROL
# ============================================================================
#  ANO ITO : Pagpapatakbo ng scripts/realtime_hub.php para sa environment na
#            ito (ang folder kung nasaan ang script na ito).
#
#  GAMIT   : scripts/realtime_hub.sh init [port]   # gawin ang .realtime/config.php
#                                                   # (staging 8790, production 8791)
#            scripts/realtime_hub.sh start | stop | restart | status
#            scripts/realtime_hub.sh ensure          # para sa crontab: buhayin kung patay
#            scripts/realtime_hub.sh install-cron    # @reboot + kada minutong ensure
#
#  DATA    : .realtime/config.php  (port + secret key; hindi naka-git)
#            .realtime/hub.pid, .realtime/hub.log
#
#  OUTPUT  : Mga mensahe sa terminal. Exit 0 kapag ok.
#
#  PAALALA : Ang Apache .htaccess (ugat ng repo) ang nagpo-proxy ng
#            /ITSM/rt/sub papunta sa 127.0.0.1:<port>/sub. Kapag pinalitan ang
#            port, palitan din doon.
# ============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="$ROOT/.realtime"
CFG="$DIR/config.php"
PID="$DIR/hub.pid"
LOG="$DIR/hub.log"
HUB="$ROOT/scripts/realtime_hub.php"
PHP_BIN="${PHP_BIN:-$(command -v php)}"

is_running() {
    [[ -f "$PID" ]] && kill -0 "$(cat "$PID")" 2>/dev/null
}

port() {
    "$PHP_BIN" -r '$c = include $argv[1]; echo (int) $c["port"];' "$CFG"
}

case "${1:-}" in
    init)
        mkdir -p "$DIR"
        chmod 750 "$DIR"
        chgrp apache "$DIR" 2>/dev/null || true
        if [[ -f "$CFG" ]]; then
            echo "Already exists: $CFG"
        else
            P="${2:-}"
            if [[ -z "$P" ]]; then
                [[ "$ROOT" == *staging* ]] && P=8790 || P=8791
            fi
            KEY="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
            umask 027
            printf "<?php\n// Realtime hub config (scripts/realtime_hub.sh). HUWAG i-commit.\nreturn ['port' => %d, 'key' => '%s'];\n" "$P" "$KEY" > "$CFG"
            chgrp apache "$CFG" 2>/dev/null || true
            chmod 640 "$CFG"
            echo "Created $CFG (port $P)"
        fi
        ;;
    start)
        [[ -f "$CFG" ]] || { echo "Run: $0 init"; exit 1; }
        if is_running; then echo "Already running (pid $(cat "$PID"))"; exit 0; fi
        nohup "$PHP_BIN" "$HUB" >> "$LOG" 2>&1 &
        echo $! > "$PID"
        sleep 0.5
        if is_running; then echo "Started (pid $(cat "$PID"), port $(port))"; else echo "Failed to start; see $LOG"; tail -5 "$LOG"; exit 1; fi
        ;;
    stop)
        if is_running; then kill "$(cat "$PID")"; sleep 0.5; echo "Stopped"; else echo "Not running"; fi
        rm -f "$PID"
        ;;
    restart)
        "$0" stop || true
        "$0" start
        ;;
    status)
        if is_running; then
            echo "Running (pid $(cat "$PID"), port $(port))"
            curl -s --max-time 2 "http://127.0.0.1:$(port)/health" && echo
        else
            echo "Not running"; exit 1
        fi
        ;;
    ensure)
        # Para sa crontab: tahimik; buhayin lang kapag patay
        [[ -f "$CFG" ]] || exit 0
        is_running || "$0" start >/dev/null
        # Panatilihing maliit ang log
        if [[ -f "$LOG" ]] && [[ $(stat -c %s "$LOG") -gt 5242880 ]]; then tail -c 1048576 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"; fi
        ;;
    install-cron)
        SELF="$ROOT/scripts/realtime_hub.sh"
        TMP="$(mktemp)"
        crontab -l 2>/dev/null | grep -vF "$SELF" > "$TMP" || true
        echo "@reboot $SELF start >/dev/null 2>&1" >> "$TMP"
        echo "* * * * * $SELF ensure >/dev/null 2>&1" >> "$TMP"
        crontab "$TMP"
        rm -f "$TMP"
        echo "Crontab installed for $SELF"
        ;;
    *)
        echo "Usage: $0 {init [port]|start|stop|restart|status|ensure|install-cron}"
        exit 1
        ;;
esac
