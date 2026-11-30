#!/bin/bash
# ============================================================================
#  SECURE CREDENTIALS
# ============================================================================
#  ANO ITO : Inililipat ang mga file na may password (database at email)
#            palabas ng web folder, para hindi sila maabot ng browser.
#            Binubura rin nito ang /var/www/html/info.php (phpinfo page).
#
#  GAMIT   : Isang beses sa bawat server, mula sa loob ng project:
#                sudo bash scripts/secure_credentials.sh
#            Ligtas ulitin: kapag nailipat na, wala na itong babaguhin.
#
#  DATA    : Kinukuha mula sa:
#              ITSM/includes/db.php          (database ng admin portal)
#              ITSM/user/includes/db.php     (database ng user portal)
#              ITSM/shared/config/mail.php   (SMTP login ng email)
#
#  OUTPUT  : /var/www/koppel-itsm-config/<staging|production>/db.php
#            /var/www/koppel-itsm-config/<staging|production>/mail.php
#              (may-ari: root, grupo: apache, mode 640)
#            Ang dalawang db.php sa web folder ay nagiging maikling "loader"
#            na walang password. Binubura ang mail.php sa web folder.
#            Kapag may pumalya sa test sa dulo, ibinabalik sa dati ang lahat.
# ============================================================================

set -euo pipefail

# ----------------------------------------------------------------------------
#  SETTINGS
#  Ang mga ITSM_* ay pang-test lang; sa normal na takbo, default ang gamit.
# ----------------------------------------------------------------------------
REPO="${ITSM_REPO:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
APP="$REPO/ITSM"
CONF_ROOT="${ITSM_CONF_ROOT:-/var/www/koppel-itsm-config}"
INFO_FILE="${ITSM_INFO_FILE:-/var/www/html/info.php}"
WEB_USER="${ITSM_WEB_USER:-apache}"
TEST="${ITSM_TEST:-0}"

# Parehong tuntunin ng PHP (shared/helpers/config_path.php): "staging" sa path
case "$REPO" in
    *staging*) ENV_NAME=staging ;;
    *)         ENV_NAME=production ;;
esac
CONF="$CONF_ROOT/$ENV_NAME"

DB_ADMIN="$APP/includes/db.php"
DB_USER="$APP/user/includes/db.php"
MAIL_WEB="$APP/shared/config/mail.php"

say()  { echo "  $*"; }
fail() { echo "ERROR: $*" >&2; exit 1; }

if [ "$TEST" != "1" ] && [ "$(id -u)" != "0" ]; then
    fail "Kailangan ng sudo:  sudo bash scripts/secure_credentials.sh"
fi

[ -f "$DB_ADMIN" ] || fail "Wala ang $DB_ADMIN (kopyahin muna ang db.example.php)."
[ -f "$DB_USER" ]  || fail "Wala ang $DB_USER (kopyahin muna ang db.example.php)."

echo "Project : $REPO  ($ENV_NAME)"
echo "Ililipat: $CONF"

# ----------------------------------------------------------------------------
#  is_loader <file>
#  ANO ITO : Sinasabi kung ang db.php ay "loader" na (walang password).
#  OUTPUT  : exit code 0 kapag loader na, 1 kapag may password pa.
# ----------------------------------------------------------------------------
is_loader() { grep -q "itsm_config_file" "$1"; }

# ----------------------------------------------------------------------------
#  db_settings <file>
#  ANO ITO : Kinukuha ang host/user/pass/db na mga linya, para maikumpara
#            ang dalawang db.php nang hindi apektado ng spaces at comments.
#  OUTPUT  : ang apat na linya, walang spaces
# ----------------------------------------------------------------------------
db_settings() { grep -E '^[[:space:]]*\$(host|user|pass|db)[[:space:]]*=' "$1" | tr -d ' \t'; }

# ----------------------------------------------------------------------------
#  write_loader <file> <relative path papunta sa config_path.php>
#  ANO ITO : Pinapalitan ang laman ng db.php ng maikling loader. Hindi
#            nagbabago ang may-ari at permission ng file.
#  OUTPUT  : db.php na walang password; binabasa ang totoong settings mula
#            sa folder sa labas ng web folder.
# ----------------------------------------------------------------------------
write_loader() {
    cat > "$1" <<EOF
<?php
/*
 * ============================================================================
 *  DATABASE CONFIG (LOADER)
 * ============================================================================
 *  ANO ITO : Walang password dito. Ang totoong database settings ay nasa
 *            labas ng web folder:
 *              /var/www/koppel-itsm-config/<staging|production>/db.php
 *            (ginawa ng scripts/secure_credentials.sh)
 *
 *  GAMIT   : include 'includes/db.php';   // gaya ng dati
 *
 *  DATA    : shared/helpers/config_path.php -> itsm_config_file('db.php')
 *
 *  OUTPUT  : \$conn  (mysqli connection)
 * ============================================================================
 */
require_once __DIR__ . '$2';

\$itsmDbFile = itsm_config_file('db.php');

if (\$itsmDbFile === null) {
    http_response_code(500);
    die('Database config not found.');
}

require \$itsmDbFile;
unset(\$itsmDbFile);
EOF
}

