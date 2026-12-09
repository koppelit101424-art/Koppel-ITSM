<?php
/*
 * ============================================================================
 *  DEPLOY - GIT AT PULL REQUEST
 * ============================================================================
 *  ANO ITO : Commit sa local main (hindi lumilipat ng branch ang working folder),
 *            push sa SARILING branch ng PR sa GitHub, tapos gawa / update ng PR.
 *            Walang force push, walang kusang pag-resolve ng conflict.
 *  GAMIT   : job_commit(), job_push(), job_pr_edit(), job_merge(), job_sync(), git_status()
 *  DATA    : working tree ng staging ; GitHub account ng gumagawa (github_jobs.php)
 *  OUTPUT  : Nagta-throw ng DeployFail kapag hindi puwede.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const GIT_TYPES = ['feat', 'fix', 'chore', 'refactor', 'style', 'perf', 'docs', 'revert'];

function git_ref(): string { return dp_conf('remote') . '/' . dp_conf('base'); }
function git_status(bool $fetch): array
{
    $o = ['branch' => trim(dp_git(['rev-parse', '--abbrev-ref', 'HEAD'])), 'head' => trim(dp_git(['rev-parse', 'HEAD'])), 'head_subject' => trim(dp_git(['log', '-1', '--format=%s'])),
          'files' => [], 'ahead' => [], 'behind' => [], 'conflicts' => [], 'error' => '', 'busy' => ''];
    foreach (['MERGE_HEAD' => 'merge', 'CHERRY_PICK_HEAD' => 'cherry-pick', 'REVERT_HEAD' => 'revert', 'rebase-merge' => 'rebase', 'rebase-apply' => 'rebase'] as $f => $l) if (file_exists(dp_root() . '/.git/' . $f)) $o['busy'] = $l;
    if ($fetch) { try { dp_git(['fetch', '--quiet', '--prune', dp_conf('remote')], ['timeout' => 45]); } catch (Throwable $e) { $o['error'] = 'GitHub could not be reached. Showing the last known state.'; } }
    $num = [];
    foreach (explode("\0", dp_git(['diff', '--numstat', '--no-renames', '-z', 'HEAD'])) as $l) if (preg_match('/^(\d+|-)\t(\d+|-)\t(.+)$/s', $l, $m)) $num[$m[3]] = [$m[1], $m[2]];
    foreach (explode("\0", dp_git(['status', '--porcelain=v1', '-z', '--no-renames', '--untracked-files=all'])) as $l) {
        if (strlen($l) < 4) continue;
        $st = substr($l, 0, 2); $p = substr($l, 3);
        $k = $st === '??' ? 'added' : (strpos($st, 'D') !== false ? 'deleted' : (strpos($st, 'A') !== false ? 'added' : (strpos($st, 'U') !== false ? 'conflict' : 'modified')));
        $a = $num[$p] ?? null;
        if (!$a && $k === 'added') { $f = dp_root() . '/' . $p; $a = [is_file($f) && filesize($f) < 2000000 ? (string) count(file($f)) : '-', '0']; }
        $o['files'][] = ['p' => $p, 's' => $k, 'a' => $a[0] ?? '0', 'd' => $a[1] ?? '0'];
    }
    $ref = git_ref();
    $has = dp_run(['git', 'rev-parse', '--verify', '--quiet', $ref], ['ok' => [0, 1]])[2] === 0;
    if ($has) {
        $o['base'] = ['sha' => trim(dp_git(['rev-parse', $ref])), 'subject' => trim(dp_git(['log', '-1', '--format=%s', $ref])), 'at' => (int) trim(dp_git(['log', '-1', '--format=%ct', $ref]))];
        foreach (['ahead' => "$ref..HEAD", 'behind' => "HEAD..$ref"] as $k => $r)
            foreach (array_filter(explode("\n", dp_git(['log', '--no-merges', '--format=%h%x09%an%x09%ct%x09%s', '-50', $r]))) as $l) { [$h, $n, $t, $s] = explode("\t", $l, 4); $o[$k][] = ['sha' => $h, 'who' => $n, 'at' => (int) $t, 'subject' => $s]; }
        if ($o['behind']) {
            [$out, , $code] = dp_run(['git', '-c', 'core.quotepath=off', 'merge-tree', '--write-tree', '--name-only', '--no-messages', 'HEAD', $ref], ['ok' => [0, 1]]);
            if ($code === 1) $o['conflicts'] = array_values(array_unique(array_slice(array_filter(explode("\n", $out)), 1)));
        }
    }
    return $o;
}
/* PR na bukas mula sa panel (isa lang): head na nagsisimula sa pr/, sa repo mismo (hindi fork) */
function git_pr(): ?array
{
    if (DeployAuth::$token === '') return null;
    foreach (ga_repo('GET', '/pulls?state=open&per_page=50&base=' . rawurlencode(dp_conf('base'))) as $p) {
        if (!preg_match('~^pr/[a-z0-9._-]+$~', (string) ($p['head']['ref'] ?? '')) || strcasecmp((string) ($p['head']['repo']['full_name'] ?? ''), dp_conf('github')) !== 0) continue;
        $d = ga_repo('GET', '/pulls/' . (int) $p['number']);                                    // may "mergeable"
        return ['number' => (int) $d['number'], 'title' => (string) $d['title'], 'body' => (string) ($d['body'] ?? ''), 'url' => (string) $d['html_url'], 'headRefName' => $d['head']['ref'], 'headRefOid' => $d['head']['sha'],
                'mergeable' => $d['mergeable'] === true ? (in_array($d['mergeable_state'] ?? '', ['blocked', 'draft'], true) ? 'BLOCKED' : 'MERGEABLE') : ($d['mergeable'] === false ? 'CONFLICTING' : 'UNKNOWN'), 'isDraft' => !empty($d['draft'])];
    }
    return null;
}
function git_need_ready(): void
{
    if (trim(dp_git(['rev-parse', '--abbrev-ref', 'HEAD'])) !== dp_conf('base')) throw new DeployFail('The staging folder is not on ' . dp_conf('base') . '. Switch back first.');
    $s = git_status(false);
    if ($s['busy'] !== '') throw new DeployFail("A {$s['busy']} is not finished in the staging folder. Finish or cancel it first.");
}
/* Mga text na mukhang sikreto (public ang repo) */
function git_secret_lines(string $diff): array
{
    $bad = [];
    foreach (explode("\n", $diff) as $l) {
        if ($l === '' || $l[0] !== '+' || strncmp($l, '+++', 3) === 0) continue;
        // Hindi secret ang value na file path (hal. 'netmon_secret' => 'netmon/netmon_api.php')
        // o ang salita mismo ('password'); lahat ng iba pa ay hinaharang pa rin.
        $vals = preg_match_all('~(password|passwd|app_?pass|secret|api_?key|token)[\'"]?\s*(=>|=|:)\s*[\'"]([^\'"$<\s]{8,})[\'"]~i', $l, $mm) ? $mm[3] : [];
        $vals = array_filter($vals, static fn($v) => !preg_match('~[/\\\\]|\.php$|^(password|passwd|secret|token|api_?key)$~i', $v));
        // publicKeyToken="16 hex" = pampublikong ID ng .NET/Windows assembly (hal. Common-Controls), hindi sikreto
        if ($vals && preg_match('~\bpublicKeyToken=\x22[0-9a-f]{16}\x22~i', $l)) $vals = [];
        if ($vals && !preg_match('~CHANGE_ME|\*\*\*|example|type=|placeholder~i', $l)
            || preg_match('~gh[opsu]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}|-----BEGIN [A-Z ]*PRIVATE KEY|AKIA[0-9A-Z]{16}~', $l)) $bad[] = mb_substr(trim($l, "+ \t"), 0, 100);
    }
    return $bad;
}
function git_text(array $p, string $k, int $max, bool $req = false): string
{
    $v = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], (string) ($p[$k] ?? '')));
    if ($req && $v === '') throw new DeployFail("Missing: $k.");
    return mb_substr($v, 0, $max);
}
function git_pr_body(array $p): string
{
    $sec = static fn(string $h, string $t) => $t !== '' ? "## $h\n$t\n\n" : '';
    $chk = static fn(string $k, string $l) => '- [' . (!empty($p[$k]) ? 'x' : ' ') . "] $l\n";
    $b = $sec('Summary', git_text($p, 'pr_summary', 4000, true)) . $sec('How to test', git_text($p, 'pr_test', 3000)) . $sec('Database changes', git_text($p, 'pr_db', 2000) ?: 'None')
       . $sec('Risk and rollback', git_text($p, 'pr_risk', 2000))
       . "## Checklist\n" . $chk('ck_tested', 'Tested on staging') . $chk('ck_additive', 'Database changes only add (no drop, no rename)') . $chk('ck_changelog', 'Change log updated');
    if (git_secret_lines('+' . str_replace("\n", "\n+", $b))) throw new DeployFail('The pull request text looks like it contains a password or token. Remove it (the repository is public).');
    if (preg_match('~[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|\b(?:\d{1,3}\.){3}\d{1,3}\b~', $b)) throw new DeployFail('The pull request text contains an email or IP address. Remove it (the repository is public).');
    return preg_replace('/@(?=[A-Za-z0-9_-])/', "@\u{200B}", $b);
}

