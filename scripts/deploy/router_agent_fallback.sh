#!/usr/bin/env bash
# ============================================================================
#  ROUTER: MACHINE ENDPOINTS  (PC Monitor, Network Monitor push, agent updates)
# ============================================================================
#  ANO ITO : Idinadagdag sa router (/var/www/html/Koppel-ITSM/.htaccess) ang
#            rule para sa mga tinatawag ng MAKINA, hindi ng user:
#              ITSM/pcinv_agent.php   (Koppel PC Monitor reports)
#              ITSM/netmon_push.php   (Network Monitor push)
#              agent/...              (manifest + installer ng app updates)
#            Ang mga ito:
#              1. laging sa LIVE na slot (hindi tinatamaan ng drain/preview
#                 cookie, para hindi lumipat-lipat habang nagre-release)
#              2. kapag WALA pa ang file sa Live (bagong feature na nasa
#                 standby pa), sa kabilang slot ipapasa.
#            Gumagana kahit alin ang Live (1 o 2) at kahit may preview.
#            Iisa ang database ng Production 1 at 2, kaya pareho ang data.
#            Ang mga page ng users ay walang binago (login/session/Switch
#            pareho pa rin).
#
#  GAMIT   : sudo scripts/deploy/router_agent_fallback.sh          # ilagay / i-update
#            sudo scripts/deploy/router_agent_fallback.sh remove   # tanggalin
#            Bagong machine endpoint sa hinaharap: idagdag sa MACHINE sa ibaba
#            at patakbuhin ulit.
#
#  OUTPUT  : backup .htaccess.bak-<oras>; sinusubukan agad gamit ang curl at
#            ibinabalik ang backup kapag 500 ang sagot.
# ============================================================================
set -euo pipefail
R="${ITSM_ROUTER:-/var/www/html/Koppel-ITSM/.htaccess}"   # router file
S="${ITSM_SLOTS:-/var/www/koppel-itsm-slots}"              # active2 / drain / preview
TEST_URL="${ITSM_TEST_URL:-https://127.0.0.1/Koppel-ITSM}"
MACHINE='ITSM/(?:pcinv_agent|netmon_push)\.php|agent/[^/]+'
TAG='# ITSM-MACHINE'

[ -n "${ITSM_ROUTER:-}" ] || [ "$(id -u)" = 0 ] || { echo "Run with sudo."; exit 1; }
[ -f "$R" ] && grep -q 'ITSM-ROUTER' "$R" || { echo "Router not found: $R"; exit 1; }
SLOT_FS="$(cd "$(dirname "$R")" && pwd)"     # hal. /var/www/html/Koppel-ITSM  ->  ...-1 / ...-2

BAK="$R.bak-$(date +%Y%m%d-%H%M%S)"; cp -p "$R" "$BAK"
# alisin ang lumang bersyon (kasama ang unang bersyon na ITSM-AGENT-FALLBACK)
sed -i -e "/^$TAG begin/,/^$TAG end/d" -e "/^# ITSM-AGENT-FALLBACK begin/,/^# ITSM-AGENT-FALLBACK end/d" "$R"

if [ "${1:-}" != remove ]; then
    LAST='RewriteRule ^(.*)$ /Koppel-ITSM-%{ENV:ITSM_TO}/$1 [L]'
    grep -qxF "$LAST" "$R" || { cp -p "$BAK" "$R"; echo "Unexpected router layout; nothing changed."; exit 1; }
    python3 -I - "$R" "$LAST" "$TAG" "$MACHINE" "$S" "$SLOT_FS" <<'PY'
import sys
p, last, tag, mach, s, fs = sys.argv[1:7]
block = f"""{tag} begin  (scripts/deploy/router_agent_fallback.sh)
#  Machine endpoints: laging Live; kung wala pa sa Live, sa kabilang slot.
RewriteCond {s}/active2 !-f
RewriteRule ^(?:{mach})$ - [E=ITSM_TO:1,E=ITSM_ALT:2]
RewriteCond {s}/active2 -f
RewriteRule ^(?:{mach})$ - [E=ITSM_TO:2,E=ITSM_ALT:1]
RewriteCond %{{ENV:ITSM_ALT}} ^[12]$
RewriteCond {fs}-%{{ENV:ITSM_TO}}/$1 !-f
RewriteCond {fs}-%{{ENV:ITSM_ALT}}/$1 -f
RewriteRule ^({mach})$ - [E=ITSM_TO:%{{ENV:ITSM_ALT}}]
{tag} end
"""
x = open(p).read()
i = x.rindex(last)
open(p, "w").write(x[:i] + block + x[i:])
PY
fi
chmod 644 "$R"; restorecon "$R" 2>/dev/null || true

code() { curl -sk -o /dev/null -w '%{http_code}' "$@"; }
HOME_CODE=$(code "$TEST_URL/")
AGENT=$(code -X POST -H 'Content-Type: application/json' -d '{"ping":true}' "$TEST_URL/ITSM/pcinv_agent.php")
MANI=$(code "$TEST_URL/agent/manifest.json")
if [ "${HOME_CODE:0:1}" = 5 ] || [ "${AGENT:0:1}" = 5 ]; then
    cp -p "$BAK" "$R"; echo "Error ($HOME_CODE / $AGENT) - restored the backup. Nothing changed."; exit 1
fi
echo "Router updated (backup: $BAK)"
echo "  /Koppel-ITSM/                 -> $HOME_CODE  (users: same as before)"
echo "  /Koppel-ITSM/ITSM/pcinv_agent -> $AGENT  (401 = reachable, token checked; 404 = no slot has it)"
echo "  /Koppel-ITSM/agent/manifest   -> $MANI  (200 = app updates available)"
