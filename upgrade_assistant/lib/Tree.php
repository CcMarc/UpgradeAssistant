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
 * One Zen Cart file tree inside a source: a store, or an official release.
 */
final class Tree
{
    private ?array $files = null;
    private ?array $version = null;
    private string $admin = 'admin';

    private function __construct(public readonly Source $source, public readonly string $prefix)
    {
    }

    /**
     * Every Zen Cart tree in a source, shallowest first.
     *
     * @return Tree[]
     */
    public static function find(Source $source): array
    {
        $all = $source->files();
        $roots = [];
        foreach ($all as $path => $size) {
            if (!str_ends_with($path, 'includes/version.php')) {
                continue;
            }
            $prefix = substr($path, 0, -strlen('includes/version.php'));
            if ($prefix !== '' && !str_ends_with($prefix, '/')) {
                continue;
            }
            if (isset($all[$prefix . 'includes/application_top.php'], $all[$prefix . 'includes/database_tables.php'], $all[$prefix . 'index.php'])) {
                $roots[] = $prefix;
            }
        }
        usort($roots, static fn(string $a, string $b): int => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
        $trees = [];
        foreach ($roots as $root) {
            $tree = new self($source, $root);
            if ($tree->version() !== null) {
                $trees[] = $tree;
            }
        }
        return $trees;
    }

    /**
     * Files relative to the tree root as path => size, with the admin folder named "admin/".
     */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        $out = [];
        $len = strlen($this->prefix);
        foreach ($this->source->files() as $path => $size) {
            if ($len > 0 && !str_starts_with($path, $this->prefix)) {
                continue;
            }
            $out[$this->toRelease(substr($path, $len))] = $size;
        }
        return $this->files = $out;
    }

    public function adminFolder(): string
    {
        return $this->admin;
    }

    /**
     * Finds the renamed admin folder by the file names it shares with a release admin folder.
     */
    public function matchAdmin(Tree $release): string
    {
        $wanted = [];
        foreach ($release->files() as $path => $size) {
            if (str_starts_with($path, 'admin/')) {
                $wanted[substr($path, 6)] = true;
            }
        }
        $scores = [];
        $len = strlen($this->prefix);
        foreach ($this->source->files() as $path => $size) {
            if ($len > 0 && !str_starts_with($path, $this->prefix)) {
                continue;
            }
            $rel = substr($path, $len);
            $slash = strpos($rel, '/');
            if ($slash === false) {
                continue;
            }
            $top = substr($rel, 0, $slash);
            if (isset($wanted[substr($rel, $slash + 1)]) && !in_array($top, ['includes', 'zc_install', 'docs'], true)) {
                $scores[$top] = ($scores[$top] ?? 0) + 1;
            }
        }
        arsort($scores);
        $best = (string)array_key_first($scores);
        if ($best !== '' && $scores[$best] >= max(10, (int)(count($wanted) * 0.2))) {
            $this->admin = $best;
            $this->files = null;
        }
        return $this->admin;
    }

    private function toRelease(string $rel): string
    {
        if ($this->admin !== 'admin') {
            if (str_starts_with($rel, $this->admin . '/')) {
                return 'admin/' . substr($rel, strlen($this->admin) + 1);
            }
            if (str_starts_with($rel, 'admin/')) {
                return '~admin/' . substr($rel, 6);
            }
        }
        return $rel;
    }

    public function sourcePath(string $releasePath): string
    {
        if ($this->admin !== 'admin') {
            if (str_starts_with($releasePath, 'admin/')) {
                return $this->prefix . $this->admin . '/' . substr($releasePath, 6);
            }
            if (str_starts_with($releasePath, '~admin/')) {
                return $this->prefix . 'admin/' . substr($releasePath, 7);
            }
        }
        return $this->prefix . $releasePath;
    }

    public function read(string $path, int $maxBytes = Source::MAX_FILE_BYTES): ?string
    {
        return $this->source->read($this->sourcePath($path), $maxBytes);
    }

    public function hash(string $path): ?string
    {
        return $this->source->hash($this->sourcePath($path));
    }

    public function mtime(string $path): int
    {
        return $this->source->mtime($this->sourcePath($path));
    }

    /**
     * ['major' => '1', 'minor' => '5.5f', 'label' => '1.5.5f'] or null.
     */
    public function version(): ?array
    {
        if ($this->version !== null) {
            return $this->version;
        }
        $text = $this->source->read($this->prefix . 'includes/version.php', 65536);
        if ($text === null) {
            return null;
        }
        $major = self::define($text, 'PROJECT_VERSION_MAJOR');
        $minor = self::define($text, 'PROJECT_VERSION_MINOR');
        if ($major === null || $minor === null || preg_match('~^\d+$~', $major) !== 1 || preg_match('~^\d+\.\d+[a-z]?$~i', $minor) !== 1) {
            return null;
        }
        return $this->version = ['major' => $major, 'minor' => $minor, 'label' => $major . '.' . $minor];
    }

    public static function define(string $php, string $name): ?string
    {
        if (preg_match('~define\(\s*([\'"])' . preg_quote($name, '~') . '\1\s*,\s*([\'"])([^\'"]*)\2\s*\)~', $php, $m) === 1) {
            return $m[3];
        }
        return null;
    }

    /**
     * The GitHub tag of an official release, or null before 1.5.0 where releases are not tagged.
     */
    public static function releaseTag(array $version): ?string
    {
        $label = $version['label'];
        if (version_compare(preg_replace('~[a-z]$~i', '', $label) ?? $label, '1.5.0', '<')) {
            return null;
        }
        return 'v' . $label;
    }
}