function job_diff(array $p): array
{
    $f = (string) ($p['file'] ?? '');
    $st = array_column(git_status(false)['files'], null, 'p');
    if (!isset($st[$f])) throw new DeployFail('This file has no changes.');
    if ($st[$f]['s'] === 'added' && dp_run(['git', 'ls-files', '--error-unmatch', '--', $f], ['ok' => [0, 1, 128]])[2] !== 0) $t = dp_run(['git', 'diff', '--no-index', '--no-color', '--', '/dev/null', $f], ['ok' => [0, 1]])[0];
    else $t = dp_git(['diff', '--no-color', 'HEAD', '--', $f]);
    return ['diff' => mb_substr($t, 0, 200000), 'cut' => mb_strlen($t) > 200000];
}

/* COMMIT -> PUSH SA BRANCH NG PR -> GAWA / UPDATE NG PR */
function job_commit(array $p): array
{
    $type = (string) ($p['type'] ?? ''); $scope = (string) ($p['scope'] ?? '');
    if (!in_array($type, GIT_TYPES, true)) throw new DeployFail('Choose the type of change.');
    if ($scope !== '' && !preg_match('/^[a-z0-9][a-z0-9 ,_-]{0,30}$/i', $scope)) throw new DeployFail('The module can only use letters, numbers, spaces and dashes.');
    $subject = preg_replace('/\s+/', ' ', git_text($p, 'subject', 100, true));
    $body    = git_text($p, 'body', 3000);
    $title   = preg_replace('/\s+/', ' ', git_text($p, 'pr_title', 120, true));
    $prBody  = git_pr_body($p);
    $files   = array_values(array_unique(array_filter((array) ($p['files'] ?? []), 'is_string')));
    if (!$files) throw new DeployFail('Select at least one file.');

    $pr = DeployJob::step('Check the repository', static function () use ($files) {
        git_need_ready();
        $st = array_column(git_status(true)['files'], 's', 'p');
        foreach ($files as $f) {
            if (!isset($st[$f])) throw new DeployFail("No longer changed: $f. Refresh and try again.");
            if (basename($f) === 'github.php' && $f !== 'ITSM/shared/feedback/github.php') throw new DeployFail("$f cannot be committed because it can contain secrets.");
            if ($st[$f] === 'conflict') throw new DeployFail("$f still has a conflict.");
            if (preg_match('~(^|/)(\.env(\..*)?|config\.local\.php|db\.php|mail\.php|.*\.(pem|key|p12|pfx|sql|gz|zip)|id_rsa.*)$~i', $f)) throw new DeployFail("$f cannot be committed because it can contain secrets or data.");
        }
        try { return ['pr' => git_pr()]; } catch (Throwable $e) { throw new DeployFail($e->getMessage() . ' Nothing was committed.'); }
    })['pr'];
    DeployJob::step('Check PHP syntax and secrets', static function () use ($files) {
        foreach ($files as $f) {
            $full = dp_root() . '/' . $f;
            if (!is_file($full)) continue;
            $txt = (string) file_get_contents($full);
            if (preg_match('/^(<{7} |>{7} )/m', $txt)) throw new DeployFail("$f still has conflict markers.");
            if (substr($f, -4) === '.php') dp_run(['php', '-l', $full], ['fail' => "PHP syntax error in $f."]);
        }
        $idx = tempnam(sys_get_temp_dir(), 'dpi'); unlink($idx);
        $env = ['env' => ['GIT_INDEX_FILE' => $idx]];
        try {
            dp_git(['read-tree', 'HEAD'], $env);
            dp_git(array_merge(['add', '-A', '--'], $files), $env);
            $bad = git_secret_lines(dp_git(['diff', '--cached', '-U0', '--no-color'], $env));
        } finally { @unlink($idx); }
        if ($bad) throw new DeployFail('Looks like a password or token in the code (the repository is public): ' . implode(' | ', array_slice($bad, 0, 3)));
        return count($files) . ' files checked';
    });
    $sha = DeployJob::step('Commit', static function () use ($type, $scope, $subject, $body, $files) {
        dp_git(['reset', '--quiet']);
        dp_git(array_merge(['add', '-A', '--'], $files));
        $m = tempnam(sys_get_temp_dir(), 'dpm');
        file_put_contents($m, $type . ($scope !== '' ? "($scope)" : '') . ": $subject" . ($body !== '' ? "\n\n$body" : '') . "\n");
        try { dp_git(['commit', '--quiet', '-F', $m]); } finally { @unlink($m); }
        return trim(dp_git(['rev-parse', '--short', 'HEAD']));
    });
    return ['commit' => $sha] + git_publish($pr, $title, $prBody);
}
function git_publish(?array $pr, string $title, string $body): array
{
    $branch = $pr['headRefName'] ?? 'pr/' . date('Ymd-Hi') . '-' . (trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(mb_substr($title, 0, 40))), '-') ?: 'update');
    DeployJob::step('Push to GitHub', static function () use ($branch) {
        dp_git(['push', '--quiet', dp_conf('remote'), 'HEAD:refs/heads/' . $branch], ['timeout' => 180, 'fail' => 'The commit is saved, but GitHub did not accept the push. Use "Push again" after fixing it.']);
        return $branch;
    });
    return DeployJob::step($pr ? 'Update the pull request' : 'Create the pull request', static function () use ($pr, $branch, $title, $body) {
        if ($pr) { ga_repo('PATCH', '/pulls/' . (int) $pr['number'], ['title' => $title, 'body' => $body]); $url = $pr['url']; }
        else $url = (string) ga_repo('POST', '/pulls', ['title' => $title, 'body' => $body, 'head' => $branch, 'base' => dp_conf('base')])['html_url'];
        return ['url' => $url, 'branch' => $branch, 'message' => $pr ? "Pushed to pull request #{$pr['number']}." : 'Pushed. The pull request was created.'];
    });
}
function job_push(array $p): array
{
    git_need_ready();
    $s = git_status(true);
    if (!$s['ahead']) throw new DeployFail('There is nothing to push.');
    return git_publish(git_pr(), preg_replace('/\s+/', ' ', git_text($p, 'pr_title', 120, true)), git_pr_body($p));
}
/* Kunin ang bago sa GitHub (kung walang conflict lang) */
function job_sync(array $p): array
{
    git_need_ready();
    $s = DeployJob::step('Check GitHub', static fn() => git_status(true));
    if ($s['error'] !== '') throw new DeployFail($s['error']);
    if (!$s['behind']) return ['message' => 'Already up to date.'];
    if ($s['conflicts']) throw new DeployFail(count($s['conflicts']) . ' files have conflicts. They must be fixed by hand in the editor: ' . implode(', ', array_slice($s['conflicts'], 0, 8)));
    DeployJob::step('Get the new commits', static function () {
        try { dp_git(['merge', '--no-edit', '--quiet', git_ref()]); }
        catch (Throwable $e) { dp_run(['git', 'merge', '--abort'], ['ok' => [0, 1, 128]]); throw new DeployFail('Some of these files also have uncommitted changes on staging. Commit them first. Nothing was changed.'); }
    });
    return ['message' => count($s['behind']) . ' commits added to staging.'];
}
function job_merge(array $p): array
{
    $ver = trim((string) ($p['version'] ?? ''));
    $notes = tag_notes($p);
    $pr = DeployJob::step('Check the pull request', static function () use ($p, $ver) {
        release_check_version($ver, '', tags_remote());                          // bago mag-merge: dapat bago ang version
        $pr = git_pr();
        if (!$pr || (int) $pr['number'] !== (int) ($p['number'] ?? 0)) throw new DeployFail('This pull request is no longer open.');
        if ($pr['headRefOid'] !== ($p['sha'] ?? '')) throw new DeployFail('The pull request changed after you opened it. Review it again.');
        if ($pr['mergeable'] === 'CONFLICTING') throw new DeployFail('GitHub reports conflicts. Fix them on staging, then commit again.');
        if ($pr['mergeable'] === 'BLOCKED') throw new DeployFail('GitHub requires a review or check before this can be merged.');
        if ($pr['mergeable'] !== 'MERGEABLE') throw new DeployFail('GitHub is still checking the pull request. Try again in a minute.');
        return $pr;
    });
    $sha = '';
    DeployJob::step('Merge on GitHub', static function () use ($pr, &$sha) {
        // Merge commit (hindi squash) para tugma pa rin ang main ng staging
        $sha = (string) (ga_repo('PUT', '/pulls/' . (int) $pr['number'] . '/merge', ['merge_method' => 'merge', 'sha' => $pr['headRefOid']])['sha'] ?? '');
        try { ga_repo('DELETE', '/git/refs/heads/' . implode('/', array_map('rawurlencode', explode('/', $pr['headRefName'])))); } catch (Throwable $e) { return 'Merged. The branch could not be deleted.'; }
    });
    $note = " Version tag: $ver.";
    try {
        DeployJob::step("Create the tag $ver", static function () use ($ver, $sha, $notes) {
            if (!preg_match('/^[0-9a-f]{40}$/', $sha)) throw new DeployFail('GitHub did not return the merge commit.');
            return tag_create($ver, $sha, $notes, tags_remote());
        });
    } catch (Throwable $e) { $note = ' The tag was not created (' . $e->getMessage() . '). Use Add version tag.'; }
    DeployJob::step('Update staging', static function () {
        dp_git(['fetch', '--quiet', '--prune', dp_conf('remote')], ['timeout' => 60]);
        try { dp_git(['merge', '--ff-only', '--quiet', git_ref()]); } catch (Throwable $e) { return 'Merged on GitHub. Staging has newer local work, so it was left as it is.'; }
        return 'Staging is up to date';
    });
    return ['message' => 'Pull request #' . $pr['number'] . ' merged. It is ready to release.' . $note];
}
