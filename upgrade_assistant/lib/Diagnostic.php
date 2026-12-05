<?php
/**
 * Upgrade Assistant for Zen Cart
 *
 * @requires    PHP 8.3+
 * @author      Marcopolo
 * @copyright   2026
 * @license     GNU General Public License (GPL) - https://www.zen-cart.com/license/2_0.txt
 * @version     1.0.0
 * @updated     12-05-2026
 * @github      https://github.com/CcMarc/UpgradeAssistant
 */
declare(strict_types=1);

namespace UpgradeAssistant;

if (!defined('UA_RUN')) {
    http_response_code(404);
    exit;
}

/**
 * A one-page summary a store owner can share to help improve the tool. It holds counts, file types and the
 * shape of file names (letters and digits masked), never names, paths, addresses, logins or values.
 */
final class Diagnostic
{
    private const TOP = 12;

    public static function build(Job $job, bool $packaging = false): string
    {
        $d = $job->data;
        if ($packaging) {
            $d['steps']['package'] = ['status' => 'done'];
        }
        $out = ['Upgrade Assistant for Zen Cart diagnostic', ''];
        $out[] = 'No file names, paths, addresses, logins, table names or settings are in this file. Only counts and masked name patterns.';
        $out[] = '';
        $out[] = '## Run';
        $out[] = 'App ' . UA_VERSION . ', PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ', ' . PHP_OS_FAMILY;
        $out[] = 'Extensions: ' . implode(', ', array_map(static fn(string $e): string => $e . (extension_loaded($e) ? ' yes' : ' no'), ['zip', 'sodium', 'openssl', 'ftp', 'mysqli']));
        $out[] = 'Store from: ' . ($d['source']['proto'] ?? $d['source']['type'] ?? 'not chosen') . ', collected by: ' . ($d['collect_mode'] ?? 'n/a');
        $out[] = 'Zen Cart: ' . ($d['version'] ?? 'unknown') . (!empty($d['download_failed']) ? ', release download failed (uploaded instead)' : '') . (!empty($d['wrong_release']) ? ', release did not match at first' : '');
        $out[] = 'Database: ' . (($d['steps']['database']['status'] ?? '') === 'skipped' ? 'skipped' : (isset($d['prefix']) ? 'read' . ($d['prefix'] !== '' ? ', with table prefix' : '') : 'not read'));
        $steps = [];
        foreach ($d['steps'] ?? [] as $step => $s) {
            $steps[] = $step . ' ' . ($s['status'] ?? '?');
        }
        $out[] = 'Steps: ' . ($steps === [] ? 'none yet' : implode(', ', $steps));
        if (!empty($d['problem'])) {
            $out[] = 'Stopped at: ' . ($d['problem']['step'] ?? '?') . ', ' . ($d['problem']['code'] ?? '?');
        }

        $report = $job->report();
        if ($report === null) {
            $out[] = '';
            $out[] = 'The comparison had not finished, so there are no results yet.';
            return implode("\n", $out) . "\n";
        }
        $c = $report['counts'];
        $out[] = '';
        $out[] = '## Results';
        $out[] = 'Files compared ' . ($report['store']['files_compared'] ?? 0) . ', same as Zen Cart ' . $c['same'] . ', skipped ' . $c['skipped'] . ' (runtime data ' . ($c['generated'] ?? 0) . '), missing ' . $c['missing'];
        $out[] = 'Edited ' . $c['edited'] . ', line endings only ' . $c['line_endings'] . ', overrides ' . $c['overrides'] . ', exact override copies ' . $c['override_copies'];
        $out[] = 'Added ' . $c['added'] . ', backup copies ' . $c['backups'] . ', masked for secrets ' . $c['secret'] . ', plugins ' . $c['plugins'];
        $out[] = 'Admin folder renamed: ' . (!empty($report['store']['admin_folder_renamed']) ? 'yes' : 'no') . ', templates ' . count($report['store']['templates'] ?? []);
        if (!empty($c['database'])) {
            $db = [];
            foreach ($c['database'] as $k => $v) {
                $db[] = $k . ' ' . (is_array($v) ? count($v) : $v);
            }
            $out[] = 'Database: ' . implode(', ', $db);
        }

        $features = $report['features'];
        $types = $sizes = [];
        $withDb = 0;
        foreach ($features as $f) {
            $key = ($f['type'] ?? '?') . '/' . ($f['source'] ?? '?');
            $types[$key] = ($types[$key] ?? 0) + 1;
            $n = count($f['files']);
            $bucket = $n <= 1 ? '1' : ($n <= 5 ? '2-5' : ($n <= 20 ? '6-20' : ($n <= 100 ? '21-100' : '100+')));
            $sizes[$bucket] = ($sizes[$bucket] ?? 0) + 1;
            if (!empty($f['tables']) || !empty($f['settings'])) {
                $withDb++;
            }
        }
        arsort($types);
        $loose = array_sum(array_map('count', $report['loose'] ?? []));
        $out[] = '';
        $out[] = '## Features';
        $out[] = count($features) . ' features, ' . $withDb . ' with database items, ' . $loose . ' loose files in ' . count($report['loose'] ?? []) . ' folders, ' . count($d['dropped'] ?? []) . ' marked no longer needed';
        $out[] = 'Kinds: ' . self::pairs($types);
        $ordered = [];
        foreach (['1', '2-5', '6-20', '21-100', '100+'] as $bucket) {
            $ordered[] = $bucket . ' ' . ($sizes[$bucket] ?? 0);
        }
        $out[] = 'Files per feature: ' . implode(', ', $ordered);

        $types = $unknown = [];
        foreach (array_keys($report['added'] ?? []) as $path) {
            $ext = self::ext($path);
            $types[$ext] = ($types[$ext] ?? 0) + 1;
            if (preg_match('~\.(?:' . Paths::LIVE_TYPES . ')$~i', $path) !== 1) {
                $shape = self::shape($path);
                $unknown[$shape] = ($unknown[$shape] ?? 0) + 1;
            }
        }
        arsort($types);
        arsort($unknown);
        $copies = [];
        foreach (array_keys($report['backups'] ?? []) as $path) {
            $shape = self::shape($path);
            $copies[$shape] = ($copies[$shape] ?? 0) + 1;
        }
        arsort($copies);
        $out[] = '';
        $out[] = '## Name patterns';
        $out[] = 'Added files by type: ' . self::pairs($types);
        $out[] = 'Added files of other types: ' . self::pairs($unknown);
        $out[] = 'Backup copy patterns: ' . self::pairs($copies);
        $out[] = '';
        $out[] = 'In patterns, * is any name, 9 is any digit.';
        return implode("\n", $out) . "\n";
    }

