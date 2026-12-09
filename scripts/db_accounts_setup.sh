#!/bin/bash
# ============================================================================
#  DB ACCOUNTS SETUP - hindi na root ang ITSM sa MySQL
# ============================================================================
#  ANO ITO : 1) setup  : Sunod-sunod (humihinto kapag may pumalya; walang nababago
#                        sa web hanggang sa huling hakbang):
#                          a) app account ng ITSM, access LANG sa database ng ITSM
#                          b) grant sa lahat ng MySQL account na naka-link sa users
#                          c) root login -> db_admin.php (worker lang: DB copy,
#                             release; HINDI mabasa ng web). Ito rin ang nagbubukas
#                             ng "sariling MySQL account" sa sign-in (db_user.php).
#                          d) db.php -> app account (hindi na root ang web)
#            2) grant  : Binibigyan ang MySQL account ng isang user ng
#                        SELECT, INSERT, UPDATE, DELETE sa database ng ITSM, para
#                        siya mismo ang connection kapag naka-sign in
#                        (shared/helpers/db_user.php).
#            3) grant-linked : grant sa LAHAT ng MySQL account na naka-link sa
#                        ITSM users (Users > Edit > Database account = ON).
#            4) status : Aling account ang gamit ng web, at ang grants.
#            5) undo   : Ibalik ang root sa web (db_admin.php -> db.php).
#
#  GAMIT   : Mula sa loob ng project (kailangan ng sudo):
#              sudo bash scripts/db_accounts_setup.sh status staging   # tingnan muna
#              sudo bash scripts/db_accounts_setup.sh setup staging
#              sudo bash scripts/db_accounts_setup.sh grant staging reynier162000
#              sudo bash scripts/db_accounts_setup.sh grant-linked staging
#              sudo bash scripts/db_accounts_setup.sh status staging
#              sudo bash scripts/db_accounts_setup.sh undo staging
#            "production" sa halip na "staging" para sa production (gawin kasabay
#            ng release; hindi kailangan ng bagong code para sa app account).
#
#  DATA    : /var/www/koppel-itsm-config/<staging|production>/db.php
#  OUTPUT  : db.php       -> app account   (root:apache, 640)
#            db_admin.php -> root login    (root:<worker group>, 640; worker lang)
#            MySQL: itsm_stg_app / itsm_app @ host ng config, may grants sa ITSM DB
#            Walang password na ipinapakita sa screen.
# ============================================================================

set -euo pipefail

CMD="${1:-}"; ENVN="${2:-staging}"; ARG="${3:-}"
CFG_BASE="${ITSM_CFG_BASE:-/var/www/koppel-itsm-config}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

die() { echo "ERROR: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || die "Run with sudo."
case "$ENVN" in staging|production) ;; *) die "Use staging or production." ;; esac
CFG="$CFG_BASE/$ENVN"
DBF="$CFG/db.php"; ADM="$CFG/db_admin.php"
[ -f "$DBF" ] || die "$DBF not found. Run scripts/secure_credentials.sh first."
APP_USER=$([ "$ENVN" = staging ] && echo itsm_stg_app || echo itsm_app)
WORKER="$(stat -c %U "$ROOT")"                       # may-ari ng project = Control Panel worker
WGROUP="$(id -gn "$WORKER")"
id -nG apache 2>/dev/null | tr ' ' '\n' | grep -qx "$WGROUP" && die "apache is in group $WGROUP; db_admin.php would be readable by the web."

# Basahin ang login sa isang config file -> HOST USER PASS DB (hindi ipinapakita)
read_cfg() {
    php -r '$f = $argv[1]; mysqli_report(MYSQLI_REPORT_OFF); (function ($f) { include $f; echo json_encode([$host ?? "", $user ?? "", $pass ?? "", $db ?? ""]); })($f);' "$1"
}
json_get() { php -r '$a = json_decode($argv[1], true); echo $a[(int) $argv[2]];' "$1" "$2"; }

