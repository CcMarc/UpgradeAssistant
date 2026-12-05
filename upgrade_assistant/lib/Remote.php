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
 * The old store on another server, over FTP or SFTP.
 */
abstract class Remote
{
    private const ROOTS = ['', 'public_html/', 'www/', 'htdocs/', 'httpdocs/', 'html/', 'web/', 'public/', 'www/htdocs/'];
    private const SUBFOLDERS = ['shop/', 'store/', 'catalog/', 'cart/', 'zencart/', 'zen-cart/', 'zen/', 'estore/', 'boutique/', 'tienda/'];
    private const SERVER_ROOTS = ['/var/www/html/', '/var/www/', '/var/www/vhosts/', '/srv/www/htdocs/', '/srv/www/', '/usr/share/nginx/html/', '/var/www/htdocs/', '/home/'];

    protected string $host = '';

    /**
     * Connects with the login kept in the vault. Returns the connection or a text key.
     */
    public static function from(?array $login): self|string
    {
        if ($login === null) {
            return 'error.session';
        }
        if (($login['type'] ?? 'ftp') === 'sftp') {
            return Sftp::connect((string)$login['host'], (int)$login['port'], (string)$login['user'], (string)($login['pass'] ?? ''), (string)($login['key'] ?? ''));
        }
        return Ftp::connect((string)$login['host'], (int)$login['port'], (string)$login['user'], (string)$login['pass']);
    }

    public static function cleanHost(string $host): string
    {
        return trim((string)preg_replace('~^(s?ftp|ftps|ssh|https?)://~i', '', trim($host)), '/');
    }

    abstract public function get(string $path, int $max = Source::MAX_FILE_BYTES): ?string;

    abstract public function put(string $path, string $data): bool;

    abstract public function delete(string $path): bool;

    /**
     * Size of a file, or -1 when there is none.
     */
    abstract public function size(string $path): int;

    /**
     * One folder as ['dirs' => [name], 'files' => [name => size]].
     */
    abstract public function listing(string $dir): array;

    abstract public function close(): void;

    /**
     * Runs a command on the server and returns its output, or null when commands can't be run.
     * With $saveTo the output is written to that file and '' is returned.
     */
    public function exec(string $command, ?string $saveTo = null): ?string
    {
        return null;
    }

    /**
     * Zen Cart stores reachable from the login folder and the usual web folders of a server.
     */
    public function findStores(string $folder = ''): array
    {
        $candidates = [];
        $folder = trim($folder);
        if ($folder !== '') {
            $candidates[] = rtrim($folder, '/') . '/';
        }
        foreach (self::ROOTS as $root) {
            $candidates[] = $root;
            foreach (self::SUBFOLDERS as $sub) {
                $candidates[] = $root . $sub;
            }
        }
        foreach (self::SERVER_ROOTS as $root) {
            $candidates[] = $root;
            $list = $this->listing($root);
            foreach ($list['dirs'] as $dir) {
                if ($dir[0] === '.') {
                    continue;
                }
                $candidates[] = $root . $dir . '/';
                foreach (['public_html/', 'html/', 'htdocs/', 'httpdocs/', 'public/'] as $inner) {
                    $candidates[] = $root . $dir . '/' . $inner;
                }
            }
        }
        $found = [];
        $seen = [];
        foreach (array_unique($candidates) as $root) {
            if ($this->size($root . 'includes/database_tables.php') < 0) {
                continue;
            }
            $text = $this->get($root . 'includes/version.php', 65536);
            if ($text === null) {
                continue;
            }
            $sig = md5($text . '|' . $this->size($root . 'index.php') . '|' . $this->size($root . 'includes/application_top.php'));
            $major = Tree::define($text, 'PROJECT_VERSION_MAJOR');
            $minor = Tree::define($text, 'PROJECT_VERSION_MINOR');
            if ($major !== null && $minor !== null && !isset($seen[$sig . $root])) {
                $seen[$sig . $root] = true;
                $found[] = ['prefix' => $root, 'root' => $root, 'version' => $major . '.' . $minor, 'files' => null];
            }
        }
        return $found;
    }

    /**
     * Web addresses where the helper can be reached, most likely first. The address in configure.php is used
     * only when its host resolves to the same server as this connection, so a store that has moved away
     * from that domain never sends a request to the server the domain points to now. The connection's host
     * itself, with and without TLS, comes next. Only HTTP_SERVER and DIR_WS_CATALOG are read from configure.php.
     */
    public function storeUrls(string $root): array
    {
        $php = $this->get($root . 'includes/configure.php', 65536);
        $server = $php !== null ? Tree::define($php, 'HTTP_SERVER') : null;
        $catalog = $php !== null ? Tree::define($php, 'DIR_WS_CATALOG') : null;
        unset($php);
        $path = '/' . trim((string)($catalog ?? '/'), '/');
        $path = $path === '/' ? '/' : $path . '/';
        $myIps = self::ips($this->host);
        $urls = [];
        if ($server !== null && preg_match('~^(https?)://([^/:\s]+)(:\d+)?/?$~i', trim($server), $m) === 1) {
            $webIps = self::ips($m[2]);
            if ($webIps !== [] && array_intersect($webIps, $myIps) !== []) {
                $urls[] = strtolower($m[1]) . '://' . $m[2] . ($m[3] ?? '') . $path;
            }
        }
        if ($myIps !== []) {
            $urls[] = 'https://' . $this->host . $path;
            $urls[] = 'http://' . $this->host . $path;
        }
        return array_values(array_unique($urls));
    }

    private static function ips(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $ips = @gethostbynamel($host);
        return is_array($ips) ? $ips : [];
    }
}
