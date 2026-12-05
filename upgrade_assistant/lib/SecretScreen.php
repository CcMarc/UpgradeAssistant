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
 * A screen for secrets in changed lines. It is a screen, not a guarantee.
 *
 * Rules:
 *  1. db_credential: a define of DB_SERVER_USERNAME, DB_SERVER_PASSWORD or DB_DATABASE with any value.
 *  2. name_value: a define, an assignment or an array key whose name holds password, passwd, pwd,
 *     pass (as in db_pass), secret, token, api key (apikey, api_key, api-key), private key, auth key,
 *     client id or tenant id, with a quoted
 *     value of 6 characters or more that has no spaces and holds a digit or a symbol, or a value of
 *     12 letters or more.
 *  3. private_key_block: a "BEGIN ... PRIVATE KEY" line.
 *  4. random_string: a run of 32 or more letters, digits and + = _ - that mixes upper case, lower
 *     case and digits and looks random (at least 4.3 bits of entropy per character). Subresource
 *     integrity hashes (sha256-, sha384-, sha512- values) are left out.
 *  5. hex_string: a run of 32 or more hexadecimal characters holding letters and digits, unless
 *     a word such as sha, md5, hash, checksum or commit stands just before it.
 *  6. db_connect: quoted user name and password given straight to mysql_connect, mysqli_connect,
 *     mysqli_real_connect, new mysqli or new PDO.
 *  7. personal: a quoted value under a key that holds personal details (email, phone, address,
 *     postal code, first or last name). When a line holds two or more, its "name" values go too.
 *  8. access_gate: a request value compared with != or !== to a quoted value, with exit, die or an
 *     error status within the next two lines, or compared with a variable that the file sets to a
 *     quoted value: the quoted value is a password in disguise.
 * A value caught by any rule but the two random-looking ones is also masked wherever else the file uses it
 * as a value: in quotes, or after = or : as in a web address.
 * Whole lines are screened. A file whose changed lines are larger than the screen reads in one go
 * is flagged as it is, so nothing passes unread.
 */
class SecretScreen
{
    private const SECRET_WORD = '[A-Za-z0-9_\-]*(?:password|passwd|pwd|pass(?![a-z])|secret|token|api[_\- ]?key|private[_\- ]?key|auth[_\- ]?key|client[_\- ]?id|tenant[_\- ]?id)[A-Za-z0-9_\-]*';

    public static function rules(): array
    {
        $word = self::SECRET_WORD;
        return [
            'db_credential' => [
                "~define\(\s*['\"](?:DB_SERVER_USERNAME|DB_SERVER_PASSWORD|DB_DATABASE)['\"]\s*,\s*(['\"])(?<v>[^'\"]+)\\1~",
            ],
            'name_value' => [
                "~define\(\s*['\"]{$word}['\"]\s*,\s*(['\"])(?<v>[^'\"\s]{6,})\\1~i",
                "~\\$[A-Za-z0-9_]*(?:password|passwd|pwd|pass(?![a-z])|secret|token|api_?key|private_?key|auth_?key|client_?id|tenant_?id)[A-Za-z0-9_]*\s*(?:\[[^\]]*\])?\s*=\s*(['\"])(?<v>[^'\"\s]{6,})\\1~i",
                "~(['\"]){$word}\\1\s*(?:=>|:)\s*(['\"])(?<v>[^'\"\s]{6,})\\2~i",
            ],
            'private_key_block' => ['~-----BEGIN [A-Z ]*PRIVATE KEY-----~'],
            'db_connect' => [
                "~(?:mysqli?_(?:real_)?connect|new\\s+mysqli|new\\s+PDO)\\s*\\(\\s*(?:\\$\\w+\\s*,\\s*)?[^,()]+,\\s*(['\"])(?<v>[^'\"]+)\\1~i",
                "~(?:mysqli?_(?:real_)?connect|new\\s+mysqli|new\\s+PDO)\\s*\\(\\s*(?:\\$\\w+\\s*,\\s*)?[^,()]+,\\s*[^,()]+,\\s*(['\"])(?<v>[^'\"]+)\\1~i",
            ],
            'personal' => [
                "~(['\"])(?:[a-z_]*email(?:_?address|_?id)?|e_?mail|phone(?:_?number)?|telephone|mobile|address_?[12]|street(?:_?address)?|postal_?code|post_?code|zip(?:_?code)?|first_?name|last_?name|full_?name|customer_?name|buyer_?name)\\1\\s*(?:=>|:)\\s*(['\"])(?<v>[^'\"]{3,})\\2~i",
            ],
            'random_string' => ['~(?<v>[A-Za-z0-9+=_\-]{32,})~'],
            'hex_string' => ['~(?<![A-Za-z0-9])(?<v>[0-9A-Fa-f]{32,})(?![A-Za-z0-9])~'],
        ];
    }