# MySQL bilang root (login sa pansamantalang file, hindi makikita sa ps)
MYCNF=""
cleanup() { [ -n "$MYCNF" ] && rm -f "$MYCNF"; }
trap cleanup EXIT
root_login() {
    local src; src="$( [ -f "$ADM" ] && echo "$ADM" || echo "$DBF" )"
    local j; j="$(read_cfg "$src")"
    R_HOST="$(json_get "$j" 0)"; R_USER="$(json_get "$j" 1)"; R_PASS="$(json_get "$j" 2)"; R_DB="$(json_get "$j" 3)"
    [[ "$R_DB" =~ ^[A-Za-z0-9_]+$ ]] || die "Database name in $src is not valid."
    if [ "$ENVN" = staging ]; then [[ "$R_DB" == *staging* ]] || die "Staging config points to $R_DB."; else [[ "$R_DB" != *staging* ]] || die "Production config points to $R_DB."; fi
    MYCNF="$(umask 077; mktemp)"
    printf '[client]\nhost=%s\nuser=%s\npassword="%s"\n' "$R_HOST" "$R_USER" "$(printf '%s' "$R_PASS" | sed 's/["\\]/\\&/g')" > "$MYCNF"
    mysql --defaults-extra-file="$MYCNF" -N -e "SELECT 1" >/dev/null || die "Cannot sign in to MySQL with the root login in $src."
    DB_ESC="${R_DB//_/\\_}"                            # _ sa GRANT ay wildcard -> \_
    APP_HOST="$( [ "$R_HOST" = 127.0.0.1 ] && echo 127.0.0.1 || echo localhost )"
}
sq() { printf "%s" "$1" | sed "s/'/''/g; s/\\\\/\\\\\\\\/g"; }   # para sa '...' sa SQL

# Isulat ang db.php (parehong anyo ng dati)
write_dbphp() {   # $1 file  $2 host $3 user $4 pass $5 db  $6 group
    local tmp; tmp="$(umask 077; mktemp "$CFG/.dbphp.XXXXXX")"
    php -r '$v = array_map(fn($x) => var_export($x, true), array_slice($argv, 1));
            echo "<?php\n    \$host = {$v[0]};\n    \$user = {$v[1]};\n    \$pass = {$v[2]};\n    \$db   = {$v[3]};\n    \$conn = new mysqli(\$host, \$user, \$pass, \$db);\n    if (\$conn->connect_error) {\n        die(\"Connection failed: \" . \$conn->connect_error);\n    }\n";' \
        "$2" "$3" "$4" "$5" > "$tmp"
    chown root:"$6" "$tmp"; chmod 640 "$tmp"
    mv -f "$tmp" "$1"
    command -v restorecon >/dev/null && restorecon "$1" 2>/dev/null || true
}

