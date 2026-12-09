#!/bin/bash
# ============================================================================
#  DB AUDIT SETUP - "Database" tab sa ITSM Logs (galing sa MySQL audit log)
# ============================================================================
#  ANO ITO : Isang beses bawat server (staging at production iisang MySQL):
#              1) database itsm_audit + table log_staging at log_production
#              2) MySQL account itsm_audit_writer (sa itsm_audit lang) na HINDI
#                 kasama sa audit log (kundi paulit-ulit na nire-record ang import)
#              3) importer: /usr/local/libexec/itsm-db-audit-import.php, bawat
#                 minuto bilang root (/etc/cron.d/itsm-db-audit)
#              4) basa ng web: SELECT sa SARILING table lang (staging app account
#                 -> log_staging; production -> log_production). Habang root pa
#                 ang web, hindi kailangan.
#            Hindi binubuksan sa web ang audit log file mismo.
#
#  GAMIT   : Mula sa loob ng project (kailangan ng sudo):
#              sudo bash scripts/db_audit_setup.sh setup     # gawin / ulitin
#              sudo bash scripts/db_audit_setup.sh status    # huling import
#              sudo bash scripts/db_audit_setup.sh run       # mag-import ngayon
#              sudo bash scripts/db_audit_setup.sh update    # kopyahin lang ang bagong importer
#              sudo bash scripts/db_audit_setup.sh off       # itigil ang import (naiiwan ang data)
#            Kailangang naka-ON muna ang server_audit (tingnan ang gabay sa ITSM).
#
#  DATA    : root login: /var/www/koppel-itsm-config/staging/db_admin.php o db.php
#  OUTPUT  : /etc/itsm-db-audit/{importer.json,writer.cnf}, /var/lib/itsm-db-audit,
#            /etc/cron.d/itsm-db-audit, /etc/my.cnf.d/server_audit.cnf (excl_users)
#            Walang password na ipinapakita sa screen.
# ============================================================================

set -euo pipefail

CMD="${1:-}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CFG_BASE="${ITSM_CFG_BASE:-/var/www/koppel-itsm-config}"
ETC=/etc/itsm-db-audit; STATE=/var/lib/itsm-db-audit
BIN=/usr/local/libexec/itsm-db-audit-import.php
CRON=/etc/cron.d/itsm-db-audit
AUDIT_CNF=/etc/my.cnf.d/server_audit.cnf
WRITER=itsm_audit_writer
KEEP_DAYS="${ITSM_AUDIT_KEEP_DAYS:-180}"

die() { echo "ERROR: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || die "Run with sudo."

MYCNF=""
cleanup() { [ -n "$MYCNF" ] && rm -f "$MYCNF"; }
trap cleanup EXIT
root_login() {
    local src=""
    for f in "$CFG_BASE/staging/db_admin.php" "$CFG_BASE/production/db_admin.php" "$CFG_BASE/staging/db.php" "$CFG_BASE/production/db.php"; do
        [ -f "$f" ] && { src="$f"; break; }
    done
    [ -n "$src" ] || die "No database config found in $CFG_BASE."
    local j; j="$(php -r '$f=$argv[1]; mysqli_report(MYSQLI_REPORT_OFF); (function ($f) { include $f; echo json_encode([$host ?? "", $user ?? "", $pass ?? ""]); })($f);' "$src")"
    local h u p
    h="$(php -r 'echo json_decode($argv[1], true)[0];' "$j")"; u="$(php -r 'echo json_decode($argv[1], true)[1];' "$j")"; p="$(php -r 'echo json_decode($argv[1], true)[2];' "$j")"
    MYCNF="$(umask 077; mktemp)"
    printf '[client]\nhost=%s\nuser=%s\npassword="%s"\n' "$h" "$u" "$(printf '%s' "$p" | sed 's/["\\]/\\&/g')" > "$MYCNF"
    mysql --defaults-extra-file="$MYCNF" -N -e "SELECT 1" >/dev/null 2>&1 || die "Cannot sign in to MySQL as admin with $src (run db_accounts_setup.sh status)."
    R_HOST="$h"
}
q() { mysql --defaults-extra-file="$MYCNF" -N -e "$1"; }

