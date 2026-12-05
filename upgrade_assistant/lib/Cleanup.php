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
 * Removes the working folder, the session and the assistant itself.
 */
final class Cleanup
{
    public static function run(): array
    {
        Vault::clear();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $left = [];
        $data = App::data();
        if ($data !== null && !self::remove($data)) {
            $left[] = $data;
        }
        if (!self::remove(UA_DIR)) {
            $left[] = UA_DIR;
        }
        return ['removed' => $left === [], 'left' => $left];
    }

    private static function remove(string $dir): bool
    {
        if (!is_dir($dir) || is_link($dir)) {
            return !file_exists($dir);
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        return @rmdir($dir);
    }
}
