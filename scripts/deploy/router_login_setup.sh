#!/usr/bin/env bash
# ============================================================================
#  ROUTER: /login NG v2.05   (isang beses, BAGO i-release ang v2.05)
# ============================================================================
#  ANO ITO : Idinadagdag sa router ng production na ang /login, /logout,
#            /forgot-password at /reset-password ay laging sa Live.
#            Kung hindi, ang naka-login sa lumang version ay mapupunta sa
#            404 kapag nag-login ulit habang gradual ang release.
#  GAMIT   : sudo bash scripts/deploy/router_login_setup.sh           (ipapakita lang)
#            sudo bash scripts/deploy/router_login_setup.sh --apply
#  DATA    : /var/www/html/Koppel-ITSM/.htaccess
#  OUTPUT  : Mensahe. Backup: /root/itsm_router_before_v3
# ============================================================================
set -euo pipefail
F="${ITSM_ROUTER:-/var/www/html/Koppel-ITSM/.htaccess}"
NEW='RewriteCond %{REQUEST_URI} !/(?:login|logout|forgot-password|reset-password)/?$'
grep -q ITSM-ROUTER "$F" || { echo "$F is not the router."; exit 1; }
grep -qF "$NEW" "$F" && { echo "Already added."; exit 0; }
grep -qF 'RewriteCond %{REQUEST_URI} !/login\.php$' "$F" || { echo "The expected line was not found. Nothing was changed."; exit 1; }
echo "Will add to $F:"; echo "  $NEW"
[ "${1:-}" = --apply ] || { echo "Nothing was changed. Run again with --apply."; exit 0; }
[ -n "${ITSM_ROUTER:-}" ] || cp -p "$F" /root/itsm_router_before_v3
T=$(mktemp); L="$NEW" awk '{print} index($0,"!/login\\.php$"){print ENVIRON["L"]}' "$F" > "$T"
cat "$T" > "$F"; rm -f "$T"
grep -qF "$NEW" "$F" && echo "Done."
