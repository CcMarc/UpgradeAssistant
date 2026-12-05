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
 * A zip read in place. Entries that are links, encrypted, absolute or climb out are left out.
 */
final class ZipSource implements Source
{
    public const MAX_ENTRIES = 300000;

    private string $file;
    private ?\ZipArchive $zip = null;
    private ?array $files = null;
    private array $index = [];
    private array $mtimes = [];
    private string $error = '';

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    public function error(): string
    {
        $this->open();
        return $this->error;
    }

    private function open(): ?\ZipArchive
    {
        if ($this->zip !== null || $this->error !== '') {
            return $this->zip;
        }
        if (!class_exists(\ZipArchive::class)) {
            $this->error = 'zip_extension';
            return null;
        }
        $zip = new \ZipArchive();
        if (!is_file($this->file) || $zip->open($this->file, \ZipArchive::RDONLY) !== true) {
            $this->error = 'not_a_zip';
            return null;
        }
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            $zip->close();
            $this->error = 'entry_count';
            return null;
        }
        return $this->zip = $zip;
    }

    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        $zip = $this->open();
        $found = [];
        if ($zip !== null) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i, \ZipArchive::FL_UNCHANGED);
                if ($stat === false) {
                    continue;
                }
                $name = str_replace('\\', '/', (string)$stat['name']);
                if (str_ends_with($name, '/') || !empty($stat['encryption_method'])) {
                    continue;
                }
                $name = ltrim(preg_replace('~^\./~', '', $name) ?? $name, '/');
                if (Paths::clean($name) === null || $this->isLink($zip, $i)) {
                    continue;
                }
                $found[$name] = (int)$stat['size'];
                $this->mtimes[$name] = (int)($stat['mtime'] ?? 0);
                $this->index[$name] = $i;
            }
        }
        ksort($found, SORT_STRING);
        return $this->files = $found;
    }

    private function isLink(\ZipArchive $zip, int $i): bool
    {
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr, \ZipArchive::FL_UNCHANGED) && $opsys === \ZipArchive::OPSYS_UNIX) {
            $type = ($attr >> 16) & 0170000;
            return $type !== 0 && $type !== 0100000;
        }
        return false;
    }

    public function read(string $path, int $maxBytes = self::MAX_FILE_BYTES): ?string
    {
        $stream = $this->stream($path);
        if ($stream === null) {
            return null;
        }
        $data = '';
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                break;
            }
            $data .= $chunk;
            if (strlen($data) > $maxBytes) {
                fclose($stream);
                return null;
            }
        }
        fclose($stream);
        return $data;
    }

    public function hash(string $path): ?string
    {
        $stream = $this->stream($path);
        if ($stream === null) {
            return null;
        }
        $ctx = hash_init('sha1');
        hash_update_stream($ctx, $stream);
        fclose($stream);
        return hash_final($ctx);
    }

    /**
     * @return resource|null
     */
    private function stream(string $path)
    {
        if (Paths::isCredential($path)) {
            return null;
        }
        $this->files();
        if (!isset($this->index[$path]) || $this->zip === null) {
            return null;
        }
        $stream = $this->zip->getStreamIndex($this->index[$path], \ZipArchive::FL_UNCHANGED);
        return $stream === false ? null : $stream;
    }

    public function mtime(string $path): int
    {
        $this->files();
        return $this->mtimes[$path] ?? 0;
    }

    public function close(): void
    {
        $this->zip?->close();
        $this->zip = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
