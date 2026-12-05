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
 * Downloads the official release zip from the Zen Cart repository.
 */
final class Fetch
{
    public const RELEASE_URL = 'https://github.com/zencart/zencart/archive/refs/tags/%s.zip';
    public const RELEASES_PAGE = 'https://github.com/zencart/zencart/releases/tag/%s';
    public const OLD_RELEASES = 'https://sourceforge.net/projects/zencart/files/';
    private const MAX_BYTES = 64 * 1024 * 1024;

    public static function available(): bool
    {
        return function_exists('curl_init') || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A GET request to the helper. Saves the body to $saveTo when given. Returns ['status', 'body', 'format'].
     */
    public static function call(string $url, ?string $saveTo = null, int $timeout = 300): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'format' => ''];
        }
        $ch = curl_init($url);
        $format = '';
        $out = $saveTo !== null ? fopen($saveTo, 'wb') : null;
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'UpgradeAssistant/' . UA_VERSION,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$format): int {
                if (stripos($line, 'X-UA-Format:') === 0) {
                    $format = strtolower(trim(substr($line, 12)));
                }
                return strlen($line);
            },
        ]);
        if ($out !== null) {
            curl_setopt($ch, CURLOPT_FILE, $out);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($out !== null) {
            fclose($out);
        }
        return ['status' => $body === false ? 0 : $status, 'body' => is_string($body) ? $body : '', 'format' => $format];
    }

    public static function releaseUrl(string $tag): string
    {
        return sprintf(self::RELEASE_URL, rawurlencode($tag));
    }

    /**
     * Saves the release zip to $target. Returns '' on success or a short reason.
     */
    public static function release(string $tag, string $target): string
    {
        if (!self::available()) {
            return 'no_download';
        }
        $url = self::releaseUrl($tag);
        $tmp = $target . '.part';
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            return 'write';
        }
        $ok = false;
        $status = 0;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $out,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_USERAGENT => 'UpgradeAssistant/' . UA_VERSION,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            ]);
            $ok = curl_exec($ch) !== false;
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        } else {
            $ctx = stream_context_create(['http' => ['timeout' => 120, 'follow_location' => 1, 'user_agent' => 'UpgradeAssistant/' . UA_VERSION]]);
            $in = @fopen($url, 'rb', false, $ctx);
            if ($in !== false) {
                $ok = stream_copy_to_stream($in, $out, self::MAX_BYTES) !== false;
                fclose($in);
                $status = 200;
            }
        }
        fclose($out);
        if (!$ok || $status !== 200 || filesize($tmp) < 1024 * 1024) {
            @unlink($tmp);
            return $status === 404 ? 'not_found' : 'download';
        }
        rename($tmp, $target);
        return '';
    }
}
