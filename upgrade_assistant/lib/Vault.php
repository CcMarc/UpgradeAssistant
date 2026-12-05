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
 * Keeps the FTP login encrypted in the session. The key lives only in the browser's cookie,
 * so the session file on the server holds nothing readable.
 */
final class Vault
{
    private const COOKIE = 'ua_vault';

    public static function put(array $login): void
    {
        $key = random_bytes(32);
        $plain = json_encode($login);
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $_SESSION['vault'] = 's:' . base64_encode($nonce . sodium_crypto_secretbox((string)$plain, $nonce, $key));
        } else {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = (string)openssl_encrypt((string)$plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            $_SESSION['vault'] = 'o:' . base64_encode($iv . $tag . $cipher);
        }
        setcookie(self::COOKIE, base64_encode($key), ['expires' => 0, 'path' => App::basePath(), 'httponly' => true, 'samesite' => 'Strict', 'secure' => App::https()]);
        $_COOKIE[self::COOKIE] = base64_encode($key);
    }

    public static function get(): ?array
    {
        $stored = (string)($_SESSION['vault'] ?? '');
        $key = base64_decode((string)($_COOKIE[self::COOKIE] ?? ''), true);
        if ($stored === '' || $key === false || strlen($key) !== 32) {
            return null;
        }
        $raw = base64_decode(substr($stored, 2), true);
        if ($raw === false) {
            return null;
        }
        $plain = false;
        if (str_starts_with($stored, 's:') && function_exists('sodium_crypto_secretbox_open')) {
            $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            $plain = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), $key);
        } elseif (str_starts_with($stored, 'o:')) {
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        }
        $login = is_string($plain) ? json_decode($plain, true) : null;
        return is_array($login) ? $login : null;
    }

    public static function clear(): void
    {
        unset($_SESSION['vault']);
        setcookie(self::COOKIE, '', ['expires' => 1, 'path' => App::basePath(), 'httponly' => true, 'samesite' => 'Strict', 'secure' => App::https()]);
    }
}
