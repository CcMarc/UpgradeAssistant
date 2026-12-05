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
 * Rules for store paths. Paths are relative, use forward slashes and name the admin folder "admin/".
 */
final class Paths
{
    private const CREDENTIAL = '~(^|/)configure\.php[^/]*$~i';

    private const SKIP_FOLDERS = [
        'images/', 'cache/', 'logs/', 'pub/', 'media/', 'download/', 'backups/', 'backup/',
        'zc_install/', 'docs/', 'not_for_release/', 'testFramework/', '.git/', '.github/', '.svn/',
        'cgi-bin/', '.well-known/', 'tmp/', 'temp/', 'sessions/', 'error_logs/', 'stats/',
        'admin/backups/', 'admin/images/', 'bmz_cache/', 'feed/', 'sitemap/',
    ];

    private const SKIP_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'tif', 'tiff', 'svg', 'psd',
        'mp3', 'mp4', 'mov', 'avi', 'wmv', 'webm', 'pdf', 'swf', 'flv',
        'zip', 'gz', 'tgz', 'tar', 'rar', '7z', 'bz2', 'sql', 'log',
        'woff', 'woff2', 'ttf', 'eot', 'otf', 'DS_Store', 'phar',
    ];

    private const SKIP_NAMES = ['error_log', 'php_errorlog', '.DS_Store', 'Thumbs.db', 'desktop.ini', '.htpasswd'];

    public const LIVE_TYPES = 'php\d?|phtml|inc|js|mjs|css|scss|less|html?|tpl|txt|xml|json|sql|ya?ml|csv|ini|conf|cfg|htaccess|ico|png|jpe?g|gif|svg|webp|avif|bmp|pem|crt|ttf|otf|woff2?|eot|map|md|pdf|swf|mp[34]|zip|gz|sh|pl|py|cgi|xsl';

    public const BACKUP_WORDS = 'bak|bk|bkp|back|backup|old|orig|original|save|saved|sav|prev|previous|copy|tmp|temp';

    private const BACKUP_PATTERNS = [
        '~\.(' . self::BACKUP_WORDS . ')[\d._-]*$~i',
        '~\.php[._-]?\d+$~i',
        '/~$/',
        '~(^|/)copy[ _-]?(\(\d+\)[ _-]?)?of[ _-]~i',
        '~[ _-]copy(\s*\(\d+\))?\.\w+$~i',
        '~[ ._-](' . self::BACKUP_WORDS . '|test)([ ._-]?\d[\d._-]*)?\.\w+$~i',
        '~[ _-](19|20)\d{2}[-_.]?\d{2}[-_.]?\d{2}\.\w+$~',
        '~[ _-]\d{1,2}[-_]\d{1,2}[-_](19|20)?\d{2}\.\w+$~',
    ];

    /**
     * Copies that only count when the original sits beside them: a number on the end, as in name_2.php or name (1).css.
     */
    private const NUMBERED = '~^(.+?)(?:[ _-]v?\d+|\s*\(\d+\))(\.\w+)$~i';

    public static function isCredential(string $path): bool
    {
        return preg_match(self::CREDENTIAL, $path) === 1;
    }

    /**
     * Why a path is not compared at all, or '' when it is compared.
     */
    public static function skipReason(string $path): string
    {
        $lower = strtolower($path);
        foreach (self::SKIP_FOLDERS as $folder) {
            if (str_starts_with($lower, $folder)) {
                return 'folder';
            }
        }
        $name = basename($path);
        if (in_array($name, self::SKIP_NAMES, true)) {
            return 'name';
        }
        $dot = strrpos($name, '.');
        if ($dot !== false && in_array(strtolower(substr($name, $dot + 1)), array_map('strtolower', self::SKIP_EXTENSIONS), true)) {
            return 'type';
        }
        return '';
    }

    public static function looksLikeBackup(string $path): bool
    {
        $name = basename($path);
        $dirs = explode('/', dirname($path));
        foreach ($dirs as $dir) {
            if (preg_match('~[._-](?:' . self::BACKUP_WORDS . '|off|disabled)\d*$~i', $dir) === 1) {
                return true;
            }
        }
        if (preg_match('~(?<=[a-z0-9])(?:BKP|BAK|BACKUP|OLD|ORIG)(?=[A-Z0-9._-])~', $name) === 1) {
            return true;
        }
        if (preg_match('#\.(?:' . self::LIVE_TYPES . ')[ ._~-]#i', $name) === 1 && preg_match('~\.(?:' . self::LIVE_TYPES . ')$~i', $name) !== 1) {
            return true;
        }
        foreach (self::BACKUP_PATTERNS as $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Files a program wrote while it ran: five or more in one folder whose names differ only by a long number.
     *
     * @param array $paths path => anything
     * @return array path => true
     */
    public static function generatedSeries(array $paths): array
    {
        $shapes = [];
        foreach (array_keys($paths) as $path) {
            $path = (string)$path;
            $name = basename($path);
            if (preg_match('~\d{6,}~', $name) !== 1) {
                continue;
            }
            $shapes[dirname($path) . '/' . preg_replace('~\d{6,}~', '#', $name)][] = $path;
        }
        $out = [];
        foreach ($shapes as $list) {
            if (count($list) >= 5) {
                foreach ($list as $path) {
                    $out[$path] = true;
                }
            }
        }
        return $out;
    }

    /**
     * For a name whose ending is not a real file type, the real file of the same name beside it, if any.
     *
     * @param array $siblings file names in the same folder => true
     */
    public static function renamedCopyOf(string $path, array $siblings): ?string
    {
        $name = basename($path);
        if (preg_match('~\.(?:' . self::LIVE_TYPES . ')$~i', $name) === 1 || !str_contains(ltrim($name, '.'), '.')) {
            return null;
        }
        $stem = substr($name, 0, (int)strrpos($name, '.'));
        while ($stem !== '') {
            foreach (array_keys($siblings) as $other) {
                $other = (string)$other;
                if ($other !== $name && str_starts_with($other, $stem . '.') && preg_match('~^\.(?:' . self::LIVE_TYPES . ')$~i', substr($other, strlen($stem))) === 1) {
                    $dir = dirname($path);
                    return ($dir === '.' ? '' : $dir . '/') . $other;
                }
            }
            $dot = strrpos($stem, '.');
            $stem = $dot === false ? '' : substr($stem, 0, $dot);
        }
        return null;
    }

    /**
     * The file a numbered copy was made from, when that file is in the same folder.
     */
    public static function numberedCopyOf(string $path, callable $exists): ?string
    {
        if (preg_match(self::NUMBERED, basename($path), $m) !== 1) {
            return null;
        }
        $dir = dirname($path);
        $original = ($dir === '.' ? '' : $dir . '/') . $m[1] . $m[2];
        return $exists($original) ? $original : null;
    }

    /**
     * The file a copy was most likely made from: the longest leading part of its name that is a real file.
     */
    public static function copyOf(string $path, callable $exists): ?string
    {
        $dir = dirname($path);
        $dir = $dir === '.' ? '' : $dir . '/';
        $name = basename($path);
        if (preg_match_all('#\.(?:' . self::LIVE_TYPES . ')(?=[ ._~-]|$)#i', $name, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach (array_reverse($m[0]) as [$ext, $at]) {
                $try = substr($name, 0, $at + strlen($ext));
                if ($try !== $name && $exists($dir . $try)) {
                    return $dir . $try;
                }
            }
        }
        if (preg_match('~^(.+?)[ ._-]+(?:copy[ _-]?(?:\(\d+\)[ _-]?)?of[ _-]|(?:' . self::BACKUP_WORDS . '|test)\b|(?:19|20)?\d{1,4}[-_.]\d{1,2}[-_.]\d{2,4}|\d+|\(\d+\))[\w ().-]*?(\.\w+)$~i', $name, $m) === 1
            && $exists($dir . $m[1] . $m[2])) {
            return $dir . $m[1] . $m[2];
        }
        if (preg_match('~^copy[ _-]?(?:\(\d+\)[ _-]?)?of[ _-](.+)$~i', $name, $m) === 1 && $exists($dir . $m[1])) {
            return $dir . $m[1];
        }
        return null;
    }

    /**
     * Folders of a release that a live store is not meant to have.
     */
    public static function notOnLiveStore(string $path): bool
    {
        $lower = strtolower($path);
        foreach (['zc_install/', 'docs/', 'not_for_release/', 'testframework/', '.github/', 'zc_plugins/'] as $folder) {
            if (str_starts_with($lower, $folder)) {
                return true;
            }
        }
        if (!str_contains($path, '/')) {
            return in_array($lower, [
                'readme.md', 'contributing.md', 'install.txt', 'robots_example.txt', 'composer.json', 'composer.lock',
                'phpunit.xml', 'phpunit.xml.dist', 'crowdin.yml', 'phpdoc.dist.xml', '.editorconfig', '.gitattributes', '.gitignore',
                'license.txt',
            ], true);
        }
        $name = basename($lower);
        return str_starts_with($name, 'dist-') || in_array($name, ['.gitignore', '.gitattributes', '.gitkeep', 'not_for_release.php'], true);
    }

    /**
     * Project files that come with source checkouts and vendor folders, not store code.
     */
    public static function isProjectDoc(string $path): bool
    {
        $name = strtolower(basename($path));
        if (in_array($name, ['readme', 'readme.md', 'readme.txt', 'contributing.md', 'changelog', 'changelog.md', 'changes.md', 'license', 'license.md', 'license.txt',
            'composer.json', 'composer.lock', 'package.json', 'package-lock.json', '.travis.yml', '.editorconfig', '.gitattributes', '.gitignore', '.gitkeep',
            'phpunit.xml', 'phpunit.xml.dist', 'phpcs.xml', 'crowdin.yml', '.scrutinizer.yml', '.styleci.yml', 'security.md', 'upgrading.md', 'not_for_release.php'], true)) {
            return true;
        }
        $lower = strtolower($path);
        if (preg_match('~(?:^|/)(?:vendors?|libs?|libraries|third_party)/(?:.+/)?(?:tests?|examples?|docs?|demos?|samples?)/~', $lower) === 1
            || preg_match('~(?:^|/)tests/~', $lower) === 1
            || preg_match('~(?:^|/)vendor/(?:phpunit|phpspec|sebastian|mockery|phpdocumentor|squizlabs|phpstan|theseer|myclabs|behat|codeception|doctrine/instantiator)/~', $lower) === 1) {
            return true;
        }
        return str_contains($lower, '/vendors/') && preg_match('~\.(md|yml|yaml|txt|dist)$~', $name) === 1;
    }

    /**
     * Code from a package manager (Composer, npm, Bower): public third-party code, not the store's own.
     */
    public static function isPackageCode(string $path): bool
    {
        return preg_match('~(?:^|/)(?:vendor|node_modules|bower_components)/~i', $path) === 1;
    }

    /**
     * Files where an IP address is a real setting: code, server config and plain text, not scripts, styles or data.
     */
    public static function mayHoldIps(string $path): bool
    {
        return !self::isPackageCode($path) && preg_match('~\.(?:js|mjs|css|scss|less|json|xsd|xml|svg|map|yml|yaml)$~i', $path) !== 1;
    }

    /**
     * Data a running store writes for itself: non-code files in a temp, cache, session or log folder, and session
     * files. Code in such folders is a library's own (a Cache or Log class) and stays.
     */
    public static function looksRuntime(string $path): bool
    {
        $parts = explode('/', strtolower($path));
        $name = (string)array_pop($parts);
        if (preg_match('~\.(?:php\d?|phtml|inc|js|mjs|css|scss|less|html?|tpl)$~', $name) === 1) {
            return false;
        }
        foreach ($parts as $part) {
            if (preg_match('~^(?:.*(?:temp|tmp|cache)|sessions?|logs|(?:.*[_-])?logs?)$~', $part) === 1) {
                return true;
            }
        }
        return preg_match('~sess(?:ion)?s?[^/]*\.(?:txt|dat|tmp)$~', $name) === 1;
    }

    /**
     * A clean relative path, or null when it is absolute, climbs or carries control characters.
     */
    public static function clean(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || strlen($path) > 1024 || str_contains($path, "\0")) {
            return null;
        }
        if ($path[0] === '/' || preg_match('~^[A-Za-z]:~', $path) === 1 || preg_match('~[\x00-\x1f\x7f]~', $path) === 1) {
            return null;
        }
        foreach (explode('/', rtrim($path, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }
        return $path;
    }
}
