#!/usr/bin/env bash
# ============================================================================
#  DALAWANG PRODUCTION (blue-green) - ISANG BESES LANG
# ============================================================================
#  ANO ITO : Ginagawa ang Production 1 at Production 2 mula sa kasalukuyang
#            production. HINDI nagbabago ang link ng users (/Koppel-ITSM/).
#              /var/www/html/Koppel-ITSM-1   kasalukuyang production (inilipat)
#              /var/www/html/Koppel-ITSM-2   kaparehong kopya ng code
#              /var/www/html/Koppel-ITSM     router lang (.htaccess)
#              /var/www/koppel-itsm-data     uploads + QR (iisa para sa dalawa)
#              /var/www/koppel-itsm-slots    kung alin ang Live
#              /var/www/koppel-itsm-config/production   database settings
#            Hindi ginagalaw ang database. Naka-login pa rin ang users.
#  GAMIT   : sudo bash scripts/deploy/slots_setup.sh            (ipapakita muna ang gagawin)
#            sudo bash scripts/deploy/slots_setup.sh --apply
#            sudo bash scripts/deploy/slots_setup.sh --undo     (ibalik; bago ang unang release lang)
#  OUTPUT  : Mensahe sa terminal.
# ============================================================================
set -euo pipefail
WEB="${ITSM_WEB:-/var/www/html}"; VAR="${ITSM_VAR:-/var/www}"; OWN="${ITSM_OWNER:-administrator}"; GRP="${ITSM_GROUP:-apache}"
P="$WEB/Koppel-ITSM"; S="$VAR/koppel-itsm-slots"; DATA="$VAR/koppel-itsm-data"; CONF="$VAR/koppel-itsm-config/production"
DIRS=(ITSM/uploads ITSM/user/uploads ITSM/admin/inventory/qrcodes)
[ -n "${ITSM_WEB:-}" ] || [ "$(id -u)" = 0 ] || { echo "Run as root: sudo bash $0"; exit 1; }
label() { command -v chcon >/dev/null && chcon "$@" 2>/dev/null || true; }

if [ "${1:-}" = --undo ]; then
    [ -d "$P-1" ] && [ -f "$P/.htaccess" ] && grep -q ITSM-ROUTER "$P/.htaccess" || { echo "Not set up."; exit 1; }
    [ ! -f "$P-1/release.json" ] && [ ! -f "$P-2/release.json" ] && [ ! -e "$S/active2" ] || { echo "A release was already made. Use Roll back in the Control Panel instead."; exit 1; }
    for d in "${DIRS[@]}"; do if [ -L "$P-1/$d" ]; then rm "$P-1/$d"; mv "$DATA/$d" "$P-1/$d"; fi; done
    rm -f "$P-1/.realtime"
    sed -i '/# ITSM-SLOT-GUARD/,/# ITSM-SLOT-GUARD-END/d' "$P-1/.htaccess"
    rm "$P/.htaccess"; rmdir "$P"; mv "$P-1" "$P"
    rm -rf "$P-2"
    if [ -f "$S/state.json" ] || [ -d "$S/presence" ]; then rm -rf "$S"; fi
    echo "Undone. Production is one folder again. ($CONF and $DATA were kept.)"; exit 0
fi
[ -d "$P/ITSM" ] && [ ! -L "$P" ] || { echo "$P is not a normal production folder (already set up?)"; exit 1; }
for x in "$P-1" "$P-2"; do [ ! -e "$x" ] || { echo "$x already exists."; exit 1; }; done
[ -f "$P/ITSM/includes/db.php" ] || { echo "Missing $P/ITSM/includes/db.php"; exit 1; }
echo "Will do:"
echo "  1. $P  ->  $P-1   (Production 1, stays live)"
echo "  2. Copy of the code ->  $P-2   (Production 2, standby)"
echo "  3. Uploads and QR codes ->  $DATA   (shared by both)"
echo "  4. Router in $P ; live flags in $S ; settings in $CONF"
echo "  Size of shared files: $(du -shc $(for d in "${DIRS[@]}"; do [ -d "$P/$d" ] && echo "$P/$d"; done) 2>/dev/null | tail -1 | cut -f1)"
[ "${1:-}" = --apply ] || { echo; echo "Nothing was changed. Run again with --apply."; exit 0; }

# ---------- settings ng production (kopya; hindi ginagalaw ang dati) ----------
mkdir -p "$CONF"; chgrp "$GRP" "$CONF"; chmod 750 "$CONF"
if [ ! -f "$CONF/db.php" ]; then install -m 0640 -g "$GRP" "$P/ITSM/includes/db.php" "$CONF/db.php"; fi
STG="$VAR/koppel-itsm-config/staging/mail.php"
if [ ! -f "$CONF/mail.php" ] && [ -f "$STG" ]; then install -m 0640 -g "$GRP" "$STG" "$CONF/mail.php"; echo "Email settings were copied from staging. Check $CONF/mail.php"; fi
command -v restorecon >/dev/null && restorecon -R "$VAR/koppel-itsm-config" 2>/dev/null || true

# ---------- flags ng router ----------
mkdir -p "$S/presence/1" "$S/presence/2"
chown "$OWN:$GRP" "$S" "$S/presence"; chmod 755 "$S" "$S/presence"
chown "$OWN:$GRP" "$S/presence/1" "$S/presence/2"; chmod 2775 "$S/presence/1" "$S/presence/2"
if command -v semanage >/dev/null && [ "$VAR" = /var/www ]; then
    semanage fcontext -a -t httpd_sys_content_t "$S(/.*)?" 2>/dev/null || true
    semanage fcontext -a -t httpd_sys_rw_content_t "$S/presence(/.*)?" 2>/dev/null || true
    semanage fcontext -a -t httpd_sys_rw_content_t "$DATA(/.*)?" 2>/dev/null || true
    for d in "${DIRS[@]}"; do semanage fcontext -a -t httpd_sys_rw_content_t "$WEB/Koppel-ITSM-[12]/$d(/.*)?" 2>/dev/null || true; done
    restorecon -R "$S"
