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
 * The store map: everything found, in one array that the screens, the package and store-map.json share.
 */
final class Report
{
    public static function build(Analyzer $analyzer, ?Stock $stock, ?Schema $schema, array $meta = []): array
    {
        $state = $analyzer->state;
        $files = $analyzer->files();
        $db = ($stock !== null && $schema !== null) ? $stock->compare($schema) : [];
        $installed = [];
        foreach ($state['plugins'] ?? [] as $name => $versions) {
            if (!isset($analyzer->releasePlugins()[$name])) {
                $installed[$name] = array_keys($versions);
            }
        }
        $grouped = Features::group($files, $db, $state['custom_templates'], $installed, $analyzer->releaseDirs());

        $classes = [];
        foreach ($files as $path => $entry) {
            $classes[$entry['class']][$path] = $entry;
        }
        $edited = $classes['edited'] ?? [];
        uasort($edited, static fn(array $a, array $b): int => ($b['added'] + $b['removed']) <=> ($a['added'] + $a['removed']));

        $secret = [];
        foreach ($files as $path => $entry) {
            if ($entry['class'] === 'secret' || !empty($entry['secret'])) {
                $secret[] = $path;
            }
        }

        $missing = $analyzer->missing();
        $stockPlugins = [];
        foreach (array_keys($analyzer->releasePlugins()) as $name) {
            $stockPlugins[$name] = true;
        }
        $plugins = [];
        foreach ($state['plugins'] ?? [] as $name => $versions) {
            $plugins[] = ['name' => $name, 'versions' => array_keys($versions), 'stock' => isset($stockPlugins[$name])];
        }
        usort($plugins, static fn(array $a, array $b): int => [$a['stock'], $a['name']] <=> [$b['stock'], $b['name']]);
        $dbCounts = $db === [] ? null : [
            'tables' => count($db['tables']),
            'columns' => array_sum(array_map('count', $db['columns'])),
            'settings' => count($db['settings']),
            'groups' => count($db['groups']),
            'admin_pages' => count($db['admin_pages']),
        ];

        return [
            'app' => ['name' => 'Upgrade Assistant for Zen Cart', 'version' => UA_VERSION, 'made' => gmdate('Y-m-d\TH:i:s\Z'), 'repo' => UA_REPO],
            'store' => [
                'version' => $state['store_version'],
                'admin_folder_renamed' => $state['admin'] !== 'admin',
                'templates' => $state['custom_templates'],
                'files_compared' => count($state['queue']),
            ] + $meta,
            'counts' => [
                'features' => count($grouped['features']),
                'edited' => count($edited),
                'line_endings' => count($classes['line_endings'] ?? []),
                'overrides' => count($classes['override'] ?? []),
                'override_copies' => count($classes['override_copy'] ?? []),
                'added' => count($classes['added'] ?? []),
                'backups' => count($classes['backup'] ?? []),
                'secret' => count($secret),
                'same' => $state['same'],
                'skipped' => $state['skipped'],
                'generated' => $state['generated'] ?? 0,
                'missing' => $missing['total'],
                'plugins' => count(array_filter($plugins, static fn(array $p): bool => !$p['stock'])),
                'database' => $dbCounts,
            ],
            'features' => $grouped['features'],
            'loose' => $grouped['loose'],
            'edited' => $edited,
            'overrides' => $classes['override'] ?? [],
            'override_copies' => array_keys($classes['override_copy'] ?? []),
            'line_endings' => array_keys($classes['line_endings'] ?? []),
            'backups' => $classes['backup'] ?? [],
            'added' => $classes['added'] ?? [],
            'secret' => $secret,
            'missing' => $missing,
            'plugins' => $plugins,
            'database' => $db === [] ? null : [
                'prefix' => $db['prefix'],
                'charset' => $db['charset'],
                'extra' => $db,
                'unclaimed' => $grouped['unclaimed'],
            ],
        ];
    }
}
