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
 * A folder on this server. Symbolic links are not followed and configure files are never read.
 */
final class FolderSource implements Source
{
    public const MAX_FILES = 200000;

    private const SKIP_ANYWHERE = [
        '.git', '.svn', '.hg', 'node_modules', '.trash', '.cpanel', '.cagefs', '.softaculous', 'access-logs', 'awstats', 'bmz_cache',
    ];

    private const SKIP_AT_ROOT = [
        'images', 'cache', 'logs', 'pub', 'media', 'download', 'backups', 'backup', 'sessions', 'tmp', 'temp',
        'error_logs', 'cgi-bin', '.well-known', 'stats', 'mail', 'etc', 'ssl', 'zc_install', 'docs',
    ];

    private string $root;
    private ?array $files = null;
    private array $mtimes = [];

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/') . '/';
    }

    public function root(): string
    {
        return $this->root;
    }

    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        $found = [];
        $stack = [''];
        while ($stack !== [] && count($found) < self::MAX_FILES) {
            $rel = array_pop($stack);
            $abs = $this->root . $rel;
            $names = @scandir($abs);
            if (!is_array($names)) {
                continue;
            }
            $isRoot = $rel === '' || (in_array('includes', $names, true) && in_array('index.php', $names, true));
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $abs . $name;
                if (is_link($path)) {
                    continue;
                }
                if (is_dir($path)) {
                    $lower = strtolower($name);
                    if (in_array($lower, self::SKIP_ANYWHERE, true) || ($isRoot && in_array($lower, self::SKIP_AT_ROOT, true))) {
                        continue;
                    }
                    $stack[] = $rel . $name . '/';
                } elseif (is_file($path)) {
                    $found[$rel . $name] = (int)@filesize($path);
                    $this->mtimes[$rel . $name] = (int)@filemtime($path);
                }
            }
        }
        ksort($found, SORT_STRING);
        return $this->files = $found;
    }

    public function read(string $path, int $maxBytes = self::MAX_FILE_BYTES): ?string
    {
        $file = $this->safe($path);
        if ($file === null) {
            return null;
        }
        $size = @filesize($file);
        if ($size === false || $size > $maxBytes) {
            return null;
        }
        $data = @file_get_contents($file);
        return is_string($data) ? $data : null;
    }

    public function hash(string $path): ?string
    {
        $file = $this->safe($path);
        if ($file === null) {
            return null;
        }
        $hash = @hash_file('sha1', $file);
        return is_string($hash) ? $hash : null;
    }

    public function mtime(string $path): int
    {
        $this->files();
        return $this->mtimes[$path] ?? 0;
    }

    private function safe(string $path): ?string
    {
        if (Paths::clean($path) === null || Paths::isCredential($path)) {
            return null;
        }
        $file = $this->root . $path;
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            return null;
        }
        return $file;
    }
}