# ----------------------------------------------------------------------------
#  rollback
#  ANO ITO : Ibinabalik ang mga file sa web folder kapag pumalya ang test.
#  DATA    : ang mga kopyang nailipat na sa $CONF
# ----------------------------------------------------------------------------
MOVED_DB=0
MOVED_MAIL=0
rollback() {
    echo "Ibinabalik sa dati..."
    if [ "$MOVED_DB" = "1" ]; then
        cat "$CONF/db.php" > "$DB_ADMIN"
        cat "$CONF/db.php" > "$DB_USER"
        rm -f "$CONF/db.php"
    fi
    if [ "$MOVED_MAIL" = "1" ]; then
        if [ ! -f "$MAIL_WEB" ]; then
            cp "$CONF/mail.php" "$MAIL_WEB"
            chmod 640 "$MAIL_WEB"
            [ "$TEST" = "1" ] || chown --reference="$APP/shared/config/mail.example.php" "$MAIL_WEB"
        fi
        rm -f "$CONF/mail.php"
    fi
}

# ----------------------------------------------------------------------------
#  1. FOLDER SA LABAS NG WEB FOLDER
# ----------------------------------------------------------------------------
mkdir -p "$CONF"

# ----------------------------------------------------------------------------
#  2. DATABASE SETTINGS
# ----------------------------------------------------------------------------
if [ -f "$CONF/db.php" ]; then
    say "db.php  : nasa labas na ng web folder"
else
    if is_loader "$DB_ADMIN" || is_loader "$DB_USER"; then
        fail "Loader na ang db.php pero wala ang $CONF/db.php. Ilagay muna doon ang totoong settings."
    fi
    if [ "$(db_settings "$DB_ADMIN")" != "$(db_settings "$DB_USER")" ]; then
        fail "Magkaiba ang settings ng dalawang db.php. Pagparehuhin muna bago ituloy."
    fi
    cp "$DB_ADMIN" "$CONF/db.php"
    MOVED_DB=1
    say "db.php  : nailipat"
fi

is_loader "$DB_ADMIN" || write_loader "$DB_ADMIN" "/../shared/helpers/config_path.php"
is_loader "$DB_USER"  || write_loader "$DB_USER"  "/../../shared/helpers/config_path.php"

# ----------------------------------------------------------------------------
#  3. MAIL (SMTP) SETTINGS
# ----------------------------------------------------------------------------
if [ -f "$CONF/mail.php" ]; then
    say "mail.php: nasa labas na ng web folder"
elif [ -f "$MAIL_WEB" ]; then
    cp "$MAIL_WEB" "$CONF/mail.php"
    MOVED_MAIL=1
    say "mail.php: nailipat"
else
    say "mail.php: WALA. Kopyahin ang ITSM/shared/config/mail.example.php sa $CONF/mail.php at punan."
fi

# ----------------------------------------------------------------------------
#  4. MAY-ARI AT PERMISSION
#     root ang may-ari; ang web server (apache) ay nakakabasa lang.
# ----------------------------------------------------------------------------
chmod 750 "$CONF_ROOT" "$CONF"
find "$CONF" -type f -exec chmod 640 {} +

if [ "$TEST" != "1" ]; then
    chown -R "root:$WEB_USER" "$CONF_ROOT"
    command -v restorecon >/dev/null 2>&1 && restorecon -R "$CONF_ROOT"
fi

# ----------------------------------------------------------------------------
#  5. TEST: nakakakonekta pa ba ang app?
#     ANO ITO : Pinapatakbo ang db.php ng dalawang portal at ang mailer
#               bilang web server user, tapos binubuksan ang login page.
#     OUTPUT  : Tuloy kapag pumasa lahat; rollback kapag may pumalya.
# ----------------------------------------------------------------------------
run_php() {
    if [ "$TEST" = "1" ]; then
        ITSM_CONFIG_DIR="$CONF" php -r "$1"
    else
        runuser -u "$WEB_USER" -- php -r "$1"
    fi
}

# Pumapasa lang kapag nai-print ng PHP ang "ITSM_OK". (Hindi sapat ang exit
# code: ang die("Connection failed") ng db.php ay nag-e-exit pa rin ng 0.)
check() {
    local label="$1" code="$2"
    if run_php "$code" 2>/dev/null | grep -q "ITSM_OK"; then
        say "test $label: OK"
    else
        say "test $label: PUMALYA"
        rollback
        fail "Hindi pumasa ang test ($label). Walang nabago."
    fi
}

check "database (admin)" "require '$DB_ADMIN'; if (\$conn instanceof mysqli && \$conn->ping()) { echo 'ITSM_OK'; }"
check "database (user) " "require '$DB_USER';  if (\$conn instanceof mysqli && \$conn->ping()) { echo 'ITSM_OK'; }"

if [ -f "$CONF/mail.php" ]; then
    check "mail settings   " "require '$APP/shared/helpers/mailer.php'; itsm_mailer(); echo 'ITSM_OK';"
fi

# Sa totoong Apache (kasama ang SELinux): dapat lumabas pa rin ang login page
if [ "$TEST" != "1" ] && command -v curl >/dev/null 2>&1; then
    case "$REPO" in
        /var/www/html/*)
            URL="http://localhost/${REPO#/var/www/html/}/ITSM/user/index.php?page=login"
            if curl -s --max-time 20 "$URL" | grep -q "User Portal"; then
                say "test login page      : OK"
            else
                say "test login page      : PUMALYA ($URL)"
                rollback
                fail "Hindi lumabas ang login page sa Apache. Walang nabago."
            fi
            ;;
    esac
fi

# ----------------------------------------------------------------------------
#  6. LINISIN ANG WEB FOLDER
# ----------------------------------------------------------------------------
if [ -f "$CONF/mail.php" ] && [ -f "$MAIL_WEB" ]; then
    rm -f "$MAIL_WEB"
    say "binura  : ITSM/shared/config/mail.php (nasa labas na ang kopya)"
fi

if [ -f "$INFO_FILE" ]; then
    rm -f "$INFO_FILE"
    say "binura  : $INFO_FILE"
fi

echo "Tapos. Ang credentials ay nasa $CONF"
