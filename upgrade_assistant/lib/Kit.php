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
 * Builds the package: the files an AI or a developer needs, and the documents that explain them.
 */
final class Kit
{
    public static function build(array $report, Tree $store, Tree $release, string $target, array $dropped = [], string $diagnostic = ''): int
    {
        $refs = $dropped !== [] ? Refs::find($report, $store, $dropped) : [];
        $dropped = array_flip($dropped);
        $report['dropped'] = [];
        $kept = [];
        foreach ($report['features'] as $feature) {
            if (isset($dropped[$feature['id']])) {
                $feature['referenced_by'] = $refs[$feature['id']] ?? [];
                $report['dropped'][] = $feature;
            } else {
                $kept[] = $feature;
            }
        }
        $report['features'] = $kept;
        $zip = new \ZipArchive();
        @unlink($target);
        if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return 0;
        }
        $secret = array_flip($report['secret']);
        $masked = [];
        foreach ($report['secret'] as $path) {
            if (!Paths::isCredential($path)) {
                $masked[$path] = true;
                unset($secret[$path]);
            }
        }
        $known = [];
        $params = [];
        foreach (array_keys($masked) as $path) {
            $text = $store->read((string)$path);
            if ($text !== null && !LineDiff::isBinary($text)) {
                $lines = explode("\n", $text);
                $known += SecretScreen::values($lines);
                $params += SecretScreen::gateParams($lines);
            }
        }
        $admin = $store->adminFolder();
        $log = [];
        $clean = static function (string $data, bool $flagged, string $name) use ($known, $params, $admin, &$log): string {
            if (LineDiff::isBinary($data)) {
                return $data;
            }
            $before = explode("\n", $data);
            $kinds = [];
            if ($flagged) {
                foreach (SecretScreen::scan($before) as $idx => $hits) {
                    foreach ($hits as $hit) {
                        $kinds[$idx][self::maskKind($hit[2])] = true;
                    }
                }
                $data = self::mask($data);
            }
            if (!Paths::isPackageCode($name)) {
                $data = SecretScreen::scrub($data, $known, $params, Paths::mayHoldIps($name));
            }
            $after = explode("\n", $data);
            foreach ($after as $idx => $line) {
                if ($line !== ($before[$idx] ?? $line)) {
                    $found = array_keys($kinds[$idx] ?? []);
                    if (count($found) > 1) {
                        $found = array_values(array_diff($found, [App::t('kit.kind_repeat')]));
                    }
                    if ($found === []) {
                        $found = [str_contains($line, '*.*.*.*') ? App::t('kit.kind_ip') : App::t('kit.kind_repeat')];
                    }
                    $log[$name][$idx + 1] = $found;
                }
            }
            if ($admin !== 'admin' && $admin !== '') {
                $after = strlen($admin) >= 6 ? '(?![\w\-])' : '(?=/|[\'"]|$)';
                $data = (string)preg_replace('~(?<![\w.\-])' . preg_quote($admin, '~') . $after . '~m', 'admin', $data);
            }
            return $data;
        };
        $placed = [];

        foreach ($report['features'] as $feature) {
            foreach ($feature['files'] as $path) {
                if (isset($secret[$path])) {
                    continue;
                }
                $placed[$path] = 'features/' . $feature['id'] . '/' . $path;
            }
        }
        foreach ($report['dropped'] as $feature) {
            foreach ($feature['files'] as $path) {
                if (!isset($secret[$path])) {
                    $placed[$path] = 'not-used/' . $feature['id'] . '/' . $path;
                }
            }
        }
        foreach ($report['loose'] as $folder => $paths) {
            foreach ($paths as $path) {
                if (!isset($secret[$path]) && !isset($placed[$path])) {
                    $placed[$path] = 'features/other/' . $path;
                }
            }
        }
        foreach ($placed as $path => $name) {
            if (!empty($report['added'][$path]['encoded'])) {
                $zip->addFromString($name, App::t('kit.encoded_file') . "\n");
                continue;
            }
            $data = $store->read($path);
            if ($data !== null) {
                $zip->addFromString($name, $clean($data, isset($masked[$path]), $name));
            }
            $original = $report['overrides'][$path]['original'] ?? null;
            if ($original !== null) {
                $orig = $release->read($original);
                if ($orig !== null) {
                    $zip->addFromString($name . '.ORIGINAL', $orig);
                }
            }
        }
        foreach ($report['edited'] as $path => $entry) {
            if (isset($secret[$path])) {
                continue;
            }
            $mine = $store->read($path);
            $theirs = $release->read($path);
            if ($mine !== null && $theirs !== null) {
                $zip->addFromString('core-edits/' . $path, $clean($mine, isset($masked[$path]), 'core-edits/' . $path));
                $zip->addFromString('core-edits/' . $path . '.ORIGINAL', $theirs);
            }
        }
        foreach (['includes/dist-configure.php', 'admin/includes/dist-configure.php'] as $ref) {
            $data = $release->read($ref);
            if ($data !== null) {
                $zip->addFromString('reference/' . $ref, $data);
            }
        }

