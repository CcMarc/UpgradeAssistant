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
 * Start up, the working folder, the one-browser lock and small helpers.
 */
final class App
{
    public const LIFETIME = 86400;
    private const COOKIE = 'ua_key';

    private static ?string $data = null;
    private static array $text = [];

    public static function boot(): void
    {
        spl_autoload_register(static function (string $class): void {
            if (str_starts_with($class, __NAMESPACE__ . '\\')) {
                $file = UA_DIR . '/lib/' . substr($class, strlen(__NAMESPACE__) + 1) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });
        self::$text = require UA_DIR . '/lang/en.php';
        ini_set('display_errors', '0');
        session_name('ua_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => self::basePath(), 'httponly' => true, 'samesite' => 'Strict', 'secure' => self::https()]);
    }

    public static function t(string $key, string|int ...$args): string
    {
        $text = self::$text[$key] ?? $key;
        return $args === [] ? $text : vsprintf($text, $args);
    }

    public static function text(): array
    {
        return self::$text;
    }

    public static function https(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    public static function basePath(): string
    {
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        return $dir . '/';
    }

    /**
     * The working folder: beside the web root when the server allows it, otherwise inside this folder behind a deny file.
     */
    public static function data(): ?string
    {
        if (self::$data !== null) {
            return self::$data;
        }
        $id = substr(hash('sha256', UA_DIR), 0, 12);
        $docroot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        $candidates = [];
        if ($docroot !== '' && str_starts_with(str_replace('\\', '/', UA_DIR), $docroot . '/')) {
            $candidates[] = dirname($docroot) . '/upgrade_assistant_data_' . $id;
        }
        $inside = glob(UA_DIR . '/data_*', GLOB_ONLYDIR) ?: [];
        $candidates[] = $inside[0] ?? UA_DIR . '/data_' . bin2hex(random_bytes(16));
        foreach ($candidates as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            if (is_dir($dir) && is_writable($dir)) {
                if (str_starts_with($dir, UA_DIR . '/')) {
                    self::guard($dir);
                }
                foreach (['uploads', 'work'] as $sub) {
                    if (!is_dir($dir . '/' . $sub)) {
                        @mkdir($dir . '/' . $sub, 0700);
                    }
                }
                return self::$data = $dir;
            }
        }
        return null;
    }

    private static function guard(string $dir): void
    {
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
    }

    /**
     * '' when this browser may use the assistant, or the text key of why not.
     */
    public static function claim(): string
    {
        $data = self::data();
        if ($data === null) {
            return '';
        }
        $file = $data . '/lock.json';
        $lock = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $cookie = (string)($_COOKIE[self::COOKIE] ?? '');
        if (!is_array($lock)) {
            $key = bin2hex(random_bytes(24));
            file_put_contents($file, json_encode(['hash' => hash('sha256', $key), 'created' => time()]), LOCK_EX);
            setcookie(self::COOKIE, $key, ['expires' => time() + self::LIFETIME, 'path' => self::basePath(), 'httponly' => true, 'samesite' => 'Strict', 'secure' => self::https()]);
            return '';
        }
        if (time() - (int)($lock['created'] ?? 0) > self::LIFETIME) {
            return 'error.expired';
        }
        if ($cookie === '' || !hash_equals((string)$lock['hash'], hash('sha256', $cookie))) {
            return 'error.locked';
        }
        return '';
    }

    public static function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function fail(string $key, array $extra = [], int $status = 400): never
    {
        self::json(['ok' => false, 'error' => self::t($key, ...($extra['args'] ?? [])), 'code' => $key] + $extra, $status);
    }

    public static function checks(): array
    {
        $out = [];
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $out[] = ['key' => 'php', 'ok' => $phpOk, 'need' => true, 'label' => self::t($phpOk ? 'check.php' : 'check.php_old', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)];
        $out[] = ['key' => 'zip', 'ok' => class_exists(\ZipArchive::class), 'need' => true, 'label' => self::t('check.zip')];
        $out[] = ['key' => 'data', 'ok' => self::data() !== null, 'need' => true, 'label' => self::t(self::data() !== null ? 'check.data' : 'check.data_missing')];
        $out[] = ['key' => 'mysqli', 'ok' => extension_loaded('mysqli'), 'need' => false, 'label' => self::t('check.mysqli')];
        $ftp = function_exists('ftp_connect');
        $out[] = ['key' => 'ftp', 'ok' => $ftp, 'need' => false, 'label' => self::t($ftp ? 'check.ftp' : 'check.ftp_missing')];
        $dl = Fetch::available();
        $out[] = ['key' => 'download', 'ok' => $dl, 'need' => false, 'label' => self::t($dl ? 'check.download' : 'check.download_missing')];
        return $out;
    }

    public static function uploadLimit(): int
    {
        $limits = [];
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $v = self::bytes((string)ini_get($key));
            if ($v > 0) {
                $limits[] = $v;
            }
        }
        return $limits === [] ? 8 * 1024 * 1024 : min($limits);
    }

    public static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '') {
            return 0;
        }
        $n = (float)$v;
        return (int)match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    public static function size(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        return max(1, (int)round($bytes / 1024)) . ' KB';
    }
}
