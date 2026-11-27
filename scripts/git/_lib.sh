#!/bin/bash
# ============================================================================
#  GIT TOOLS - mga tulong na ginagamit ng lahat ng script sa scripts/git/
# ============================================================================
#  ANO ITO : Kulay, tanong (oo/hindi, pagpipilian), at mga check.
#            Walang branches ang project: lahat ay direkta sa main
#            (commit sa main, push sa origin/main).
#
#  GAMIT   : source "$(dirname "$0")/_lib.sh"   (hindi pinapatakbo mag-isa)
#
#  DATA    : BASE_BRANCH (default: main), REMOTE (default: origin)
#  OUTPUT  : Mga function: info, ok, warn, die, ask, confirm, choose,
#            current_branch, require_main, is_dirty, is_pushed, sync_main
# ============================================================================
set -euo pipefail

BASE_BRANCH="${BASE_BRANCH:-main}"
REMOTE="${REMOTE:-origin}"

# Laging sa ugat ng repo tumakbo
cd "$(git rev-parse --show-toplevel)"

# ---------- Kulay at mensahe ----------
if [ -t 1 ]; then
    C_RED=$'\e[31m'; C_GRN=$'\e[32m'; C_YLW=$'\e[33m'; C_BLU=$'\e[36m'; C_DIM=$'\e[2m'; C_B=$'\e[1m'; C_0=$'\e[0m'
else
    C_RED=; C_GRN=; C_YLW=; C_BLU=; C_DIM=; C_B=; C_0=
fi
info()  { echo "${C_BLU}›${C_0} $*"; }
ok()    { echo "${C_GRN}✔${C_0} $*"; }
warn()  { echo "${C_YLW}!${C_0} $*"; }
die()   { printf '%s✖ %b%s\n' "$C_RED" "$*" "$C_0" >&2; exit 1; }
title() { echo; echo "${C_B}== $* ==${C_0}"; }

# ---------- Mga tanong ----------
# ask "Tanong" [default]  -> sagot sa $REPLY
ask() {
    local q="$1" def="${2:-}"
    if [ -n "$def" ]; then read -r -p "$q ${C_DIM}[$def]${C_0}: " REPLY; REPLY="${REPLY:-$def}"
    else read -r -p "$q: " REPLY; fi
}
# confirm "Tanong" [Y|N]  -> 0 kapag oo
confirm() {
    local q="$1" def="${2:-N}" hint="y/N"
    [ "$def" = "Y" ] && hint="Y/n"
    read -r -p "$q ${C_DIM}[$hint]${C_0}: " REPLY
    REPLY="${REPLY:-$def}"
    [[ "$REPLY" =~ ^[Yy] ]]
}
# choose "Tanong" opsyon1 opsyon2 ...  -> napili sa $REPLY
choose() {
    local q="$1"; shift
    echo "$q"
    local i=1
    for o in "$@"; do echo "  ${C_B}$i${C_0}) $o"; i=$((i + 1)); done
    while true; do
        read -r -p "Piliin (1-$#): " REPLY
        if [[ "$REPLY" =~ ^[0-9]+$ ]] && [ "$REPLY" -ge 1 ] && [ "$REPLY" -le $# ]; then
            REPLY="${!REPLY}"; return 0
        fi
        warn "Numero lang mula 1 hanggang $#."
    done
}

# ---------- Mga check ----------
current_branch() { git symbolic-ref --quiet --short HEAD || die "Walang branch (detached HEAD). Mag-checkout muna ng branch."; }

is_dirty() { [ -n "$(git status --porcelain)" ]; }

# Dapat nasa main (walang branches ang project)
require_main() {
    local b; b="$(current_branch)"
    [ "$b" = "$BASE_BRANCH" ] || die "Nasa '$b' ka. Walang branches ang project: lumipat muna sa $BASE_BRANCH (git switch $BASE_BRANCH)."
}

need_gh() {
    command -v gh >/dev/null || die "Walang GitHub CLI (gh). I-install muna: https://cli.github.com"
    gh auth status >/dev/null 2>&1 || die "Hindi naka-login ang gh. Patakbuhin: gh auth login"
}

# Naka-push na ba ang commit na ito? (nasa remote branch na)
is_pushed() {
    local up; up="$(git rev-parse --abbrev-ref --symbolic-full-name '@{u}' 2>/dev/null)" || return 1
    git merge-base --is-ancestor "$1" "$up"
}

# Kunin ang bago mula sa GitHub bago mag-push (rebase; dala ang hindi pa
# naka-commit sa pamamagitan ng autostash). Kapag may conflict: ibinabalik.
sync_main() {
    git fetch "$REMOTE" --quiet
    local behind; behind=$(git rev-list --count "HEAD..$REMOTE/$BASE_BRANCH")
    [ "$behind" -eq 0 ] && return 0
    info "May $behind bagong commit sa GitHub; kinukuha muna (rebase)…"
    if ! git pull --rebase --autostash --quiet "$REMOTE" "$BASE_BRANCH"; then
        git rebase --abort >/dev/null 2>&1 || true
        die "May conflict sa bagong commit sa GitHub. Naibalik sa dati. Ayusin nang mano-mano: git pull --rebase $REMOTE $BASE_BRANCH"
    fi
    ok "Updated na mula sa GitHub."
}