        $from = (string)$report['store']['version'];
        $prompt = self::prompt($report, count($report['dropped']));
        $zip->addFromString('START_HERE.md', self::fill((string)file_get_contents(UA_DIR . '/lang/en/start_here.md'), [
            'from' => $from,
            'prompt' => trim($prompt),
            'split_note' => '',
            'not_used_row' => $report['dropped'] !== [] ? "\n" . App::t('kit.not_used_row') : '',
            'app_version' => UA_VERSION,
            'repo' => UA_REPO,
            'date' => gmdate('Y-m-d'),
        ]));
        $zip->addFromString('STORE_MAP.md', self::storeMap($report, $placed));
        $zip->addFromString('details/left-out.md', self::leftOut($report));
        $zip->addFromString('details/masked.md', self::maskedList($log));
        if ($diagnostic !== '') {
            $zip->addFromString('details/diagnostic.txt', $diagnostic);
        }
        if ($report['database'] !== null) {
            $zip->addFromString('database/schema.md', self::schema($report['database']));
        }
        $zip->addFromString('store-map.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $zip->close();
        return (int)@filesize($target);
    }

    public static function prompt(array $report, int $dropped = 0): string
    {
        $text = (string)file_get_contents(UA_DIR . '/lang/en/prompt.md');
        if ($dropped === 0) {
            $text = (string)preg_replace('~\{\{#dropped\}\}.*?\{\{/dropped\}\}~s', '', $text);
        }
        $text = str_replace(['{{#dropped}}', '{{/dropped}}'], '', $text);
        return trim(self::fill($text, [
            'from' => (string)$report['store']['version'],
            'database_clause' => $report['database'] !== null ? App::t('kit.database_clause') : App::t('kit.no_database_clause'),
            'database_signals' => $report['database'] !== null ? App::t('kit.database_signals') : '',
            'app_version' => UA_VERSION,
            'repo' => UA_REPO,
        ]));
    }

    /**
     * The text with every value the secret screen flags replaced by asterisks.
     */
    private static function mask(string $text): string
    {
        $lines = explode("\n", $text);
        foreach (SecretScreen::scan($lines) as $idx => $hits) {
            $lines[$idx] = SecretScreen::mask($lines[$idx], $hits);
        }
        return implode("\n", $lines);
    }

    private static function fill(string $text, array $values): string
    {
        foreach ($values as $key => $value) {
            $text = str_replace('{{' . $key . '}}', (string)$value, $text);
        }
        return $text;
    }

