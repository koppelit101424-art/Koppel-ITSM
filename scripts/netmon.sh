#!/usr/bin/env bash
# ============================================================================
#  NETWORK MONITOR CONTROL
# ============================================================================
#  ANO ITO : Pagpapatakbo ng scripts/netmon_worker.php (tagasuri ng uptime ng
#            mga branch / server) para sa environment na ito (ang folder kung
#            nasaan ang script na ito), at paggawa ng encryption key ng mga
#            login details.
#
#  GAMIT   : scripts/netmon.sh init           # gawa ng .realtime/netmon_key.php (minsan lang)
#            scripts/netmon.sh start | stop | restart | status
#            scripts/netmon.sh ensure         # para sa crontab: buhayin kung patay
#            scripts/netmon.sh install-cron   # @reboot + kada minutong ensure (crontab ng user na ito)
#            scripts/netmon.sh logs           # huling 50 linya ng log
#
#  DATA    : .realtime/netmon_key.php  (key ng login details; HUWAG i-commit,
#                                       HUWAG burahin: kapag nawala, hindi na
#                                       mababasa ang mga naka-save na password)
#            .realtime/netmon.pid, .realtime/netmon.log
#
#  OUTPUT  : Mga mensahe sa terminal. Exit 0 kapag ok.
#
#  PAALALA : Sa Production, ang .realtime ay shared ng Production 1 at 2, kaya
#            iisa ang key. Isang worker lang ang tumatakbo bawat database
#            (MySQL GET_LOCK), kaya ligtas kahit parehong slot ang may cron.
# ============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="$ROOT/.realtime"
KEY="$DIR/netmon_key.php"
PID="$DIR/netmon.pid"
LOG="$DIR/netmon.log"
WORKER="$ROOT/scripts/netmon_worker.php"
PHP_BIN="${PHP_BIN:-$(command -v php)}"

is_running() {
    [[ -f "$PID" ]] && kill -0 "$(cat "$PID")" 2>/dev/null
}

start() {
    if is_running; then echo "Already running (pid $(cat "$PID"))"; return 0; fi
    mkdir -p "$DIR"
    # Maliit na log: putulin kapag lampas 5 MB
    if [[ -f "$LOG" ]] && (( $(stat -c %s "$LOG") > 5242880 )); then mv -f "$LOG" "$LOG.1"; fi
    nohup "$PHP_BIN" "$WORKER" >>"$LOG" 2>&1 &
    echo $! > "$PID"
    sleep 1
    if is_running; then echo "Started (pid $(cat "$PID"))"; else echo "Did not start. See: $LOG"; tail -5 "$LOG" || true; return 1; fi
}

stop() {
    if is_running; then
        kill "$(cat "$PID")" 2>/dev/null || true
        for _ in 1 2 3 4 5 6 7 8 9 10; do is_running || break; sleep 0.5; done
        is_running && kill -9 "$(cat "$PID")" 2>/dev/null || true
        echo "Stopped"
    else
        echo "Not running"
    fi
    rm -f "$PID"
}

case "${1:-}" in
    init)
        mkdir -p "$DIR"
        chgrp apache "$DIR" 2>/dev/null || true
        if [[ -f "$KEY" ]]; then
            echo "Key already exists: $KEY (left as is)"
        else
            (
                umask 027
                K="$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
                printf "<?php\n// Network Monitor: key ng mga login details (AES-256-GCM). HUWAG i-commit o burahin.\nreturn '%s';\n" "$K" > "$KEY"
            )
            chgrp apache "$KEY" 2>/dev/null || true
            chmod 640 "$KEY"
            echo "Created $KEY"
        fi
        ;;
    start)   start ;;
    stop)    stop ;;
    restart) stop; start ;;
    status)
        if is_running; then echo "Running (pid $(cat "$PID"))"; else echo "Not running"; fi
        [[ -f "$KEY" ]] && echo "Key: $KEY" || echo "Key: missing (run: scripts/netmon.sh init)"
        ;;
    ensure)
        is_running || start >/dev/null
        ;;
    logs)
        tail -n 50 "$LOG" 2>/dev/null || echo "No log yet"
        ;;
    install-cron)
        SELF="$ROOT/scripts/netmon.sh"
        TAG="# itsm-netmon $ROOT"
        CUR="$(crontab -l 2>/dev/null | grep -vF "$TAG" || true)"
        printf "%s\n@reboot %s start >/dev/null 2>&1 %s\n* * * * * %s ensure >/dev/null 2>&1 %s\n" "$CUR" "$SELF" "$TAG" "$SELF" "$TAG" | sed '/^$/d' | crontab -
        echo "Cron installed for $(whoami):"
        crontab -l | grep -F "$TAG"
        ;;
    *)
        echo "Usage: $0 init|start|stop|restart|status|ensure|logs|install-cron"
        exit 2
        ;;
esac
