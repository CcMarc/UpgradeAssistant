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
 * What the official release itself puts in a database: tables, columns, setting keys, groups and admin pages.
 * Keys and tables named in any release SQL (installs and every upgrade script) or quoted in release PHP
 * count as stock, so leftovers of older versions and keys created by stock modules are not reported.
 */
final class Stock
{
    public array $tables = [];
    public array $columns = [];
    public array $keys = [];
    public array $groupTitles = [];
    public array $pages = [];
    public array $names = [];

    public static function fromRelease(Tree $release): self
    {
        $stock = new self();
        foreach ($release->files() as $path => $size) {
            $isSql = str_starts_with($path, 'zc_install/') && str_ends_with($path, '.sql');
            $isPhp = str_ends_with($path, '.php') && !str_starts_with($path, 'zc_install/') && $size < 2 * 1024 * 1024;
            if (!$isSql && !$isPhp && !($size < 2 * 1024 * 1024 && str_starts_with($path, 'zc_install/') && str_ends_with($path, '.php'))) {
                continue;
            }
            $text = $release->read($path);
            if ($text === null) {
                continue;
            }
            if ($isSql && preg_match('~/mysql_zencart\.sql$~', $path) === 1) {
                $schema = Schema::fromString($text);
                if ($schema !== null) {
                    foreach ($schema->tables as $table => $cols) {
                        $stock->tables[$table] = true;
                        $stock->columns[$table] = array_flip($cols);
                    }
                    foreach ($schema->settingKeys() as $key => $info) {
                        $stock->keys[$key] = true;
                    }
                    foreach ($schema->groups() as $title) {
                        $stock->groupTitles[self::norm($title)] = true;
                    }
                    foreach ($schema->adminPages() as $key => $info) {
                        $stock->pages[$key] = true;
                    }
                }
            }
            if ($isSql) {
                if (preg_match_all('~(?:CREATE\s+TABLE|ALTER\s+TABLE|DROP\s+TABLE|RENAME\s+TABLE|INTO|FROM|UPDATE)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?(\w+)`?~i', $text, $m) > 0) {
                    foreach ($m[1] as $t) {
                        $stock->names[strtolower($t)] = true;
                    }
                }
                if (preg_match_all("~configuration_group_title\s*=\s*'([^']+)'|VALUES\s*\(\s*(?:\d+\s*,\s*)?'([^']+)'~i", $text, $m) > 0) {
                    foreach (array_merge($m[1], $m[2]) as $title) {
                        if ($title !== '') {
                            $stock->groupTitles[self::norm($title)] = true;
                        }
                    }
                }
                if (preg_match_all("~'([a-z][A-Za-z0-9]+)'~", $text, $m) > 0) {
                    foreach ($m[1] as $k) {
                        $stock->pages[$k] = $stock->pages[$k] ?? true;
                    }
                }
            }
            if (preg_match_all("~['\"]([A-Z][A-Z0-9_]{3,})['\"]~", $text, $m) > 0) {
                foreach ($m[1] as $k) {
                    $stock->keys[$k] = true;
                }
            }
            if ($isPhp && preg_match_all("~define\(\s*'TABLE_\w+'\s*,\s*DB_PREFIX\s*\.\s*'(\w+)'~", $text, $m) > 0) {
                foreach ($m[1] as $t) {
                    $stock->tables[$t] = $stock->tables[$t] ?? true;
                }
            }
        }
        return $stock;
    }

    public static function norm(string $s): string
    {
        return trim((string)preg_replace('~[^a-z0-9]+~', ' ', strtolower($s)));
    }

    /**
     * The store's database items that the release does not account for.
     */
    public function compare(Schema $store): array
    {
        $extraTables = [];
        $extraColumns = [];
        foreach ($store->tables as $table => $cols) {
            if (!isset($this->tables[$table]) && !isset($this->names[strtolower($table)])) {
                $extraTables[$table] = $cols;
                continue;
            }
            if (isset($this->columns[$table])) {
                $extra = array_values(array_filter($cols, fn(string $c): bool => !isset($this->columns[$table][$c])));
                if ($extra !== []) {
                    $extraColumns[$table] = $extra;
                }
            }
        }
        $groups = $store->groups();
        $extraGroups = [];
        foreach ($groups as $id => $title) {
            if (!isset($this->groupTitles[self::norm($title)])) {
                $extraGroups[$id] = $title;
            }
        }
        $extraKeys = [];
        foreach ($store->settingKeys() as $key => $info) {
            if (!isset($this->keys[$key])) {
                $extraKeys[$key] = ['group' => $groups[$info['group']] ?? $info['group']];
            }
        }
        $extraPages = [];
        foreach ($store->adminPages() as $key => $info) {
            if (!isset($this->pages[$key])) {
                $extraPages[$key] = $info;
            }
        }
        return [
            'prefix' => $store->prefix,
            'charset' => $store->charset(),
            'tables' => $extraTables,
            'columns' => $extraColumns,
            'groups' => $extraGroups,
            'settings' => $extraKeys,
            'admin_pages' => $extraPages,
            'rows' => $store->counts === [] && $store->status === [] ? [] : array_map(static fn($t) => (int)($store->counts[$t] ?? 0), array_combine(array_keys($extraTables), array_keys($extraTables)) ?: []),
            'status' => $store->status,
        ];
    }
}