    private static function storeMap(array $r, array $placed): string
    {
        $c = $r['counts'];
        $out = [];
        $out[] = '# ' . App::t('kit.map_title', $r['store']['version']);
        $out[] = '';
        $line = App::t('kit.map_counts', $c['features'], $c['edited']);
        if ($c['database'] !== null) {
            $line .= ' ' . App::t('kit.map_db_counts', $c['database']['tables'], $c['database']['settings']);
        }
        $out[] = $line;
        if ($r['store']['templates'] !== []) {
            $out[] = '';
            $out[] = App::t('kit.templates', implode(', ', $r['store']['templates']));
        }
        if ($r['store']['admin_folder_renamed']) {
            $out[] = '';
            $out[] = App::t('kit.admin_renamed');
        }
        $where = static function (array $f) use ($placed): string {
            foreach ($f['files'] as $path) {
                if (isset($placed[$path])) {
                    return substr($placed[$path], 0, strlen($placed[$path]) - strlen($path));
                }
            }
            return '';
        };
        $statusSource = $r['database']['extra'] ?? [];
        $out[] = '';
        $out[] = '## ' . App::t('kit.index_heading');
        $out[] = '';
        $out[] = App::t('kit.index_note');
        $out[] = '';
        $out[] = '| ' . implode(' | ', array_map(static fn(string $k): string => App::t($k), ['kit.col_feature', 'kit.col_kind', 'kit.col_files', 'kit.col_changed', 'kit.col_database', 'kit.col_folder'])) . ' |';
        $out[] = '|---|---|--:|---|---|---|';
        foreach ($r['features'] as $f) {
            $db = [];
            foreach (['tables' => 'kit.n_tables', 'settings' => 'kit.n_settings', 'admin_pages' => 'kit.n_pages'] as $key => $label) {
                if (($f[$key] ?? []) !== []) {
                    $db[] = count($f[$key]) === 1 ? App::t($label . '_one') : App::t($label, count($f[$key]));
                }
            }
            $rows = 0;
            foreach ($f['tables'] ?? [] as $table) {
                $rows += (int)($statusSource['rows'][$table] ?? 0);
            }
            if (($f['tables'] ?? []) !== [] && isset($statusSource['rows'])) {
                $db[] = App::t('kit.n_rows', number_format($rows));
            }
            $state = self::switchedOn($f['settings'] ?? [], $statusSource['status'] ?? []);
            if ($state !== null) {
                $db[] = App::t($state ? 'kit.on' : 'kit.off');
            }
            $name = !empty($f['additions']) ? App::t('result.additions', $f['name']) : $f['name'];
            $out[] = '| ' . str_replace('|', '/', $name) . ' | ' . App::t('type.' . $f['type']) . ' | ' . count($f['files']) . (!empty($f['encoded']) ? ' ' . App::t('kit.n_encoded', $f['encoded']) : '') . ' | ' . ($f['changed'] ?? '') . ' | ' . implode(', ', $db) . ' | ' . ($where($f) !== '' ? '`' . $where($f) . '`' : '') . ' |';
        }
        $out[] = '';
        $out[] = '## ' . App::t('kit.features');
        $out[] = '';
        $out[] = App::t('kit.features_note');
        foreach ($r['features'] as $f) {
            $out[] = '';
            $out[] = '### ' . (!empty($f['additions']) ? App::t('result.additions', $f['name']) : $f['name']) . ' (' . App::t('type.' . $f['type']) . ')';
            $out[] = '';
            if (!empty($f['changed'])) {
                $out[] = '- ' . App::t('kit.changed', $f['changed']);
            }
            if (!empty($f['plugin'])) {
                $out[] = '- ' . App::t('kit.plugin_path') . ' `' . $f['plugin'] . '`';
            }
            if (!empty($f['folder'])) {
                $out[] = '- ' . App::t('kit.folder_path') . ' `' . $f['folder'] . '`';
            }
            if ($where($f) !== '') {
                $out[] = '- ' . App::t('kit.in_package') . ' `' . $where($f) . '`';
            }
            if (!empty($f['encoded'])) {
                $out[] = '- ' . App::t('kit.encoded_note', $f['encoded']);
            }
            $shown = 0;
            foreach ($f['files'] as $path) {
                $secret = in_array($path, $r['secret'], true);
                if ($shown >= self::FILES_SHOWN && !$secret) {
                    continue;
                }
                $shown++;
                $out[] = '- `' . $path . '`' . (!$secret ? '' : (Paths::isCredential($path) ? ' ' . App::t('kit.left_out') : ' ' . App::t('kit.masked')));
            }
            if (count($f['files']) > $shown) {
                $out[] = '- ' . App::t('kit.more_files', count($f['files']) - $shown);
            }
            foreach (['tables' => 'kit.table', 'groups' => 'kit.group', 'settings' => 'kit.setting', 'admin_pages' => 'kit.admin_page'] as $key => $label) {
                foreach ($f[$key] ?? [] as $item) {
                    $out[] = '- ' . App::t($label) . ' `' . $item . '`';
                }
            }
        }
        if ($r['loose'] !== []) {
            $out[] = '';
            $out[] = '### ' . App::t('result.other_files');
            $out[] = '';
            foreach ($r['loose'] as $folder => $paths) {
                foreach ($paths as $path) {
                    $out[] = '- `' . $path . '`';
                }
            }
        }
        $out[] = '';
        $extraPlugins = array_values(array_filter($r['plugins'] ?? [], static fn(array $p): bool => !$p['stock']));
        if ($extraPlugins !== []) {
            $out[] = '## ' . App::t('kit.plugins');
            $out[] = '';
            $out[] = App::t('kit.plugins_note');
            $out[] = '';
            foreach ($extraPlugins as $p) {
                $out[] = '- `' . $p['name'] . '` ' . implode(', ', $p['versions']);
            }
            $out[] = '';
        }
        if (($r['dropped'] ?? []) !== []) {
            $out[] = '## ' . App::t('kit.dropped_heading');
            $out[] = '';
            $out[] = App::t('kit.dropped_note');
            foreach ($r['dropped'] as $f) {
                $out[] = '';
                $out[] = '### ' . $f['name'] . ' (' . App::t('type.' . $f['type']) . ')';
                $out[] = '';
                $out[] = '- ' . App::t('result.files', count($f['files'])) . (!empty($f['changed']) ? ', ' . App::t('kit.changed', $f['changed']) : '') . ', `not-used/' . $f['id'] . '/`';
                if (($f['referenced_by'] ?? []) === []) {
                    $out[] = '- ' . App::t('kit.no_refs');
                } else {
                    $out[] = '- ' . App::t('kit.refs');
                    foreach ($f['referenced_by'] as $path => $words) {
                        $out[] = '  - `' . $path . '` ' . App::t('kit.uses') . ' `' . implode('`, `', $words) . '`';
                    }
                }
                foreach (['tables' => 'kit.table', 'groups' => 'kit.group', 'settings' => 'kit.setting', 'admin_pages' => 'kit.admin_page'] as $key => $label) {
                    foreach ($f[$key] ?? [] as $item) {
                        $out[] = '- ' . App::t($label) . ' `' . $item . '`';
                    }
                }
            }
            $out[] = '';
        }
        $out[] = '## ' . App::t('result.edited_heading');
        $out[] = '';
        if ($r['edited'] === []) {
            $out[] = App::t('kit.none');
        }
        foreach ($r['edited'] as $path => $e) {
            $out[] = '- `' . $path . '` +' . $e['added'] . ' -' . $e['removed'] . (in_array($path, $r['secret'], true) ? ' ' . App::t('kit.masked') : '');
        }
        if ($r['overrides'] !== []) {
            $out[] = '';
            $out[] = '## ' . App::t('result.overrides_heading');
            $out[] = '';
            foreach ($r['overrides'] as $path => $e) {
                $out[] = '- `' . $path . '` ' . App::t('kit.replaces') . ' `' . $e['original'] . '`';
            }
        }
        $out[] = '';
        $out[] = '## ' . App::t('result.database_heading');
        $out[] = '';
        if ($r['database'] === null) {
            $out[] = App::t('kit.no_database');
        } else {
            $out[] = App::t('kit.see_schema');
            if ($r['database']['charset'] !== '' && !str_starts_with($r['database']['charset'], 'utf8mb4')) {
                $out[] = '';
                $out[] = App::t('result.charset', $r['database']['charset']);
            }
        }
        $out[] = '';
        $out[] = '## ' . App::t('kit.left_out_heading');
        $out[] = '';
        $credentials = array_values(array_filter($r['secret'], Paths::isCredential(...)));
        if ($credentials !== []) {
            $out[] = '- ' . App::t('kit.left_secret', count($credentials));
            foreach ($credentials as $path) {
                $out[] = '  - `' . $path . '`';
            }
        }
        $maskedCount = count($r['secret']) - count($credentials);
        if ($maskedCount > 0) {
            $out[] = '- ' . App::t('kit.masked_count', $maskedCount);
        }
        $out[] = '- ' . App::t('kit.left_backups', count($r['backups']));
        if ($r['override_copies'] !== []) {
            $out[] = '- ' . App::t('kit.left_copies', count($r['override_copies']));
        }
        if ($r['line_endings'] !== []) {
            $out[] = '- ' . App::t('result.line_endings', count($r['line_endings']));
        }
        $out[] = '- ' . App::t('kit.left_skipped', $c['skipped']);
        $out[] = '';
        $out[] = App::t('kit.left_out_details');
        if ($r['missing']['total'] > 0) {
            $out[] = '';
            $out[] = '## ' . App::t('kit.missing_heading');
            $out[] = '';
            foreach ($r['missing']['folders'] as $folder => $n) {
                $out[] = '- `' . $folder . '/` ' . App::t('kit.whole_folder', $n);
            }
            foreach ($r['missing']['files'] as $path) {
                $out[] = '- `' . $path . '`';
            }
        }
        return implode("\n", $out) . "\n";
    }

