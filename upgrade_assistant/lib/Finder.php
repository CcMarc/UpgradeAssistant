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
 * Looks for Zen Cart stores in the hosting account this assistant runs in.
 */
final class Finder
{
    private const MAX_DEPTH = 4;
    private const MAX_DIRS = 4000;
    private const SKIP = [
        'images', 'cache', 'logs', 'pub', 'media', 'download', 'includes', 'admin', 'editors', 'email', 'extras', 'zc_install', 'docs',
        'node_modules', 'vendor', '.git', '.svn', 'mail', 'etc', 'ssl', 'tmp', '.trash', '.cpanel', '.cagefs', 'access-logs', 'awstats',
        'cgi-bin', '.well-known', 'backups', 'upgrade_assistant_data',
    ];

    public static function nearby(): array
    {
        $docroot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        $bases = array_values(array_unique(array_filter([$docroot !== '' ? dirname($docroot) : '', $docroot, dirname(UA_DIR, 2)])));
        $found = [];
        $seen = 0;
        foreach ($bases as $base) {
            if (!@is_dir($base) || !@is_readable($base)) {
                continue;
            }
            $stack = [[$base, 0]];
            while ($stack !== [] && $seen < self::MAX_DIRS) {
                [$dir, $depth] = array_pop($stack);
                $seen++;
                $names = @scandir($dir);
                if (!is_array($names)) {
                    continue;
                }
                if (in_array('includes', $names, true) && is_file($dir . '/includes/version.php') && is_file($dir . '/includes/database_tables.php')) {
                    $real = (string)realpath($dir);
                    if ($real !== '' && !isset($found[$real]) && !str_starts_with(UA_DIR, $real . '/upgrade_assistant')) {
                        $text = (string)@file_get_contents($dir . '/includes/version.php', false, null, 0, 65536);
                        $major = Tree::define($text, 'PROJECT_VERSION_MAJOR');
                        $minor = Tree::define($text, 'PROJECT_VERSION_MINOR');
                        if ($major !== null && $minor !== null) {
                            $found[$real] = ['path' => $real, 'version' => $major . '.' . $minor];
                        }
                    }
                }
                if ($depth >= self::MAX_DEPTH) {
                    continue;
                }
                foreach ($names as $name) {
                    if ($name === '.' || $name === '..' || in_array(strtolower($name), self::SKIP, true)) {
                        continue;
                    }
                    $path = $dir . '/' . $name;
                    if (!is_link($path) && @is_dir($path)) {
                        $stack[] = [$path, $depth + 1];
                    }
                }
            }
        }
        $real = realpath(UA_DIR);
        return array_values(array_filter($found, static fn(array $f): bool => $real === false || !str_starts_with($real, $f['path'] . '/zc_install')));
    }
}