case "$CMD" in
setup)
    root_login                                          # db_admin.php kung meron, kung wala db.php (root pa)
    # (a) app account + subok
    APP_PASS="$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 32)"
    mysql --defaults-extra-file="$MYCNF" -e "
        CREATE USER IF NOT EXISTS '$APP_USER'@'$APP_HOST' IDENTIFIED BY '$(sq "$APP_PASS")';
        ALTER USER '$APP_USER'@'$APP_HOST' IDENTIFIED BY '$(sq "$APP_PASS")';
        GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER,
              CREATE TEMPORARY TABLES, LOCK TABLES, CREATE VIEW, SHOW VIEW, EXECUTE
              ON \`$DB_ESC\`.* TO '$APP_USER'@'$APP_HOST';"
    T="$(umask 077; mktemp)"; printf '[client]\nhost=%s\nuser=%s\npassword="%s"\n' "$R_HOST" "$APP_USER" "$APP_PASS" > "$T"
    if ! mysql --defaults-extra-file="$T" -N "$R_DB" -e "SELECT COUNT(*) FROM user_tb" >/dev/null; then rm -f "$T"; die "The new account could not read $R_DB. Nothing was changed for the web."; fi
    rm -f "$T"
    echo "(a) App account $APP_USER@$APP_HOST ready (only $R_DB)."
    # Logs > Database: basa ng sariling audit table lang (kapag naka-setup na ang db_audit_setup.sh)
    AUDIT_T=$([ "$ENVN" = staging ] && echo log_staging || echo log_production)
    if [ "$(mysql --defaults-extra-file="$MYCNF" -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='itsm_audit' AND TABLE_NAME='$AUDIT_T'")" = 1 ]; then
        mysql --defaults-extra-file="$MYCNF" -e "GRANT SELECT ON itsm_audit.$AUDIT_T TO '$APP_USER'@'$APP_HOST'"
        echo "    $APP_USER can also read itsm_audit.$AUDIT_T (Logs > Database)."
    fi
    # (b) grant sa naka-link na MySQL accounts; HINTO kapag may account na wala sa MySQL (hindi siya makakapag-sign in)
    MISSING=""
    for U in $(mysql --defaults-extra-file="$MYCNF" -N "$R_DB" -e "SELECT DISTINCT dbms_user FROM user_integration_tb WHERE dbms_on = 1 AND dbms_user <> ''"); do
        [[ "$U" =~ ^[A-Za-z0-9_.@-]{1,80}$ ]] || continue
        HOSTS="$(mysql --defaults-extra-file="$MYCNF" -N -e "SELECT Host FROM mysql.user WHERE User = '$(sq "$U")'")"
        if [ -z "$HOSTS" ]; then MISSING="$MISSING $U"; continue; fi
        for H in $HOSTS; do
            mysql --defaults-extra-file="$MYCNF" -e "GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DB_ESC\`.* TO '$(sq "$U")'@'$(sq "$H")'"
            echo "(b) $U@$H: SELECT, INSERT, UPDATE, DELETE on $R_DB"
        done
    done
    [ -z "$MISSING" ] || die "These linked MySQL accounts do not exist:$MISSING. Create them (or turn off their Database account in Users > Edit), then run setup again. The web was not changed."
    # (c) root login para sa worker lang (ito rin ang nagbubukas ng per-user sign-in)
    if [ ! -f "$ADM" ]; then
        cp -p "$DBF" "$ADM.new"; chown root:"$WGROUP" "$ADM.new"; chmod 640 "$ADM.new"; mv -f "$ADM.new" "$ADM"
        command -v restorecon >/dev/null && restorecon "$ADM" 2>/dev/null || true
    fi
    echo "(c) Root login kept for the Control Panel worker only: $ADM (root:$WGROUP 640)."
    # (d) web -> app account
    write_dbphp "$DBF" "$R_HOST" "$APP_USER" "$APP_PASS" "$R_DB" apache
    echo "(d) Done. The web uses $APP_USER (not root). Users with a linked MySQL account now work as their own MySQL account."
    echo "    Undo: sudo bash scripts/db_accounts_setup.sh undo $ENVN"
    ;;
grant|grant-linked)
    root_login
    if [ "$CMD" = grant ]; then
        [[ "$ARG" =~ ^[A-Za-z0-9_.@-]{1,80}$ ]] || die "Give the MySQL username: grant $ENVN <username>"
        USERS="$ARG"
    else
        USERS="$(mysql --defaults-extra-file="$MYCNF" -N "$R_DB" -e "SELECT DISTINCT dbms_user FROM user_integration_tb WHERE dbms_on = 1 AND dbms_user <> ''")"
        [ -n "$USERS" ] || { echo "No ITSM user has a linked MySQL account."; exit 0; }
    fi
    for U in $USERS; do
        [[ "$U" =~ ^[A-Za-z0-9_.@-]{1,80}$ ]] || { echo "  skip: invalid name"; continue; }
        HOSTS="$(mysql --defaults-extra-file="$MYCNF" -N -e "SELECT Host FROM mysql.user WHERE User = '$(sq "$U")'")"
        [ -n "$HOSTS" ] || { echo "  $U: no such MySQL account (create it first)"; continue; }
        for H in $HOSTS; do
            mysql --defaults-extra-file="$MYCNF" -e "GRANT SELECT, INSERT, UPDATE, DELETE ON \`$DB_ESC\`.* TO '$(sq "$U")'@'$(sq "$H")'"
            echo "  $U@$H: SELECT, INSERT, UPDATE, DELETE on $R_DB"
        done
    done
    ;;
status)
    j="$(read_cfg "$DBF")"; echo "Web (db.php) uses: $(json_get "$j" 1)@$(json_get "$j" 0)  database $(json_get "$j" 3)"
    [ -f "$ADM" ] && echo "Worker (db_admin.php): $(stat -c '%U:%G %a' "$ADM")" || echo "Worker: uses db.php (no db_admin.php yet)"
    root_login
    echo "Linked MySQL accounts of ITSM users:"
    mysql --defaults-extra-file="$MYCNF" -N "$R_DB" -e "SELECT DISTINCT dbms_user FROM user_integration_tb WHERE dbms_on = 1 AND dbms_user <> ''" | while read -r U; do
        for H in $(mysql --defaults-extra-file="$MYCNF" -N -e "SELECT Host FROM mysql.user WHERE User = '$(sq "$U")'"); do
            echo "  $U@$H:"; mysql --defaults-extra-file="$MYCNF" -N -e "SHOW GRANTS FOR '$(sq "$U")'@'$(sq "$H")'" | grep -v "IDENTIFIED BY" | sed 's/^/    /'
        done
    done
    ;;
undo)
    [ -f "$ADM" ] || die "Nothing to undo (no db_admin.php)."
    cp -p "$ADM" "$DBF.new"; chown root:apache "$DBF.new"; chmod 640 "$DBF.new"; mv -f "$DBF.new" "$DBF"
    rm -f "$ADM"
    command -v restorecon >/dev/null && restorecon "$DBF" 2>/dev/null || true
    echo "The web uses the root login again. The MySQL account $APP_USER was kept (drop it by hand if not needed)."
    ;;
*)
    grep '^#  GAMIT' -A8 "$0" | sed 's/^# *//'; exit 1 ;;
esac