case "$CMD" in
setup)
    root_login
    [ "$(q "SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME='SERVER_AUDIT' AND PLUGIN_STATUS='ACTIVE'")" = 1 ] \
        || die "server_audit is not on. Turn it on first (INSTALL SONAME 'server_audit'; ...)."
    LOG="$(q "SELECT CONCAT(IF(@@server_audit_file_path LIKE '/%', '', @@datadir), @@server_audit_file_path)")"
    LOG="${LOG//\/\//\/}"
    # 1) database + tables
    TBL_SQL="(
        id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ts          DATETIME        NOT NULL,
        mysql_user  VARCHAR(80)     NOT NULL,
        client      VARCHAR(80)     NOT NULL DEFAULT '',
        conn_id     BIGINT UNSIGNED NOT NULL DEFAULT 0,
        query_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
        event       VARCHAR(20)     NOT NULL,
        db_name     VARCHAR(64)     NOT NULL DEFAULT '',
        kind        VARCHAR(10)     NOT NULL DEFAULT 'other',   -- insert update delete schema trigger connect failed other
        table_name  VARCHAR(64)     NOT NULL DEFAULT '',
        itsm_uid    INT             NULL,
        itsm_name   VARCHAR(80)     NOT NULL DEFAULT '',
        itsm_by     INT             NULL,                      -- 'View as': ang admin
        itsm_portal VARCHAR(10)     NOT NULL DEFAULT '',
        itsm_req    VARCHAR(20)     NOT NULL DEFAULT '',
        query       MEDIUMTEXT      NOT NULL,
        retcode     INT             NOT NULL DEFAULT 0,
        UNIQUE KEY uq_entry (conn_id, query_id, event, ts),
        KEY idx_ts (ts), KEY idx_kind (kind, ts), KEY idx_user (mysql_user, ts), KEY idx_itsm (itsm_uid, ts)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    q "CREATE DATABASE IF NOT EXISTS itsm_audit CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
       CREATE TABLE IF NOT EXISTS itsm_audit.log_staging $TBL_SQL;
       CREATE TABLE IF NOT EXISTS itsm_audit.log_production $TBL_SQL;"
    echo "1) Database itsm_audit with log_staging and log_production."
    # 2) writer account, hindi nire-record
    CUR_EX="$(q "SELECT @@server_audit_excl_users")"
    NEW_EX="$(printf '%s\n' "$CUR_EX" | tr ',' '\n' | grep -v '^$' | grep -vx "$WRITER" | { cat; echo "$WRITER"; } | paste -sd, -)"
    q "SET GLOBAL server_audit_excl_users = '$NEW_EX'"
    if [ -f "$AUDIT_CNF" ]; then
        sed -i '/^loose-server_audit_excl_users/d' "$AUDIT_CNF"
        echo "loose-server_audit_excl_users = $NEW_EX" >> "$AUDIT_CNF"
    else
        echo "   (No $AUDIT_CNF: after a restart, set server_audit_excl_users = $NEW_EX again.)"
    fi
    WPASS="$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 32)"
    WHOST="$( [ "$R_HOST" = 127.0.0.1 ] && echo 127.0.0.1 || echo localhost )"
    q "CREATE USER IF NOT EXISTS '$WRITER'@'$WHOST' IDENTIFIED BY '$WPASS';
       ALTER USER '$WRITER'@'$WHOST' IDENTIFIED BY '$WPASS';
       GRANT SELECT, INSERT, DELETE ON itsm_audit.* TO '$WRITER'@'$WHOST';"
    install -d -m 700 -o root -g root "$ETC" "$STATE"
    ( umask 077; printf '[client]\nhost=%s\nuser=%s\npassword="%s"\n' "$R_HOST" "$WRITER" "$WPASS" > "$ETC/writer.cnf" )
    echo "2) Account $WRITER@$WHOST (itsm_audit only), left out of the audit log."
    # 3) importer + cron
    php -r 'echo json_encode(["log" => $argv[1], "db" => "itsm_audit", "cnf" => $argv[2], "keep_days" => (int) $argv[3],
             "targets" => ["inventory_db_staging" => "log_staging", "inventory_db" => "log_production"],
             "quiet_connect" => ["root", "itsm_stg_app", "itsm_app", "itsm_audit_writer"]], JSON_PRETTY_PRINT), "\n";' \
        "$LOG" "$ETC/writer.cnf" "$KEEP_DAYS" > "$ETC/importer.json"
    chmod 600 "$ETC/importer.json"
    install -m 700 -o root -g root "$ROOT/scripts/db_audit_import.php" "$BIN"
    printf '# ITSM: MySQL audit log -> itsm_audit (scripts/db_audit_setup.sh)\n* * * * * root /usr/bin/php %s >/dev/null 2>&1\n' "$BIN" > "$CRON"
    chmod 644 "$CRON"
    command -v restorecon >/dev/null && restorecon "$CRON" "$BIN" 2>/dev/null || true
    echo "3) Importer runs every minute ($CRON). Log: $LOG, kept $KEEP_DAYS days."
    # 4) basa ng web (app accounts, kapag meron na)
    for pair in "itsm_stg_app:log_staging" "itsm_app:log_production"; do
        U="${pair%%:*}"; T="${pair##*:}"
        for H in $(q "SELECT Host FROM mysql.user WHERE User = '$U'"); do
            q "GRANT SELECT ON itsm_audit.$T TO '$U'@'$H'"; echo "4) $U@$H can read itsm_audit.$T only."
        done
    done
    /usr/bin/php "$BIN" && /usr/bin/php "$BIN" --status
    echo "Done. Open ITSM > Logs > Database. New entries appear within a minute."
    ;;
status)
    [ -x "$BIN" ] || die "Not set up yet."
    /usr/bin/php "$BIN" --status
    [ -f "$CRON" ] && echo "Cron     : on ($CRON)" || echo "Cron     : off"
    ;;
update)
    [ -x "$BIN" ] || die "Not set up yet. Run setup."
    install -m 700 -o root -g root "$ROOT/scripts/db_audit_import.php" "$BIN"
    command -v restorecon >/dev/null && restorecon "$BIN" 2>/dev/null || true
    echo "Importer updated ($BIN). The next run uses it."
    ;;
run)
    [ -x "$BIN" ] || die "Not set up yet."
    /usr/bin/php "$BIN" && /usr/bin/php "$BIN" --status ;;
off)
    rm -f "$CRON"; echo "Import stopped. Data in itsm_audit is kept. Run setup to start again." ;;
*)
    grep '^#  GAMIT' -A6 "$0" | sed 's/^# *//'; exit 1 ;;
esac
