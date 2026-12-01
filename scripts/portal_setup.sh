#!/bin/bash
# ============================================================================
#  PORTAL SETUP - http://portal.koppel-itsm.local (walang :8080)
# ============================================================================
#  ANO ITO : Nagdadagdag ng Apache virtual host sa port 80 para sa pangalan ng
#            portal. Ang IP (http://115.88.1.63/...) at ang :8080 ay gumagana pa
#            rin gaya ng dati. Reload lang ang Apache: walang napuputol.
#  GAMIT   : sudo bash scripts/portal_setup.sh itsm      portal = Koppel ITSM
#            sudo bash scripts/portal_setup.sh solus     portal = laman ng :8080 (may guard)
#            sudo bash scripts/portal_setup.sh guard     harang lang sa hacker files ng :8080
#            sudo bash scripts/portal_setup.sh remove    ibalik sa dati
#            bash scripts/portal_setup.sh print itsm|solus    ipakita lang
#  DATA    : /home/solus , /var/www/html
#  OUTPUT  : /etc/httpd/conf.d/00-itsm-portal.conf (vhost), zz-solus-guard.conf (harang)
#            Kapag may mali sa config, kusang ibinabalik ang dati.
# ============================================================================
set -euo pipefail
NAME=portal.koppel-itsm.local
IP=115.88.1.63
SOLUS=/home/solus
D=/etc/httpd/conf.d
VH=$D/00-itsm-portal.conf
GD=$D/zz-solus-guard.conf
CI=$SOLUS/application/config/config.php

vhost() {
    cat <<CONF
# Ginawa ng scripts/portal_setup.sh ($1)
# Una = default: IP at ibang pangalan ay tuloy sa dating /var/www/html
<VirtualHost *:80>
    ServerName $IP
    DocumentRoot "/var/www/html"
</VirtualHost>
<VirtualHost *:80>
    ServerName $NAME
CONF
    if [ "$1" = itsm ]; then cat <<CONF
    DocumentRoot "/var/www/html"
    RedirectMatch 302 ^/(?:index\.php)?\$ /Koppel-ITSM/ITSM/user/index.php
</VirtualHost>
CONF
    else cat <<CONF
    DocumentRoot "$SOLUS"
    <Directory "$SOLUS">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
CONF
    fi
}
# index.php lang ng app ang puwedeng tumakbo. Lahat ng ibang script ay 403.
guard() {
    cat <<CONF
# Ginawa ng scripts/portal_setup.sh (guard)
<Directory "$SOLUS">
    Options -Indexes
    <FilesMatch "(?i)\.(php[0-9]?|phar|phtml|pht|phps|shtml|inc|cgi|pl|py|sh|bak|old)\$">
        Require all denied
    </FilesMatch>
    <FilesMatch "^(dirty|ouch\.txt|venti\.txt|error_log|_htaccess|_gitignore)\$">
        Require all denied
    </FilesMatch>
    <FilesMatch "^index\.php\$">
        Require all granted
    </FilesMatch>
</Directory>
<DirectoryMatch "^$SOLUS/[^/]+/">
    <FilesMatch "(?i)\.(php[0-9]?|phar|phtml|pht|phps|shtml|inc|cgi|pl|py|sh)(\.|\$)">
        Require all denied
    </FilesMatch>
</DirectoryMatch>
<DirectoryMatch "^$SOLUS/(application|system|test|tests|vendor|l|m|u|w)(/|\$)">
    Require all denied
</DirectoryMatch>
CONF
}

case "${1:-}" in
    print) case "${2:-}" in itsm) vhost itsm ;; solus) vhost solus; guard ;; guard) guard ;; *) echo "Use: $0 print itsm|solus|guard"; exit 1 ;; esac; exit 0 ;;
    itsm|solus|guard|remove) ;;
    *) grep '^#  GAMIT' -A4 "$0" | sed 's/^# *//'; exit 1 ;;
esac
[ "$(id -u)" = 0 ] || { echo "Run as root: sudo bash $0 $1"; exit 1; }

# ---------- BACKUP (para maibalik) ----------
B=$(mktemp -d)
for f in "$VH" "$GD"; do [ -f "$f" ] && cp -p "$f" "$B/" || true; done
[ -f "$CI" ] && cp -p "$CI" "$B/ci.php" || true
undo() {
    for f in "$VH" "$GD"; do if [ -f "$B/$(basename "$f")" ]; then cp -p "$B/$(basename "$f")" "$f"; else rm -f "$f"; fi; done
    if [ -f "$B/ci.php" ]; then cat "$B/ci.php" > "$CI"; fi
}

# ---------- ISULAT ----------
trap 'echo "Something failed. Putting everything back."; undo' ERR
case "$1" in
    itsm)   vhost itsm > "$VH" ;;
    solus)
        vhost solus > "$VH"; guard > "$GD"
        # base_url ng app: portal kapag sa portal pumasok; kung hindi, ang dating :8080 (mga kilalang pangalan lang)
        grep -q "'$NAME'" "$CI" || { cp -pn "$CI" "/root/solus_config_before_portal.php"; sed -i "s#^[\$]config\['base_url'\] = 'http://$IP:8080/';#\$config['base_url'] = (\$_SERVER['HTTP_HOST'] ?? '') === '$NAME' ? 'http://$NAME/' : 'http://$IP:8080/';#" "$CI"; }
        grep -q "'$NAME'" "$CI" || { echo "The base_url line was not found in $CI."; false; }
        ;;
    guard)  guard > "$GD" ;;
    remove)
        rm -f "$VH" "$GD"
        [ ! -f "$CI" ] || sed -i "s#^[\$]config\['base_url'\] = (.*'http://$IP:8080/';#\$config['base_url'] = 'http://$IP:8080/';#" "$CI"
        ;;
esac
for f in "$VH" "$GD"; do [ ! -f "$f" ] || { chmod 644 "$f"; restorecon "$f" 2>/dev/null || true; }; done
httpd -t
trap - ERR
systemctl reload httpd || { undo; systemctl reload httpd || true; echo "Reload failed. Everything was put back."; exit 1; }
sleep 2

# ---------- SURIIN ----------
bad=0
t() { local c; c=$(curl -s ${6:-} -o /dev/null -m 15 -w '%{http_code}' -H "Host: $2" "http://127.0.0.1:$3$4" || true); if [[ " $5 " == *" $c "* ]]; then echo "OK    $1 ($c)"; else echo "WRONG $1 ($c, expected $5)"; bad=1; fi; }
t "IP: Koppel ITSM"          "$IP" 80 "/Koppel-ITSM/ITSM/user/index.php?page=login" "200" -L
t "IP: staging"              "$IP" 80 "/Koppel-ITSM-staging/ITSM/user/index.php?page=login" "200" -L
[ "$1" != itsm ]  || { t "Portal: home"  "$NAME" 80 "/" "302"; t "Portal: login" "$NAME" 80 "/Koppel-ITSM/ITSM/user/index.php?page=login" "200" -L; }
[ "$1" != solus ] || t "Portal: home"    "$NAME" 80 "/" "200"
t ":8080 app"                "$IP" 8080 "/" "200"
if [ -f "$GD" ]; then for x in /gshell.php /untitled.php /uploads/wcards/adminer.php /w/hex.php; do t "Blocked $x" "$IP" 8080 "$x" "403 404"; done; fi
if [ "$bad" = 1 ]; then undo; systemctl reload httpd; echo "A check failed, so everything was put back."; exit 1; fi
rm -rf -- "${B:?}"
[ "$1" = remove ] && echo "Removed." || echo "Done. Open http://$NAME/"
