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
 * The old store over FTP, with TLS when the server offers it.
 */
final class Ftp extends Remote
{
    /** @var \FTP\Connection */
    private $conn;

    private function __construct($conn, string $host)
    {
        $this->conn = $conn;
        $this->host = $host;
    }

    public static function connect(string $host, int $port, string $user, string $pass): self|string
    {
        $host = self::cleanHost($host);
        if ($host === '' || !function_exists('ftp_connect')) {
            return 'error.ftp_connect';
        }
        $port = $port > 0 && $port < 65536 ? $port : 21;
        $conn = function_exists('ftp_ssl_connect') ? @ftp_ssl_connect($host, $port, 15) : false;
        if ($conn !== false && !@ftp_login($conn, $user, $pass)) {
            @ftp_close($conn);
            $conn = false;
        }
        if ($conn === false) {
            $conn = @ftp_connect($host, $port, 15);
            if ($conn === false) {
                return 'error.ftp_connect';
            }
            if (!@ftp_login($conn, $user, $pass)) {
                @ftp_close($conn);
                return 'error.ftp_login';
            }
        }
        @ftp_pasv($conn, true);
        @ftp_set_option($conn, FTP_TIMEOUT_SEC, 30);
        return new self($conn, $host);
    }

    public function close(): void
    {
        @ftp_close($this->conn);
    }

    public function size(string $path): int
    {
        return (int)@ftp_size($this->conn, $path);
    }

    public function get(string $path, int $max = Source::MAX_FILE_BYTES): ?string
    {
        $size = $this->size($path);
        if ($size > $max) {
            return null;
        }
        $h = fopen('php://temp', 'w+b');
        if (!@ftp_fget($this->conn, $h, $path, FTP_BINARY)) {
            fclose($h);
            return null;
        }
        rewind($h);
        $data = stream_get_contents($h, $max + 1);
        fclose($h);
        return (is_string($data) && strlen($data) <= $max) ? $data : null;
    }

    public function put(string $path, string $data): bool
    {
        $h = fopen('php://temp', 'w+b');
        fwrite($h, $data);
        rewind($h);
        $ok = @ftp_fput($this->conn, $path, $h, FTP_BINARY);
        fclose($h);
        return $ok;
    }

    public function delete(string $path): bool
    {
        return @ftp_delete($this->conn, $path);
    }

    public function listing(string $dir): array
    {
        $dirs = [];
        $files = [];
        $mtimes = [];
        $items = function_exists('ftp_mlsd') ? @ftp_mlsd($this->conn, $dir === '' ? '.' : rtrim($dir, '/')) : false;
        if (is_array($items)) {
            foreach ($items as $item) {
                $name = (string)($item['name'] ?? '');
                $type = strtolower((string)($item['type'] ?? ''));
                if ($name === '' || $name === '.' || $name === '..' || $type === 'cdir' || $type === 'pdir') {
                    continue;
                }
                if ($type === 'dir') {
                    $dirs[] = $name;
                } elseif ($type === 'file') {
                    $files[$name] = (int)($item['size'] ?? 0);
                    $modify = (string)($item['modify'] ?? '');
                    if (preg_match('~^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})~', $modify, $m) === 1) {
                        $mtimes[$name] = (int)gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
                    }
                }
            }
            return ['dirs' => $dirs, 'files' => $files, 'mtimes' => $mtimes];
        }
        $raw = @ftp_rawlist($this->conn, $dir === '' ? '.' : rtrim($dir, '/'));
        foreach (is_array($raw) ? $raw : [] as $line) {
            if (preg_match('~^([dl\-])[rwxsStT\-]{9}\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\w{3}\s+\d+\s+[\d:]+\s+(.+)$~', $line, $m) !== 1) {
                continue;
            }
            $name = $m[3];
            if ($name === '.' || $name === '..' || $m[1] === 'l') {
                continue;
            }
            if ($m[1] === 'd') {
                $dirs[] = $name;
            } else {
                $files[$name] = (int)$m[2];
            }
        }
        return ['dirs' => $dirs, 'files' => $files];
    }
}
