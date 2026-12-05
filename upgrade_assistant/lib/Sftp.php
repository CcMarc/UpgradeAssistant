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

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP as SshFiles;

if (!defined('UA_RUN')) {
    http_response_code(404);
    exit;
}

/**
 * The old store over SFTP, with a password or a key file. When the server allows commands, the helper
 * runs there directly instead of over the web.
 */
final class Sftp extends Remote
{
    private SshFiles $sftp;
    private ?bool $canExec = null;
    private array $login = [];

    private function __construct(SshFiles $sftp, string $host)
    {
        $this->sftp = $sftp;
        $this->host = $host;
    }

    public static function connect(string $host, int $port, string $user, string $pass, string $key = ''): self|string
    {
        $host = self::cleanHost($host);
        if ($host === '') {
            return 'error.ftp_connect';
        }
        self::load();
        try {
            $credential = $pass;
            if ($key !== '') {
                try {
                    $credential = PublicKeyLoader::load($key, $pass !== '' ? $pass : false);
                } catch (\Throwable) {
                    return 'error.key';
                }
            }
            $sftp = new SshFiles($host, $port > 0 && $port < 65536 ? $port : 22, 15);
            if (!$sftp->login($user, $credential)) {
                return $sftp->isConnected() ? 'error.ftp_login' : 'error.ftp_connect';
            }
        } catch (\Throwable) {
            return 'error.ftp_connect';
        }
        $sftp->setTimeout(60);
        $self = new self($sftp, $host);
        $self->login = [$host, $port, $user, $pass, $key];
        return $self;
    }

    private static function load(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        spl_autoload_register(static function (string $class): void {
            foreach (['phpseclib3\\' => '/vendor/phpseclib/', 'ParagonIE\\ConstantTime\\' => '/vendor/constant_time_encoding/'] as $ns => $dir) {
                if (str_starts_with($class, $ns)) {
                    $file = UA_DIR . $dir . str_replace('\\', '/', substr($class, strlen($ns))) . '.php';
                    if (is_file($file)) {
                        require $file;
                    }
                }
            }
        });
    }

    public function close(): void
    {
        $this->sftp->disconnect();
    }

    public function size(string $path): int
    {
        $stat = @$this->sftp->stat($path);
        return (is_array($stat) && ($stat['type'] ?? 0) === 1) ? (int)($stat['size'] ?? 0) : -1;
    }

    public function get(string $path, int $max = Source::MAX_FILE_BYTES): ?string
    {
        $size = $this->size($path);
        if ($size < 0 || $size > $max) {
            return null;
        }
        $data = @$this->sftp->get($path);
        return is_string($data) ? $data : null;
    }

    public function put(string $path, string $data): bool
    {
        return (bool)@$this->sftp->put($path, $data);
    }

    public function delete(string $path): bool
    {
        return (bool)@$this->sftp->delete($path, false);
    }

    public function listing(string $dir): array
    {
        $dirs = [];
        $files = [];
        $mtimes = [];
        $items = @$this->sftp->rawlist($dir === '' ? '.' : rtrim($dir, '/'));
        foreach (is_array($items) ? $items : [] as $name => $item) {
            $name = (string)$name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            $type = (int)($item['type'] ?? 0);
            if ($type === 2) {
                $dirs[] = $name;
            } elseif ($type === 1) {
                $files[$name] = (int)($item['size'] ?? 0);
                $mtimes[$name] = (int)($item['mtime'] ?? 0);
            }
        }
        return ['dirs' => $dirs, 'files' => $files, 'mtimes' => $mtimes];
    }

    public function exec(string $command, ?string $saveTo = null): ?string
    {
        if ($this->canExec === false) {
            return null;
        }
        try {
            $this->sftp->setTimeout(900);
            if ($saveTo !== null) {
                $out = fopen($saveTo, 'wb');
                $this->sftp->exec($command, static function (string $chunk) use ($out): void {
                    fwrite($out, $chunk);
                });
                fclose($out);
                $result = '';
            } else {
                $result = $this->sftp->exec($command);
            }
            $this->sftp->setTimeout(60);
            $this->canExec = true;
            return is_string($result) ? $result : null;
        } catch (\Throwable) {
            $this->canExec = false;
            $this->reconnect();
            return null;
        }
    }

    /**
     * A refused command can leave the connection unusable, so it is opened again.
     */
    private function reconnect(): void
    {
        try {
            $this->sftp->disconnect();
        } catch (\Throwable) {
        }
        $fresh = self::connect(...$this->login);
        if ($fresh instanceof self) {
            $this->sftp = $fresh->sftp;
        }
    }

    /**
     * The absolute path of a folder, for running a command in it.
     */
    public function absolute(string $dir): string
    {
        $real = @$this->sftp->realpath($dir === '' ? '.' : rtrim($dir, '/'));
        return is_string($real) ? rtrim($real, '/') . '/' : $dir;
    }
}
