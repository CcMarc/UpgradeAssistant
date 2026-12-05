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
 * Groups added files, installed plugins and database items into likely features.
 *
 * Order of evidence, strongest first:
 *  1. An installed plugin in zc_plugins/ is a feature. Database items named after it join it.
 *  2. A folder the release does not have is one feature (an add-on's own folder, a bundled library).
 *  3. Files sharing a name stem across folders are one feature.
 *  4. A settings group not matched above is a feature of its own.
 * Stems that name an area Zen Cart already has (login, product_info, account ...) collect added files
 * but never pull in database items by name, since many add-ons use those words.
 */
final class Features
{
    private const PREFIXES = ['tpl_', 'header_php_', 'jscript_', 'on_load_', 'ot_', 'define_', 'class_', 'lang_', 'observer_', 'config_', 'init_', 'auto_', 'zcobserver', 'zcajax', 'ajax_', 'popup_', 'box_', 'extra_'];
    private const SUFFIXES = ['_default', '_dhtml', '_catalog', '_configuration', '_customers', '_extras', '_gv_admin', '_localization', '_modules', '_reports', '_taxes', '_tools', '_admin', '_display', '_marketing', '_sidebox', '_page', '_module', '_functions', '_install', '_uninstall', '_observer', '_main', '_header', '_footer', '_listing', '_info', '_table', '_filenames', '_names', '_name', '_defines', '_settings', '_config'];
    private const GENERIC = [
        'index', 'header', 'footer', 'main', 'main_page', 'default', 'english', 'stylesheet', 'style', 'styles', 'functions', 'general', 'common',
        'jscript', 'css', 'template_info', 'tpl', 'admin', 'readme', 'install', 'uninstall', 'config', 'configure', 'htaccess', 'application_top',
        'application_bottom', 'html_header', 'breadcrumb', 'meta_tags', 'database_tables', 'filenames', 'extra', 'custom', 'js', 'jquery', 'script',
        'scripts', 'en', 'lang', 'language', 'languages', 'template', 'sidebox', 'sideboxes', 'module', 'modules', 'page', 'pages', 'button', 'buttons',
        'icons', 'images', 'fonts', 'boxes', 'gitkeep', 'test', 'tests', 'debug', 'blank', 'empty', 'print', 'mobile', 'home', 'core', 'base', 'init',
        'product', 'products', 'version', 'versions', 'service', 'services', 'file', 'files', 'data', 'helper', 'helpers', 'util', 'utils', 'utility',
        'class', 'classes', 'object', 'objects', 'cache', 'loader', 'manager', 'handler', 'controller', 'model', 'view', 'views', 'api', 'ajax', 'cron',
        'order', 'orders', 'customer', 'customers', 'account', 'login', 'logout', 'cart', 'checkout', 'search', 'report', 'reports', 'email', 'emails',
        'image', 'category', 'categories', 'option', 'options', 'setting', 'settings', 'status', 'update', 'updates', 'list', 'item', 'items', 'new',
        'old', 'temp', 'tmp', 'info', 'help', 'tools', 'tool', 'misc', 'other', 'shared', 'global', 'local', 'vendor', 'vendors', 'lib', 'src', 'dist',
        'var', 'app', 'examples', 'example', 'docs', 'doc', 'demo', 'demos', 'samples', 'sample', 'assets', 'public', 'resources', 'libs', 'includes',
    ];
    private const BROAD = [
        'google', 'paypal', 'amazon', 'facebook', 'twitter', 'stripe', 'square', 'ajax', 'zen', 'zencart', 'numinix', 'jquery', 'bootstrap',
        'shipping', 'payment', 'product', 'products', 'order', 'orders', 'customer', 'customers', 'image', 'images', 'admin', 'store', 'shop',
        'email', 'mail', 'cart', 'checkout', 'account', 'review', 'reviews', 'search', 'sale', 'sales', 'coupon', 'coupons', 'config', 'module',
    ];

    private const KIND_FOLDERS = [
        'english', 'observers', 'pages', 'payment', 'shipping', 'order_total', 'sideboxes', 'extra_definitions', 'html_includes', 'extra_boxes',
        'boxes', 'overrides', 'classes', 'functions', 'extra_functions', 'modules', 'languages', 'templates', 'auto_loaders', 'init_includes',
        'extra_datafiles', 'extra_configures', 'css', 'jscript', 'images', 'common', 'buttons', 'icons', 'includes', 'admin',
    ];

    /**
     * @param array $files     path => analyzer entry (added and override entries are used)
     * @param array $db        the result of Stock::compare, or []
     * @param array $templates custom template names
     * @param array $plugins   installed plugin name => [versions], stock plugins left out
     * @param array $releaseDirs every folder of the release, as path => true
     */
    public static function group(array $files, array $db, array $templates, array $plugins = [], array $releaseDirs = []): array
    {
        $features = [];
        $vendors = [];
        foreach (array_keys($plugins) as $name) {
            $first = explode('_', self::clean((string)$name, false, false) ?? '')[0];
            $vendors[$first] = ($vendors[$first] ?? 0) + 1;
        }
        foreach ($plugins as $name => $versions) {
            $stem = self::clean((string)$name, false, false) ?? strtolower((string)$name);
            $parts = explode('_', $stem);
            $aliases = [$stem];
            if (count($parts) > 1 && ($vendors[$parts[0]] ?? 0) >= 3) {
                $core = implode('_', array_slice($parts, 1));
                if (strlen($core) >= 3 && !in_array($core, self::GENERIC, true)) {
                    $aliases[] = $core;
                }
            }
            $heads = [];
            if (count($parts) > 1 && ($vendors[$parts[0]] ?? 0) >= 3) {
                $heads[] = $parts[0] . '_' . $parts[1];
                if (count($parts) >= 3) {
                    $heads[] = $parts[0] . '_' . implode('', array_map(static fn(string $p): string => $p[0], array_slice($parts, 1)));
                }
                $heads[] = $parts[0] . implode('', array_map(static fn(string $p): string => $p[0], array_slice($parts, 1)));
            }
            $features['plugin:' . $stem] = [
                'id' => 'plugin_' . $stem, 'stem' => $stem, 'name' => (string)$name, 'files' => [], 'kinds' => ['plugin'],
                'plugin' => 'zc_plugins/' . $name . '/' . (end($versions) ?: ''), 'source' => 'plugin',
                'aliases' => $aliases, 'initials' => count($parts) >= 3 ? implode('', array_map(static fn(string $p): string => $p[0], $parts)) : '',
                'heads' => $heads,
            ];
        }

        $stems = [];
        $folders = [];
        $loose = [];
        $stockStems = self::stockStems($releaseDirs);
        foreach ($files as $path => $entry) {
            if (!in_array($entry['class'], ['added', 'override'], true)) {
                continue;
            }
            $folder = self::newFolder($path, $releaseDirs, $templates);
            if ($folder !== null) {
                $folders[$folder][] = $path;
                continue;
            }
            $stem = self::stemOf($path, $templates);
            if ($stem === null) {
                $loose[] = $path;
            } else {
                $stems[$stem][] = $path;
            }
        }

        $known = [];
        foreach (array_keys($stems) as $stem) {
            $known[(string)$stem] = true;
        }
        foreach (array_keys($plugins) as $name) {
            $known[self::clean((string)$name, false, false) ?? ''] = true;
        }
        $folders = self::descend($folders, $known);
        foreach ($folders as $folder => $paths) {
            $base = basename($folder);
            if (self::clean($base, true, false) === null && dirname($folder) !== '.') {
                $base = basename(dirname($folder)) . ' ' . $base;
            }
            $stem = self::clean($base, false, false) ?? strtolower($base);
            $key = 'folder:' . $folder;
            if (str_starts_with($folder, 'includes/modules/pages/') && isset($stems[$stem])) {
                $paths = array_merge($paths, $stems[$stem]);
                unset($stems[$stem]);
            }
            $features[$key] = [
                'id' => self::id($stem), 'stem' => $stem, 'name' => self::title($base), 'files' => $paths,
                'kinds' => array_values(array_unique(array_map(self::kindOf(...), $paths))), 'folder' => $folder . '/', 'source' => 'folder',
            ];
        }

        foreach (self::mergeStems($stems) as $stem => $paths) {
            $kinds = array_values(array_unique(array_map(self::kindOf(...), $paths)));
            $strong = count($paths) >= 2 || array_intersect($kinds, ['page', 'payment', 'shipping', 'order_total', 'admin', 'observer', 'sidebox']) !== [];
            if (!$strong) {
                array_push($loose, ...$paths);
                continue;
            }
            $merged = false;
            foreach ($features as $key => $existing) {
                if (($existing['source'] ?? '') !== 'stem' && $existing['stem'] === $stem) {
                    $features[$key]['files'] = array_merge($features[$key]['files'], $paths);
                    $features[$key]['kinds'] = array_values(array_unique(array_merge($features[$key]['kinds'], $kinds)));
                    $merged = true;
                    break;
                }
            }
            if (!$merged) {
                $features['stem:' . $stem] = [
                    'id' => self::id($stem), 'stem' => $stem, 'name' => self::title($stem), 'files' => $paths, 'kinds' => $kinds,
                    'source' => 'stem', 'additions' => isset($stockStems[$stem]),
                ];
            }
        }

        $features = self::mergeRelated($features);

        foreach ($templates as $template) {
            $mine = array_values(array_filter($loose, static fn(string $p): bool => in_array($template, explode('/', $p), true)));
            if ($mine !== []) {
                $features['template:' . $template] = [
                    'id' => 'template_' . $template, 'stem' => 'template_' . $template, 'name' => 'Template: ' . $template,
                    'files' => $mine, 'kinds' => ['template'], 'source' => 'template',
                ];
                $loose = array_values(array_diff($loose, $mine));
            }
        }

        $unclaimed = $db;
        if ($db !== []) {
            self::attachDatabase($features, $unclaimed, $stockStems);
        }

        $byFolder = [];
        foreach ($loose as $path) {
            $folder = dirname($path);
            $byFolder[$folder === '.' ? '(store root)' : $folder][] = $path;
        }
        ksort($byFolder, SORT_STRING);

        $ids = [];
        foreach ($features as &$feature) {
            unset($feature['aliases'], $feature['initials'], $feature['heads']);
            sort($feature['files'], SORT_STRING);
            $newest = 0;
            $anyNewest = 0;
            $encoded = 0;
            foreach ($feature['files'] as $path) {
                $time = (int)($files[$path]['mtime'] ?? 0);
                $anyNewest = max($anyNewest, $time);
                if (preg_match('~\.(?:php\d?|phtml|inc|js|mjs|css|scss|less|html?|tpl|sql)$~i', $path) === 1) {
                    $newest = max($newest, $time);
                }
                if (!empty($files[$path]['encoded'])) {
                    $encoded++;
                }
            }
            $newest = $newest > 0 ? $newest : $anyNewest;
            if ($encoded > 0) {
                $feature['encoded'] = $encoded;
            }
            if ($newest > 0) {
                $feature['changed'] = gmdate('Y-m-d', $newest);
            }
            $feature['type'] = self::typeOf($feature);
            $base = $feature['id'];
            for ($n = 2; isset($ids[$feature['id']]); $n++) {
                $feature['id'] = $base . '_' . $n;
            }
            $ids[$feature['id']] = true;
        }
        unset($feature);
        $list = array_values($features);
        usort($list, static fn(array $a, array $b): int => [self::rank($b), $a['name']] <=> [self::rank($a), $b['name']]);

        return ['features' => $list, 'loose' => $byFolder, 'unclaimed' => $unclaimed];
    }

    private static function rank(array $feature): int
    {
        return count($feature['files']) + 2 * count($feature['tables'] ?? []) + count($feature['settings'] ?? []) + (($feature['source'] ?? '') === 'plugin' ? 5 : 0);
    }

    /**
     * The topmost folder of a path that the release does not have, unless it is a template's own folder.
     */
    private static function newFolder(string $path, array $releaseDirs, array $templates): ?string
    {
        if ($releaseDirs === []) {
            return null;
        }
        $parts = explode('/', $path);
        array_pop($parts);
        $prefix = '';
        foreach ($parts as $part) {
            $prefix = $prefix === '' ? $part : $prefix . '/' . $part;
            if (isset($releaseDirs[$prefix])) {
                continue;
            }
            if (in_array($part, $templates, true) || in_array(strtolower($part), self::KIND_FOLDERS, true) || str_starts_with($part, '~')) {
                return null;
            }
            return $prefix;
        }
        return null;
    }

    /**
     * A new folder holding nothing but one folder is named after the folder inside (var/shopsync is shopsync).
     * A new folder with no files of its own whose inside folders are mostly named after features found elsewhere
     * in the store is a container: each inside folder stands alone (installers/acme and installers/shopsync go to
     * acme and shopsync).
     */
    private static function descend(array $folders, array $known = []): array
    {
        $out = [];
        $queue = $folders;
        $guard = 0;
        while ($queue !== [] && $guard++ < 10000) {
            $folder = (string)array_key_first($queue);
            $paths = $queue[$folder];
            unset($queue[$folder]);
            if (substr_count($folder, '/') > 6) {
                $out[$folder] = array_merge($out[$folder] ?? [], $paths);
                continue;
            }
            $children = [];
            $direct = [];
            foreach ($paths as $p) {
                $rest = substr($p, strlen($folder) + 1);
                $slash = strpos($rest, '/');
                if ($slash === false) {
                    $direct[] = $p;
                } else {
                    $children[$folder . '/' . substr($rest, 0, $slash)][] = $p;
                }
            }
            $matching = array_filter(array_keys($children), static fn(string $c): bool => isset($known[self::clean(basename($c), false, false) ?? ''])
                || isset($known[self::clean(basename($c)) ?? '']));
            $container = $direct === [] && count($children) >= 2 && count($matching) * 2 >= count($children);
            $ownFiles = $direct !== [] && strlen(basename($folder)) <= 3;
            if ($children === [] || $ownFiles || (self::clean(basename($folder)) !== null && !$container)) {
                $out[$folder] = array_merge($out[$folder] ?? [], $paths);
                continue;
            }
            foreach ($children as $child => $list) {
                $queue[$child] = array_merge($queue[$child] ?? [], $list);
            }
            if ($direct !== []) {
                $out[$folder] = array_merge($out[$folder] ?? [], $direct);
            }
        }
        return $out;
    }

    /**
     * Folds features with the same stem together, and short stems into the one compound stem that holds them
     * (acme and shopsync into acme_shopsync). A short stem found in several compounds is left alone.
     */
    private static function mergeRelated(array $features): array
    {
        $eligible = static fn(array $f): bool => in_array($f['source'] ?? '', ['folder', 'stem'], true) && empty($f['additions']) && $f['files'] !== [];
        $byStem = [];
        foreach ($features as $key => $f) {
            if ($eligible($f)) {
                $byStem[(string)$f['stem']][] = $key;
            }
        }
        foreach ($byStem as $stem => $keys) {
            $first = array_shift($keys);
            foreach ($keys as $key) {
                $features[$first]['aliases'] = array_values(array_unique(array_merge($features[$first]['aliases'] ?? [$features[$first]['stem']], $features[$key]['aliases'] ?? [$features[$key]['stem']])));
                $features[$first]['files'] = array_merge($features[$first]['files'], $features[$key]['files']);
                $features[$first]['kinds'] = array_values(array_unique(array_merge($features[$first]['kinds'], $features[$key]['kinds'])));
                unset($features[$key]);
            }
            $byStem[$stem] = [$first];
        }
        $holders = [];
        foreach ($features as $key => $f) {
            if (!$eligible($f) || !str_contains((string)$f['stem'], '_')) {
                continue;
            }
            $tokens = explode('_', (string)$f['stem']);
            foreach (array_unique([$tokens[0], end($tokens)]) as $token) {
                if (strlen($token) >= 3 && !in_array($token, self::GENERIC, true) && isset($byStem[$token])) {
                    $holders[$token][] = $key;
                }
            }
        }
        foreach ($holders as $token => $into) {
            $into = array_values(array_unique($into));
            $from = $byStem[$token][0] ?? null;
            if (count($into) !== 1 || $from === null || !isset($features[$from], $features[$into[0]]) || $from === $into[0]) {
                continue;
            }
            $features[$into[0]]['aliases'] = array_values(array_unique(array_merge($features[$into[0]]['aliases'] ?? [$features[$into[0]]['stem']], $features[$from]['aliases'] ?? [$features[$from]['stem']])));
            $features[$into[0]]['files'] = array_merge($features[$into[0]]['files'], $features[$from]['files']);
            $features[$into[0]]['kinds'] = array_values(array_unique(array_merge($features[$into[0]]['kinds'], $features[$from]['kinds'])));
            unset($features[$from]);
        }
        return $features;
    }

    /**
     * Stems of things the release itself has: its page folders and its file names.
     */
    private static function stockStems(array $releaseDirs): array
    {
        $out = [];
        foreach (array_keys($releaseDirs) as $dir) {
            $stem = self::clean(basename((string)$dir), false);
            if ($stem !== null) {
                $out[$stem] = true;
            }
        }
        return $out;
    }

    public static function stemOf(string $path, array $templates): ?string
    {
        if (preg_match('~^includes/modules/pages/([^/]+)/~', $path, $m) === 1) {
            return self::clean($m[1]);
        }
        $name = basename($path);
        $name = (string)preg_replace('~(\.[A-Za-z0-9]{1,5})+$~', '', $name);
        return self::clean($name);
    }

    private static function clean(string $name, bool $dropGeneric = true, bool $strip = true): ?string
    {
        $s = strtolower((string)preg_replace(['~([a-z0-9])([A-Z])~', '~([A-Z]+)([A-Z][a-z])~'], ['$1_$2', '$1_$2'], $name));
        $s = trim((string)preg_replace('~[^a-z0-9]+~', '_', $s), '_');
        for ($round = 0; $strip && $round < 3; $round++) {
            foreach (self::PREFIXES as $prefix) {
                if (str_starts_with($s, $prefix) && strlen($s) > strlen($prefix) + 2) {
                    $s = substr($s, strlen($prefix));
                }
            }
            foreach (self::SUFFIXES as $suffix) {
                if (str_ends_with($s, $suffix) && strlen($s) > strlen($suffix) + 2) {
                    $s = substr($s, 0, -strlen($suffix));
                }
            }
        }
        $s = trim($s, '_');
        if ($s === '' || strlen($s) < 3 || preg_match('~^\d+$~', $s) === 1 || ($dropGeneric && in_array($s, self::GENERIC, true))) {
            return null;
        }
        return $s;
    }

    private static function id(string $stem): string
    {
        return trim((string)preg_replace('~[^a-z0-9_]+~', '_', strtolower($stem)), '_') ?: 'feature';
    }

    /**
     * Folds a stem into a shorter stem it starts or ends with (better_together_marketing into better_together).
     */
    private static function mergeStems(array $stems): array
    {
        $keys = array_keys($stems);
        usort($keys, static fn(string $a, string $b): int => strlen($a) <=> strlen($b));
        $out = [];
        foreach ($keys as $stem) {
            $target = $stem;
            $bare = (string)preg_replace('~_?\d+$~', '', $stem);
            if ($bare !== $stem && isset($out[$bare])) {
                $out[$bare] = array_merge($out[$bare], $stems[$stem]);
                continue;
            }
            foreach (array_keys($out) as $shorter) {
                if (strlen($shorter) >= 4 && (str_starts_with($stem, $shorter . '_') || str_ends_with($stem, '_' . $shorter))) {
                    $target = $shorter;
                    break;
                }
            }
            $out[$target] = array_merge($out[$target] ?? [], $stems[$stem]);
        }
        return $out;
    }

    public static function kindOf(string $path): string
    {
        return match (true) {
            str_starts_with($path, 'includes/modules/pages/') => 'page',
            str_contains($path, 'modules/payment/') => 'payment',
            str_contains($path, 'modules/shipping/') => 'shipping',
            str_contains($path, 'modules/order_total/') => 'order_total',
            str_contains($path, 'sideboxes/') => 'sidebox',
            str_contains($path, 'classes/observers/') || str_contains($path, 'auto_loaders/') => 'observer',
            str_starts_with($path, 'admin/') => 'admin',
            str_contains($path, '/languages/') => 'language',
            str_starts_with($path, 'includes/templates/') => 'template',
            default => 'code',
        };
    }

    private static function typeOf(array $feature): string
    {
        if (($feature['source'] ?? '') === 'plugin') {
            return 'plugin';
        }
        if ($feature['files'] === []) {
            return 'database';
        }
        if (($feature['source'] ?? '') === 'folder' && !str_starts_with((string)($feature['folder'] ?? ''), 'includes/') && !str_starts_with((string)($feature['folder'] ?? ''), 'admin/')) {
            return 'folder';
        }
        $kinds = $feature['kinds'];
        foreach (['payment', 'shipping', 'order_total', 'page', 'sidebox', 'observer'] as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }
        if (in_array('admin', $kinds, true) && count(array_diff($kinds, ['admin', 'language'])) === 0) {
            return 'admin_tool';
        }
        if (in_array('template', $kinds, true) && count(array_diff($kinds, ['template', 'language'])) === 0) {
            return 'template';
        }
        return 'mixed';
    }

    private static function title(string $stem): string
    {
        if (preg_match('~[A-Z]~', $stem) === 1 && !str_contains($stem, '_')) {
            return $stem;
        }
        return ucwords(str_replace(['_', '-'], ' ', $stem));
    }

    private static function squash(string $s): string
    {
        return (string)preg_replace('~[^a-z0-9]+~', '', strtolower($s));
    }

    private static function initialsOf(string $title): string
    {
        $words = preg_split('~[^A-Za-z0-9]+~', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, static fn(string $w): bool => preg_match('~^(i{1,3}|iv|v|\d+)$~i', $w) !== 1);
        return strtolower(implode('', array_map(static fn(string $w): string => $w[0], $words)));
    }

    private static function attachDatabase(array &$features, array &$db, array $stockStems): void
    {
        $segments = static function (string $name): string {
            $n = strtolower((string)preg_replace(['~([a-z0-9])([A-Z])~', '~([A-Z]+)([A-Z][a-z])~'], ['$1_$2', '$1_$2'], $name));
            return '_' . trim((string)preg_replace('~[^a-z0-9]+~', '_', $n), '_') . '_';
        };
        $specific = static fn(array $f): bool => ($f['source'] ?? '') === 'plugin'
            || (strlen((string)$f['stem']) >= 5 && empty($f['additions']) && !str_starts_with((string)$f['stem'], 'template_')
                && !in_array((string)$f['stem'], self::BROAD, true));
        $named = static function (string $name, array $f) use ($segments): bool {
            $seg = $segments($name);
            foreach ($f['aliases'] ?? [$f['stem']] as $alias) {
                if (strlen($alias) >= 3 && str_contains($seg, '_' . $alias . '_')) {
                    return true;
                }
                $flat = self::squash($alias);
                if (strlen($flat) >= 6 && str_contains(self::squash($name), $flat)) {
                    return true;
                }
            }
            $initials = (string)($f['initials'] ?? '');
            return strlen($initials) >= 3 && str_starts_with(ltrim($seg, '_'), $initials . '_');
        };

        // Settings groups by title: the strongest link, a group named after the feature.
        foreach ($features as $key => &$feature) {
            if (!$specific($feature)) {
                $flat = self::squash((string)$feature['stem']);
                if (strlen($flat) >= 3 && empty($feature['additions']) && ($feature['source'] ?? '') !== 'template') {
                    foreach ($db['groups'] ?? [] as $id => $title) {
                        if (self::initialsOf((string)$title) === $flat) {
                            $feature['groups'][] = $title;
                            unset($db['groups'][$id]);
                        }
                    }
                }
                continue;
            }
            $wants = array_map(self::squash(...), array_merge($feature['aliases'] ?? [$feature['stem']], [(string)$feature['name']]));
            foreach ($db['groups'] ?? [] as $id => $title) {
                $t = self::squash((string)$title);
                $hit = in_array($t, $wants, true) || in_array(self::initialsOf((string)$title), $wants, true);
                foreach ($wants as $want) {
                    if (!$hit && strlen($want) >= 6 && (str_starts_with($t, $want) || str_ends_with($want, $t) && strlen($t) >= 8)) {
                        $hit = true;
                    }
                }
                if ($hit) {
                    $feature['groups'][] = $title;
                    unset($db['groups'][$id]);
                }
            }
        }
        unset($feature);

        foreach ($features as $key => &$feature) {
            $groups = $feature['groups'] ?? [];
            $useName = $specific($feature);
            foreach ($db['settings'] ?? [] as $setting => $info) {
                if (in_array($info['group'], $groups, true) || ($useName && $named($setting, $feature))) {
                    $feature['settings'][] = $setting;
                    unset($db['settings'][$setting]);
                }
            }
            if (!$useName) {
                continue;
            }
            foreach ($db['tables'] ?? [] as $table => $cols) {
                if ($named($table, $feature)) {
                    $feature['tables'][] = $table;
                    unset($db['tables'][$table]);
                }
            }
            foreach ($db['admin_pages'] ?? [] as $page => $info) {
                if ($named($page . ' ' . ($info['main_page'] ?? ''), $feature)) {
                    $feature['admin_pages'][] = $page;
                    unset($db['admin_pages'][$page]);
                }
            }
        }
        unset($feature);

        // Tables named with a vendor prefix and a shortened plugin name (abc_seo_*, abc_sbm_*): longest match wins.
        foreach ($db['tables'] ?? [] as $table => $cols) {
            $best = null;
            $bestLen = 0;
            foreach ($features as $key => $feature) {
                foreach ($feature['heads'] ?? [] as $head) {
                    if (strlen($head) > $bestLen && (str_starts_with($table, $head . '_') || $table === $head)) {
                        $best = $key;
                        $bestLen = strlen($head);
                    }
                }
            }
            if ($best !== null) {
                $features[$best]['tables'][] = $table;
                unset($db['tables'][$table]);
            }
        }

        foreach ($db['groups'] ?? [] as $id => $title) {
            $stem = self::clean((string)$title, false) ?? ('group_' . $id);
            $settings = [];
            foreach ($db['settings'] ?? [] as $key => $info) {
                if ($info['group'] === $title) {
                    $settings[] = $key;
                    unset($db['settings'][$key]);
                }
            }
            $features['group:' . $id] = [
                'id' => self::id($stem), 'stem' => $stem, 'name' => (string)$title, 'files' => [], 'kinds' => ['database'],
                'groups' => [$title], 'settings' => $settings, 'source' => 'group',
            ];
            unset($db['groups'][$id]);
        }
    }
}
