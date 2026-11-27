#!/bin/bash
# ============================================================================
#  REVERT - bawiin ang changes o isang commit (direkta sa main)
# ============================================================================
#  ANO ITO : Tatlong paraan ng pagbawi (lahat ay may backup / puwedeng ibalik):
#            1. Itapon ang changes na hindi pa naka-commit
#                 -> naka-save sa "git stash" (hindi talaga nabubura)
#            2. Bawiin ang huling commit
#                 -> hindi pa naka-push: babalik sa unstaged ang changes
#                 -> naka-push na: bagong "revert" commit (ligtas sa iba)
#            3. Bawiin ang isang mas lumang commit (pipiliin sa listahan)
#                 -> bagong "revert" commit sa main, tapos push
#
#  GAMIT   : Run and Debug -> "Git: 2. Revert"
#            o sa terminal: bash scripts/git/revert.sh
#
#  DATA    : git status, mga commit ng main
#  OUTPUT  : Naibalik na estado + paano ito ibabalik ulit kung nagkamali
# ============================================================================
source "$(dirname "$0")/_lib.sh"

title "Revert"
require_main
branch="$(current_branch)"
info "Branch: ${C_B}$branch${C_0}"

choose "Ano ang babawiin?" \
    "Changes na hindi pa naka-commit" \
    "Huling commit" \
    "Isang mas lumang commit (pipiliin sa listahan)"

case "$REPLY" in

# ----------------------------------------------------------------------------
#  1. Hindi pa naka-commit -> stash (may backup)
# ----------------------------------------------------------------------------
"Changes na hindi pa naka-commit"*)
    is_dirty || { ok "Walang changes na babawiin."; exit 0; }
    mapfile -t files < <(git status --porcelain=v1 --untracked-files=all | cut -c4- | sed -E 's/^.* -> //; s/^"(.*)"$/\1/')
    i=1
    while IFS= read -r line; do printf "  %3d) %s\n" "$i" "$line"; i=$((i + 1)); done \
        < <(git status --porcelain=v1 --untracked-files=all)
    ask "Bawiin: 'all' o mga numero (hal. 2 4 7-9)" all
    paths=()
    if [ "$REPLY" != "all" ]; then
        for tok in $REPLY; do
            if [[ "$tok" =~ ^([0-9]+)-([0-9]+)$ ]]; then nums=$(seq "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}")
            elif [[ "$tok" =~ ^[0-9]+$ ]]; then nums="$tok"; else die "Hindi maintindihan: '$tok'"; fi
            for n in $nums; do
                [ "$n" -ge 1 ] && [ "$n" -le "${#files[@]}" ] || die "Walang file na #$n"
                paths+=("${files[$((n - 1))]}")
            done
        done
    fi
    label="revert-backup $branch $(date '+%Y-%m-%d %H:%M')"
    if [ ${#paths[@]} -eq 0 ]; then what="LAHAT ng changes"; else what="${#paths[@]} file"; fi
    warn "Mawawala sa working folder ang $what (naka-backup sa stash)."
    confirm "Ituloy?" N || die "Itinigil. Walang binago."
    if [ ${#paths[@]} -eq 0 ]; then git stash push --include-untracked -m "$label" >/dev/null
    else git stash push --include-untracked -m "$label" -- "${paths[@]}" >/dev/null; fi
    ok "Naibalik sa huling commit. Backup: $(git stash list -1 --format='%gd  %gs')"
    info "Para ibalik ulit: git stash pop"
    ;;

# ----------------------------------------------------------------------------
#  2. Huling commit
# ----------------------------------------------------------------------------
"Huling commit"*)
    git fetch "$REMOTE" --quiet
    info "Huling commit: ${C_B}$(git log -1 --format='%h %s')${C_0}"
    git show --stat --format='' HEAD | tail -10 || true
    if is_pushed HEAD; then
        warn "Naka-push na ito, kaya gagawa ng bagong 'revert' commit (hindi binubura ang history)."
        is_dirty && die "May changes pa na hindi naka-commit. I-commit o i-stash muna (opsyon 1)."
        confirm "Ituloy?" N || die "Itinigil."
        git revert --no-edit HEAD
        ok "Na-revert: $(git log -1 --format='%h %s')"
        if confirm "I-push na sa $REMOTE/$BASE_BRANCH?" Y; then sync_main; git push "$REMOTE" "$BASE_BRANCH"; ok "Naka-push na."; fi
    else
        confirm "Bawiin ang commit? (babalik ang changes bilang unstaged, walang mawawala)" N || die "Itinigil."
        git reset --soft HEAD~1
        git reset --quiet
        ok "Nabawi ang commit. Nasa working folder pa rin ang changes."
        info "Para ibalik ulit ang commit: git reset --soft ORIG_HEAD"
    fi
    ;;

# ----------------------------------------------------------------------------
#  3. Mas lumang commit -> revert commit sa main + push
# ----------------------------------------------------------------------------
"Isang mas lumang commit"*)
    is_dirty && die "May changes pa na hindi naka-commit. I-commit o i-stash muna (opsyon 1)."
    info "Mga huling commit sa $BASE_BRANCH:"
    git log --format='  %h  %ad  %s' --date=short -20 | cat
    ask "Commit na babawiin (hal. ad7f614)"
    sha="$REPLY"
    git cat-file -e "$sha^{commit}" 2>/dev/null || die "Walang commit na '$sha'."
    git merge-base --is-ancestor "$sha" HEAD || die "Wala sa $BASE_BRANCH ang commit na '$sha'."
    warn "Babawiin ang: $(git log -1 --format='%h %s' "$sha")"
    confirm "Ituloy?" N || die "Itinigil."
    parents=$(git rev-list --parents -n1 "$sha" | wc -w)
    if [ "$parents" -gt 2 ]; then rev=(git revert --no-edit -m 1 "$sha"); else rev=(git revert --no-edit "$sha"); fi
    if ! "${rev[@]}"; then
        git revert --abort || true
        die "May conflict sa pagbawi (may mas bagong changes na umaasa rito). Ayusin nang mano-mano."
    fi
    ok "Na-revert: $(git log -1 --format='%h %s')"
    if confirm "I-push na sa $REMOTE/$BASE_BRANCH?" Y; then sync_main; git push "$REMOTE" "$BASE_BRANCH"; ok "Naka-push na."; fi
    ;;
esac
