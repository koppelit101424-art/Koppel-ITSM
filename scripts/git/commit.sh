#!/bin/bash
# ============================================================================
#  COMMIT - i-commit at i-push sa main (walang branches)
# ============================================================================
#  ANO ITO : 1. Sa main lang (walang branches ang project).
#            2. Pipiliin kung lahat o ilang file lang ang isasama.
#            3. Check bago mag-commit: PHP syntax (php -l) at mga file na
#               hindi dapat ma-commit (password, .env, config.local.php).
#            4. Commit message na Conventional Commits:
#                 <uri>(<saklaw>): <maikling paliwanag>
#                 hal. feat(assets): Issue To ay text input na may suggestion
#            5. Opsyonal: i-push sa GitHub (origin/main). Kinukuha muna
#               ang bagong commit ng iba (rebase) para walang tanggihan.
#
#  GAMIT   : Run and Debug -> "Git: 1. Commit & Push"
#            o sa terminal: bash scripts/git/commit.sh
#
#  DATA    : git status ng working tree
#  OUTPUT  : Bagong commit sa main (at naka-push kung pinili)
# ============================================================================
source "$(dirname "$0")/_lib.sh"

title "Commit"
require_main
branch="$(current_branch)"
info "Branch: ${C_B}$branch${C_0}"

is_dirty || { ok "Walang changes na ico-commit."; exit 0; }

# ---------- 1. Aling files ----------
mapfile -t files < <(git status --porcelain=v1 --untracked-files=all | cut -c4- | sed -E 's/^.* -> //; s/^"(.*)"$/\1/')
echo "Mga changes (${#files[@]}):"
i=1
while IFS= read -r line; do
    printf "  %3d) %s\n" "$i" "$line"; i=$((i + 1))
done < <(git status --porcelain=v1 --untracked-files=all)

ask "Isama: 'all' o mga numero (hal. 1 3 5-8)" all
if [ "$REPLY" = "all" ]; then
    git add -A
else
    git reset --quiet                                  # simula sa walang naka-stage
    for tok in $REPLY; do
        if [[ "$tok" =~ ^([0-9]+)-([0-9]+)$ ]]; then seq_list=$(seq "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}")
        elif [[ "$tok" =~ ^[0-9]+$ ]]; then seq_list="$tok"
        else die "Hindi maintindihan: '$tok'"; fi
        for n in $seq_list; do
            [ "$n" -ge 1 ] && [ "$n" -le "${#files[@]}" ] || die "Walang file na #$n"
            git add -A -- "${files[$((n - 1))]}"
        done
    done
fi
git diff --cached --quiet && die "Walang naka-stage na file."

# ---------- 2. Mga check ----------
title "Check bago mag-commit"
blocked=$(git diff --cached --name-only | grep -E '(^|/)(\.env(\..*)?|config\.local\.php|.*\.(pem|key|p12)|id_rsa.*)$' || true)
if [ -n "$blocked" ]; then
    git reset --quiet -- $blocked
    die "Hindi puwedeng i-commit (may sikreto):\n$blocked\nInalis na ito sa stage. Ilagay sa .gitignore."
fi

# (nasa variable muna; kapag pipe + grep -q, pumapalya dahil sa pipefail)
secret_re="(password|passwd|app_?pass|secret|api_?key)['\"]?[[:space:]]*(=>|=|:)[[:space:]]*['\"][^'\"\$]{4,}['\"]"
secrets=$(git diff --cached -U0 | grep -E '^\+' | grep -iE "$secret_re" || true)
if [ -n "$secrets" ]; then
    warn "Mukhang may password / secret na naka-type sa code:"
    echo "$secrets" | head -5 | sed 's/^/    /' || true
    confirm "Sigurado ka bang isasama ito? (public ang repo)" N || { git reset --quiet; die "Itinigil. Alisin ang password at gamitin ang config file."; }
fi

lint_fail=0
if command -v php >/dev/null; then
    while IFS= read -r f; do
        [ -f "$f" ] || continue
        out=$(php -l "$f" 2>&1) || { echo "$out"; lint_fail=1; }
    done < <(git diff --cached --name-only --diff-filter=ACMR -- '*.php')
fi
[ "$lint_fail" = 0 ] || { git reset --quiet; die "May PHP syntax error. Ayusin muna bago mag-commit."; }
ok "PHP syntax OK, walang naka-block na file."
git diff --cached --stat | tail -15 || true

# ---------- 3. Commit message ----------
title "Commit message"
choose "Uri ng change:" \
    "feat     - bagong feature" \
    "fix      - ayos ng bug" \
    "chore    - maintenance / config / library" \
    "refactor - ayos ng code, parehong behavior" \
    "style    - itsura / format lang" \
    "perf     - mas mabilis" \
    "docs     - dokumentasyon" \
    "revert   - pagbawi ng naunang change"
ctype="${REPLY%% *}"

ask "Saklaw / module (hal. assets, lmr, ticket; '-' kung wala)" "-"
scope="$REPLY"; [ "$scope" = "-" ] && scope=""

ask "Maikling paliwanag (hal. Issue To ay text input na may suggestion)"
[ -n "$REPLY" ] || die "Kailangan ng paliwanag."
subject="$REPLY"
ask "Mas mahabang detalye (opsyonal, Enter kung wala)" ""
body="$REPLY"

msg="$ctype${scope:+($scope)}: $subject"
echo; info "Commit: ${C_B}$msg${C_0}"
confirm "I-commit na?" Y || { git reset --quiet; die "Itinigil. Walang na-commit (naibalik sa unstaged)."; }

if [ -n "$body" ]; then git commit -q -m "$msg" -m "$body"; else git commit -q -m "$msg"; fi
ok "Na-commit: $(git log -1 --format='%h %s')"

# ---------- 4. Push ----------
if confirm "I-push sa GitHub ($REMOTE/$BASE_BRANCH)?" Y; then
    sync_main
    git push "$REMOTE" "$BASE_BRANCH"
    ok "Naka-push na sa $REMOTE/$BASE_BRANCH."
else
    info "Hindi pa naka-push. Patakbuhin ulit ang \"Git: 1. Commit & Push\" o: git push $REMOTE $BASE_BRANCH"
fi