    /**
     * A file name with everything personal masked: known file types and backup words stay, other letters become *,
     * digits become 9.
     */
    public static function shape(string $path): string
    {
        $name = basename($path);
        $keep = '~^(?:' . Paths::LIVE_TYPES . '|' . Paths::BACKUP_WORDS . '|min|of)$~i';
        $name = (string)preg_replace('~\d~', '9', $name);
        $name = (string)preg_replace_callback('~[A-Za-z]+~', static fn(array $m): string => preg_match($keep, $m[0]) === 1 ? $m[0] : '*', $name);
        $name = (string)preg_replace('~\*(?:[ _-]?\*)+~', '*', $name);
        return $name;
    }

    private static function ext(string $path): string
    {
        $name = basename($path);
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return '(none)';
        }
        $ext = strtolower(substr($name, $dot + 1));
        return preg_match('~^[a-z0-9]{1,8}$~', $ext) === 1 ? '.' . $ext : '(other)';
    }

    private static function pairs(array $counts, bool $limit = true): string
    {
        if ($counts === []) {
            return 'none';
        }
        $out = [];
        $rest = 0;
        $i = 0;
        foreach ($counts as $k => $n) {
            if ($limit && ++$i > self::TOP) {
                $rest += $n;
                continue;
            }
            $out[] = $k . ' ' . $n;
        }
        return implode(', ', $out) . ($rest > 0 ? ', others ' . $rest : '');
    }
}