    private const FILES_SHOWN = 8;

    private static function maskKind(string $rule): string
    {
        return App::t(match ($rule) {
            'db_credential', 'db_connect' => 'kit.kind_db',
            'access_gate' => 'kit.kind_gate',
            'personal' => 'kit.kind_personal',
            'private_key_block' => 'kit.kind_private_key',
            'repeat' => 'kit.kind_repeat',
            default => 'kit.kind_key',
        });
    }

    /**
     * Where values were replaced with ****, by file and line, and what kind of value each was. Never the value.
     */
    private static function maskedList(array $log): string
    {
        ksort($log, SORT_STRING);
        $out = ['# ' . App::t('kit.masked_heading'), '', App::t('kit.masked_intro'), ''];
        if ($log === []) {
            $out[] = App::t('kit.none');
        }
        foreach ($log as $file => $lines) {
            ksort($lines);
            $out[] = '## `' . $file . '`';
            $out[] = '';
            foreach ($lines as $n => $kinds) {
                $out[] = '- ' . App::t('kit.line', $n) . ': ' . implode(', ', $kinds);
            }
            $out[] = '';
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * Whether a feature's own on/off settings say it is switched on: true, false, or null when it has none.
     */
    private static function switchedOn(array $settings, array $status): ?bool
    {
        $seen = false;
        foreach ($settings as $key) {
            if (!str_ends_with((string)$key, '_STATUS') || !isset($status[$key])) {
                continue;
            }
            $seen = true;
            if (preg_match('~^(?:true|1|yes|on|enabled?|active)$~i', trim((string)$status[$key])) === 1) {
                return true;
            }
        }
        return $seen ? false : null;
    }

    /**
     * The full lists of what was left out, kept apart so STORE_MAP.md stays readable.
     */
    private static function leftOut(array $r): string
    {
        $out = ['# ' . App::t('kit.left_out_heading'), ''];
        $out[] = '## ' . App::t('kit.left_backups', count($r['backups']));
        $out[] = '';
        $out[] = App::t('kit.backups_note');
        $out[] = '';
        foreach ($r['backups'] as $path => $e) {
            $out[] = '- `' . $path . '`' . (!empty($e['of']) ? ' (' . App::t('kit.copy_of') . ' `' . $e['of'] . '`)' : '');
        }
        if ($r['override_copies'] !== []) {
            $out[] = '';
            $out[] = '## ' . App::t('kit.left_copies', count($r['override_copies']));
            $out[] = '';
            foreach ($r['override_copies'] as $path) {
                $out[] = '- `' . $path . '`';
            }
        }
        return implode("\n", $out) . "\n";
    }

    private static function schema(array $db): string
    {
        $x = $db['extra'];
        $out = ['# ' . App::t('result.database_heading'), ''];
        $out[] = App::t('kit.prefix', $db['prefix'] === '' ? App::t('kit.none_short') : '`' . $db['prefix'] . '`') . ' ' . App::t('kit.charset', $db['charset'] === '' ? '?' : $db['charset']);
        $out[] = '';
        $out[] = '## ' . App::t('kit.extra_tables');
        $out[] = '';
        if ($x['tables'] === []) {
            $out[] = App::t('kit.none');
        }
        foreach ($x['tables'] as $table => $cols) {
            $rows = isset($x['rows'][$table]) ? ' (' . ((int)$x['rows'][$table] === 1 ? App::t('kit.one_row') : App::t('kit.n_rows', number_format((int)$x['rows'][$table]))) . ')' : '';
            $out[] = '- `' . $table . '`' . $rows . ': ' . implode(', ', $cols);
        }
        $out[] = '';
        $out[] = '## ' . App::t('result.columns');
        $out[] = '';
        if ($x['columns'] === []) {
            $out[] = App::t('kit.none');
        }
        foreach ($x['columns'] as $table => $cols) {
            $out[] = '- `' . $table . '`: ' . implode(', ', $cols);
        }
        $out[] = '';
        $out[] = '## ' . App::t('kit.extra_settings');
        $out[] = '';
        if ($x['settings'] === []) {
            $out[] = App::t('kit.none');
        }
        foreach ($x['settings'] as $key => $info) {
            $out[] = '- `' . $key . '` (' . $info['group'] . ')';
        }
        $out[] = '';
        $out[] = '## ' . App::t('kit.extra_pages');
        $out[] = '';
        if ($x['admin_pages'] === []) {
            $out[] = App::t('kit.none');
        }
        foreach ($x['admin_pages'] as $key => $info) {
            $out[] = '- `' . $key . '`: ' . $info['main_page'] . ' (' . $info['menu'] . ')';
        }
        $status = $x['status'] ?? [];
        if ($status !== []) {
            $out[] = '';
            $out[] = '## ' . App::t('kit.switched_heading');
            $out[] = '';
            $out[] = App::t('kit.switched_note');
            $out[] = '';
            foreach ($status as $key => $value) {
                if (str_ends_with((string)$key, '_INSTALLED')) {
                    $out[] = '- `' . $key . '`: ' . ($value === '' ? App::t('kit.none_short') : '`' . str_replace(';', '`, `', (string)$value) . '`');
                }
            }
            foreach ($status as $key => $value) {
                if (str_ends_with((string)$key, '_STATUS') && isset($x['settings'][$key])) {
                    $out[] = '- `' . $key . '`: ' . $value;
                }
            }
        }
        $out[] = '';
        $out[] = App::t('kit.values_note');
        return implode("\n", $out) . "\n";
    }
}
