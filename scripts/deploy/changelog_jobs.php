<?php
/*
 * ============================================================================
 *  DEPLOY - CHANGE LOG
 * ============================================================================
 *  ANO ITO : Isinusulat / binubura ang changelog-vX.XX.txt mula sa form (Change
 *            Logs > New version / Edit). Hindi nag-co-commit.
 *  GAMIT   : job_changelog_save(), job_changelog_delete()
 *  DATA    : params ng form (sinusuri ulit dito) ; ITSM/shared/changelogs/
 *  OUTPUT  : Nagta-throw ng DeployFail kapag hindi puwede.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* Path ng file; $base = md5 noong binuksan ang form (para hindi mapatungan ang gawa ng iba) */
function changelog_path(string $v, string $base): string
{
    if (!preg_match('/^v\d{1,3}\.\d{2}$/D', $v)) throw new DeployFail('Use a version like v2.01.');
    $dir = dp_root() . '/ITSM/shared/changelogs';
    $f = "$dir/changelog-$v.txt";
    if (is_link($dir) || is_link($f) || !is_dir($dir)) throw new DeployFail('The change logs folder is not valid.');
    clearstatcache();
    if ($base === '' && is_file($f)) throw new DeployFail("$v already exists. Use Edit to change it.");
    if ($base !== '' && (!is_file($f) || md5_file($f) !== $base)) throw new DeployFail("$v was changed by someone else. Close the form and open it again.");
    return $f;
}
function job_changelog_save(array $p): array
{
    return DeployJob::step('Save the change log', static function () use ($p) {
        require_once dirname(__DIR__, 2) . '/ITSM/shared/helpers/changelog.php';
        [$e, $err] = changelog_input($p);
        if ($err) throw new DeployFail(reset($err));
        $new = !empty($p['is_new']);
        if (!$new && ($p['base'] ?? '') === '') throw new DeployFail('Invalid request.');
        $f = changelog_path($e['version'], $new ? '' : (string) $p['base']);
        $text = changelog_file_text($e);
        $tmp = "$f.tmp" . getmypid();
        if (file_put_contents($tmp, $text) !== strlen($text)) { @unlink($tmp); throw new DeployFail('The file could not be written.'); }
        chmod($tmp, 0644);                                       // mababasa ng apache
        if (!rename($tmp, $f)) { @unlink($tmp); throw new DeployFail('The file could not be written.'); }
        return ['message' => "{$e['version']} was saved. Commit it in the Control Panel."];
    });
}
function job_changelog_delete(array $p): array
{
    return DeployJob::step('Delete the change log', static function () use ($p) {
        $v = (string) ($p['version'] ?? ''); $base = (string) ($p['base'] ?? '');
        if ($base === '') throw new DeployFail('Invalid request.');
        $f = changelog_path($v, $base);
        // ls-tree, hindi cat-file: kapag pumalya ang git, titigil (hindi "wala pa")
        if (trim(dp_git(['ls-tree', '--name-only', 'HEAD', '--', "ITSM/shared/changelogs/changelog-$v.txt"])) !== '') throw new DeployFail("$v is already committed, so it cannot be deleted here.");
        if (!unlink($f)) throw new DeployFail('The file could not be deleted.');
        return ['message' => "$v was deleted."];
    });
}