fi
label -R -t httpd_sys_content_t "$S"; label -R -t httpd_sys_rw_content_t "$S/presence"
command -v setfacl >/dev/null && setfacl -d -m "u:$OWN:rwX,g:$GRP:rwX" "$S/presence/1" "$S/presence/2" 2>/dev/null || true

# ---------- Production 2: kopya ng code (wala ang data at .git) ----------
X=(--exclude=/.git --exclude=/ITSM/.git); for d in "${DIRS[@]}"; do X+=("--exclude=/$d"); done
mkdir "$P-2.new"; rsync -a "${X[@]}" "$P/" "$P-2.new/"

# ---------- shared data + .realtime ----------
mkdir -p "$DATA/.realtime"
chown "$OWN:$GRP" "$DATA" "$DATA/.realtime"; chmod 755 "$DATA"; chmod 750 "$DATA/.realtime"
guard() { printf '%s\n' '# ITSM-SLOT-GUARD  (ang link ay laging /Koppel-ITSM/)' 'RewriteEngine On' 'RewriteRule (^|/)\. - [R=404,L]' 'RewriteCond %{THE_REQUEST} \s/+Koppel-ITSM-[12]/' 'RewriteRule ^(.*)$ /Koppel-ITSM/$1 [R=302,L]' '# ITSM-SLOT-GUARD-END' | cat - "$1" > "$1.new"; cat "$1.new" > "$1"; rm "$1.new"; }
mkdir "$P.router"
cat > "$P.router/.htaccess" <<HT
# ============================================================================
#  ITSM-ROUTER  (scripts/deploy/slots_setup.sh)
# ============================================================================
#  ANO ITO : Pinipili kung Production 1 o Production 2 ang sasagot.
#            active2 = 2 ang Live ; drainN + cookie ITSM_SLOT=N = tuloy sa luma
#            (login page: laging sa Live) ; preview = admin na sumisilip sa standby
#  DATA    : $S   (binabago ng Control Panel; walang restart)
# ============================================================================
Options -Indexes
RewriteEngine On
RewriteRule (^|/)\. - [R=404,L]
RewriteRule ^ - [E=ITSM_TO:1]
RewriteCond $S/active2 -f
RewriteRule ^ - [E=ITSM_TO:2]
RewriteCond %{HTTP_COOKIE} (?:^|;\s*)ITSM_SLOT=([12])(?:;|\$)
RewriteCond $S/drain%1 -f
RewriteCond %{QUERY_STRING} !(?:^|&)page=login(?:&|\$)
RewriteCond %{REQUEST_URI} !/login\.php\$
RewriteCond %{REQUEST_URI} !/(?:login|logout|forgot-password|reset-password)/?\$
RewriteCond %{HTTP_COOKIE} (?:^|;\s*)ITSM_SLOT=([12])(?:;|\$)
RewriteRule ^ - [E=ITSM_TO:%1]
RewriteCond %{HTTP_COOKIE} (?:^|;\s*)ITSM_PREVIEW=([0-9a-f]{32})(?:;|\$)
RewriteCond $S/preview-%1 -f
RewriteCond $S/active2 !-f
RewriteRule ^ - [E=ITSM_TO:2,S=1]
RewriteCond %{HTTP_COOKIE} (?:^|;\s*)ITSM_PREVIEW=([0-9a-f]{32})(?:;|\$)
RewriteCond $S/preview-%1 -f
RewriteCond $S/active2 -f
RewriteRule ^ - [E=ITSM_TO:1]
RewriteRule ^(.*)\$ /Koppel-ITSM-%{ENV:ITSM_TO}/\$1 [L]
HT
chmod 755 "$P.router"; chmod 644 "$P.router/.htaccess"
label -R -t httpd_sys_content_t "$P.router"

# ---------- paglipat (mabilis; parehong disk) ----------
mv "$P" "$P-1"; mv "$P.router" "$P"; mv "$P-2.new" "$P-2"
for d in "${DIRS[@]}"; do
    mkdir -p "$(dirname "$DATA/$d")" "$(dirname "$P-2/$d")"
    if [ -d "$P-1/$d" ] && [ ! -L "$P-1/$d" ]; then mv "$P-1/$d" "$DATA/$d"; else mkdir -p "$DATA/$d"; chown "$OWN:$GRP" "$DATA/$d"; chmod 2775 "$DATA/$d"; fi
    ln -s "$DATA/$d" "$P-1/$d"; ln -s "$DATA/$d" "$P-2/$d"
done
for n in 1 2; do ln -sfn "$DATA/.realtime" "$P-$n/.realtime"; guard "$P-$n/.htaccess"; done
chown -h "$OWN" "$P-1" "$P-2" "$P"; chown -R "$OWN:$GRP" "$P-2"; find "$P-1" -path "$P-1/.git" -prune -o -user root -exec chown -h "$OWN" {} + 2>/dev/null || true
[ "$VAR" != /var/www ] || { restorecon -R "$DATA" "$P" 2>/dev/null || true; label -R -t httpd_sys_rw_content_t "$DATA"; }
printf '{"ready":0,"rollback":0,"switched_at":0}' > "$S/state.json"; chown "$OWN:$GRP" "$S/state.json"; chmod 644 "$S/state.json"
echo
echo "Done. Production 1 is live, Production 2 is on standby."
echo "From now on, do NOT use git pull in production. Release from the Control Panel."