    public const MAX_SCREEN_BYTES = 8 * 1024 * 1024;

    /**
     * Every value the screen would mask in these lines, for masking the same values in other files.
     */
    public static function values(array $lines): array
    {
        $out = [];
        foreach (self::scan($lines) as $idx => $hits) {
            foreach ($hits as [$offset, $length, $rule]) {
                $value = substr((string)$lines[$idx], $offset, $length);
                if (strlen($value) >= 5 && !in_array($rule, ['random_string', 'hex_string'], true)) {
                    $out[$value] = true;
                }
            }
        }
        return $out;
    }

    /**
     * The text with known secret values masked where they are used as values (in quotes, or after = or :),
     * and public IPv4 addresses masked.
     */
    public static function scrub(string $text, array $values, array $params = [], bool $ips = true): string
    {
        foreach (array_keys($values) as $value) {
            $value = (string)$value;
            if (!str_contains($text, $value)) {
                continue;
            }
            $stars = str_repeat('*', min(12, max(4, strlen($value))));
            $where = preg_match('~^[A-Za-z_]+$~', $value) === 1 ? '([?&][\w\-]{1,40}=)' : '([\'"=:])';
            $text = (string)preg_replace('~' . $where . preg_quote($value, '~') . '(?![\w.\-/])~', '${1}' . $stars, $text);
        }
        foreach (array_keys($params) as $param) {
            $param = preg_quote((string)$param, '~');
            $text = (string)preg_replace_callback('~(\$_(?:GET|POST|REQUEST|COOKIE)\[\s*([\'"])' . $param . '\2\s*\]\s*[!=]==?\s*([\'"]))([^\'"]{3,})(?=\3)~', static fn(array $m): string => $m[1] . str_repeat('*', min(12, max(4, strlen($m[4])))), $text);
            $text = (string)preg_replace_callback('~([?&]' . $param . '=)([^&\s\'"<>#]{3,})~', static fn(array $m): string => $m[1] . (preg_match('~^X+$~i', $m[2]) === 1 ? $m[2] : str_repeat('*', min(12, max(4, strlen($m[2]))))), $text);
        }
        if (!$ips) {
            return $text;
        }
        return (string)preg_replace_callback('~(?<![\w.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?![\w.])~', static function (array $m): string {
            $ip = $m[0];
            $a = array_map('intval', explode('.', $ip));
            if ($a[0] === 10 || $a[0] === 127 || $a[0] === 0 || $a[0] >= 224 || ($a[0] === 192 && $a[1] === 168) || ($a[0] === 172 && $a[1] >= 16 && $a[1] <= 31) || ($a[0] === 169 && $a[1] === 254)) {
                return $ip;
            }
            return '*.*.*.*';
        }, $text);
    }

