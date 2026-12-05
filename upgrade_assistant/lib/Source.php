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
 * A tree of files, read without unpacking or running anything.
 */
interface Source
{
    public const MAX_FILE_BYTES = 16 * 1024 * 1024;

    /**
     * Every file as relative path => size in bytes.
     */
    public function files(): array;

    public function read(string $path, int $maxBytes = self::MAX_FILE_BYTES): ?string;

    public function hash(string $path): ?string;

    /**
     * Last change time as a Unix time, or 0 when unknown.
     */
    public function mtime(string $path): int;
}
