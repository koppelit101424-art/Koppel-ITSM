#!/bin/bash
# ============================================================================
#  GITHUB SETUP - ikonekta ang Feedback (Issues) sa GitHub repository
# ============================================================================
#  ANO ITO : Ini-store ang GitHub token sa labas ng web folder, gaya ng db.php.
#            Kailangan: fine-grained token na Repository access = repo na ito LANG,
#            Permissions > Issues = Read and write (wala nang iba).
#  GAMIT   : sudo bash scripts/github_setup.sh            (tatanungin ang token; hindi ipinapakita)
#            sudo bash scripts/github_setup.sh --remove   (idiskonekta)
#  OUTPUT  : /var/www/koppel-itsm-config/<staging|production>/github.php (root:apache, 640)
# ============================================================================
set -e
[ "$(id -u)" = 0 ] || { echo "Run as root: sudo bash $0"; exit 1; }
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
case "$REPO_DIR" in *staging*) ENV_NAME=staging ;; *) ENV_NAME=production ;; esac
DIR="/var/www/koppel-itsm-config/$ENV_NAME"; F="$DIR/github.php"
[ -d "$DIR" ] || { echo "Missing $DIR"; exit 1; }
if [ "$1" = "--remove" ]; then rm -f "$F"; echo "Disconnected ($ENV_NAME)."; exit 0; fi
read -r -p "Repository [koppelit101424-art/Koppel-ITSM]: " R; R="${R:-koppelit101424-art/Koppel-ITSM}"
[[ $R =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo "Invalid repository."; exit 1; }
read -r -s -p "Token (hidden): " T; echo
[[ $T =~ ^[A-Za-z0-9_]{20,255}$ ]] || { echo "Invalid token."; exit 1; }
( umask 077; printf "<?php\nreturn ['repo' => '%s', 'token' => '%s'];\n" "$R" "$T" > "$F" )
chown root:apache "$F"; chmod 640 "$F"
command -v restorecon >/dev/null && restorecon "$F" || true
echo "Connected ($ENV_NAME). Open the admin portal > Issues and create a GitHub issue to use it."