    /**
     * True when the lines hold something that looks like a secret, or are too large to screen.
     */
    public static function flags(array $lines): bool
    {
        if (self::gates($lines) !== []) {
            return true;
        }
        $total = 0;
        foreach ($lines as $line) {
            $total += strlen((string)$line);
            if ($total > self::MAX_SCREEN_BYTES) {
                return true;
            }
        }
        foreach ($lines as $line) {
            if (self::scanLine((string)$line) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Finds matches in the given lines. Returns [lineIndex => [[offset, length, rule], ...]].
     */
    public static function scan(array $lines): array
    {
        $found = [];
        foreach ($lines as $idx => $line) {
            $hits = self::scanLine((string)$line);
            if ($hits !== []) {
                $found[$idx] = $hits;
            }
        }
        foreach (self::gates($lines) as $idx => $hits) {
            $found[$idx] = array_merge($found[$idx] ?? [], $hits);
        }
        return self::everywhere($lines, $found);
    }

    /**
     * Once a value is known to be secret, every other place it shows up in the file goes too, such as a
     * usage comment that repeats it in a web address.
     */
    private static function everywhere(array $lines, array $found): array
    {
        $values = [];
        foreach ($found as $idx => $hits) {
            foreach ($hits as [$offset, $length, $rule]) {
                $value = substr((string)$lines[$idx], $offset, $length);
                if (strlen($value) >= 4 && $rule !== 'random_string' && $rule !== 'hex_string') {
                    $values[$value] = true;
                }
            }
        }
        foreach (array_keys($values) as $value) {
            $value = (string)$value;
            foreach ($lines as $idx => $line) {
                $at = 0;
                while (($pos = strpos((string)$line, $value, $at)) !== false) {
                    $before = $pos > 0 ? ((string)$line)[$pos - 1] : ' ';
                    $after = ((string)$line)[$pos + strlen($value)] ?? ' ';
                    $query = $before === '=' && preg_match('~[?&][\w\-]{1,40}=$~', substr((string)$line, 0, $pos)) === 1;
                    $plainWord = preg_match('~^[A-Za-z_]+$~', $value) === 1;
                    if (($plainWord ? $query : str_contains('\'"=:', $before)) && preg_match('~[\w.\-/]~', $after) !== 1) {
                        $found[$idx][] = [$pos, strlen($value), 'repeat'];
                    }
                    $at = $pos + strlen($value);
                }
            }
        }
        foreach ($found as $idx => $hits) {
            $found[$idx] = array_values(array_unique($hits, SORT_REGULAR));
        }
        return $found;
    }

    /**
     * Quoted values that a request value must match to get past an exit or die: passwords in disguise.
     */
    /**
     * Names of request values that guard a page (compared, then exit or die), for masking every value they are
     * compared with across the package.
     */
    public static function gateParams(array $lines): array
    {
        $lines = array_values($lines);
        $out = [];
        foreach ($lines as $idx => $line) {
            if (preg_match_all('~\$_(?:GET|POST|REQUEST|COOKIE)\[\s*([\'"])([\w\-]{2,40})\1\s*\]\s*!==?\s*[\'"\$]~', (string)$line, $m) < 1) {
                continue;
            }
            $after = $line . ' ' . ($lines[$idx + 1] ?? '') . ' ' . ($lines[$idx + 2] ?? '');
            if (preg_match('~\b(?:exit|die)\b|http_response_code\(\s*40[13]~i', $after) === 1) {
                foreach ($m[2] as $name) {
                    $out[$name] = true;
                }
            }
        }
        return $out;
    }

    public static function gates(array $lines): array
    {
        $lines = array_values($lines);
        $found = [];
        foreach ($lines as $idx => $line) {
            $line = (string)$line;
            if (preg_match_all('~\$_(?:GET|POST|REQUEST|COOKIE)\[[^\]]+\]\s*[!=]==?\s*\$(\w+)|\$(\w+)\s*[!=]==?\s*\$_(?:GET|POST|REQUEST|COOKIE)\[~', $line, $vars) > 0) {
                foreach (array_filter(array_merge($vars[1], $vars[2])) as $var) {
                    foreach ($lines as $j => $other) {
                        if (preg_match_all('~\$' . preg_quote($var, '~') . '\s*=\s*([\'"])(?<v>[^\'"]{4,})\1~', (string)$other, $a, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
                            foreach ($a as $set) {
                                $found[$j][] = [$set['v'][1], strlen($set['v'][0]), 'access_gate'];
                            }
                        }
                    }
                }
            }
            if (preg_match_all('~\$_(?:GET|POST|REQUEST|COOKIE|SERVER)\[[^\]]+\]\s*!==?\s*([\'"])(?<v>[^\'"]{4,})\1~', $line, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 1) {
                continue;
            }
            $after = $line . ' ' . ($lines[$idx + 1] ?? '') . ' ' . ($lines[$idx + 2] ?? '');
            if (preg_match('~\b(?:exit|die)\b|http_response_code\(\s*40[13]|\b40[13]\b\s+(?:Forbidden|Unauthorized)~i', $after) !== 1) {
                continue;
            }
            foreach ($m as $set) {
                $found[$idx][] = [$set['v'][1], strlen($set['v'][0]), 'access_gate'];
            }
        }
        return $found;
    }

    public static function scanLine(string $line): array
    {
        $hits = [];
        // Integrity hashes are public, blank them out at the same length so offsets stay true.
        $plain = (string)preg_replace_callback('~sha(?:256|384|512)-[A-Za-z0-9+/=]+~i', static fn($m) => str_repeat(' ', strlen($m[0])), $line);
        foreach (self::rules() as $rule => $patterns) {
            foreach ($patterns as $pattern) {
                $subject = ($rule === 'random_string' || $rule === 'hex_string') ? $plain : $line;
                if (preg_match_all($pattern, $subject, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 1) {
                    continue;
                }
                foreach ($m as $set) {
                    if (isset($set['v'])) {
                        [$value, $offset] = $set['v'];
                    } else {
                        [$value, $offset] = $set[0];
                    }
                    if ($rule === 'random_string' && !self::looksRandom($value)) {
                        continue;
                    }
                    if (($rule === 'random_string' || $rule === 'hex_string') && preg_match('~(?:\bclass|\bnew|\binstanceof|\bfunction|\bextends|\bimplements|::|\\\\|\$|->)\s*\w*$~i', substr($subject, max(0, $offset - 30), min(30, $offset))) === 1) {
                        continue;
                    }
                    if ($rule === 'name_value' && preg_match('~[0-9\\W_]~', $value) !== 1 && strlen($value) < 12) {
                        continue;
                    }
                    if ($rule === 'name_value' && preg_match('~^[a-z]+(?:[_\-][a-z]+)+$~', $value) === 1) {
                        continue;
                    }
                    if ($rule === 'hex_string' && !self::looksLikeHexKey($value, substr($subject, max(0, $offset - 24), min(24, $offset)))) {
                        continue;
                    }
                    if ($rule === 'db_connect' && preg_match('~^(?:localhost|127\.0\.0\.1)$~i', $value) === 1) {
                        continue;
                    }
                    $hits[] = [$offset, strlen($value), $rule];
                }
            }
        }
        $personal = count(array_filter($hits, static fn(array $h): bool => $h[2] === 'personal'));
        if ($personal >= 2 && preg_match_all('~([\'"])name\1\s*(?:=>|:)\s*([\'"])(?<v>[^\'"]{2,})\2~i', $line, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($m as $set) {
                $hits[] = [$set['v'][1], strlen($set['v'][0]), 'personal'];
            }
        }
        return $hits;
    }

    public static function looksLikeHexKey(string $value, string $before): bool
    {
        if (preg_match('~[0-9]~', $value) !== 1 || preg_match('~[A-Fa-f]~', $value) !== 1) {
            return false;
        }
        return preg_match('~(sha-?(1|224|256|384|512)|md5|hash|checksum|commit|digest)\W{0,6}$~i', $before) !== 1;
    }

    public static function looksRandom(string $value): bool
    {
        if (preg_match('~[A-Z]~', $value) !== 1 || preg_match('~[a-z]~', $value) !== 1 || preg_match('~[0-9]~', $value) !== 1) {
            return false;
        }
        $len = strlen($value);
        $entropy = 0.0;
        foreach (count_chars($value, 1) as $count) {
            $p = $count / $len;
            $entropy -= $p * log($p, 2);
        }
        return $entropy >= 4.3;
    }

    /**
     * The line with every matched value replaced by asterisks.
     */
    public static function mask(string $line, array $hits): string
    {
        usort($hits, static fn($x, $y) => $x[0] <=> $y[0]);
        $spans = [];
        foreach ($hits as [$offset, $length]) {
            $end = $offset + $length;
            $last = count($spans) - 1;
            if ($last >= 0 && $offset <= $spans[$last][1]) {
                $spans[$last][1] = max($spans[$last][1], $end);
            } else {
                $spans[] = [$offset, $end];
            }
        }
        foreach (array_reverse($spans) as [$start, $end]) {
            $line = substr($line, 0, $start) . str_repeat('*', min(12, max(4, $end - $start))) . substr($line, $end);
        }
        return $line;
    }
}
