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
 * Compares a store with the release it was built from. Work is done in batches so a caller can
 * stop between them and resume with the saved state.
 */
final class Analyzer
{
    public const BATCH = 250;
    private const MAX_DIFF_BYTES = 2 * 1024 * 1024;
    private const TEXT_EXT = ['php', 'inc', 'js', 'css', 'html', 'htm', 'tpl', 'txt', 'xml', 'json', 'htaccess', 'ini', 'sh', 'pl', 'py', 'csv', 'md'];

    public array $state = [];

    public function __construct(private Tree $store, private Tree $release, array $state = [])
    {
        $this->state = $state;
    }

    public function prepare(): void
    {
        $this->store->matchAdmin($this->release);
        $releaseFiles = $this->release->files();
        $storeFiles = $this->store->files();
        $stockTemplates = self::templatesIn($releaseFiles);
        $customTemplates = array_values(array_diff(self::templatesIn($storeFiles), $stockTemplates));
        $this->state = [
            'admin' => $this->store->adminFolder(),
            'store_version' => $this->store->version()['label'] ?? '',
            'release_version' => $this->release->version()['label'] ?? '',
            'stock_templates' => $stockTemplates,
            'custom_templates' => $customTemplates,
            'queue' => array_keys($storeFiles),
            'pos' => 0,
            'files' => [],
            'skipped' => 0,
            'same' => 0,
        ];
    }

    public function done(): bool
    {
        return $this->state['pos'] >= count($this->state['queue']);
    }

    public function progress(): array
    {
        return [$this->state['pos'], count($this->state['queue'])];
    }

    public function batch(int $count = self::BATCH): void
    {
        $releaseFiles = $this->release->files();
        $storeFiles = $this->store->files();
        $end = min(count($this->state['queue']), $this->state['pos'] + $count);
        for ($i = $this->state['pos']; $i < $end; $i++) {
            $path = $this->state['queue'][$i];
            $entry = $this->classify($path, $storeFiles[$path] ?? 0, $releaseFiles);
            if ($entry === null) {
                continue;
            }
            if ($entry['class'] === 'same') {
                $this->state['same']++;
                continue;
            }
            if (in_array($entry['class'], ['added', 'override', 'edited'], true)) {
                $mtime = $this->store->mtime($path);
                if ($mtime > 0) {
                    $entry['mtime'] = $mtime;
                }
            }
            $this->state['files'][$path] = $entry;
        }
        $this->state['pos'] = $end;
    }

    private function classify(string $path, int $size, array $releaseFiles): ?array
    {
        if (Paths::isCredential($path)) {
            return ['class' => 'secret', 'reason' => 'configure', 'size' => $size];
        }
        if (Paths::skipReason($path) !== '' && !isset($releaseFiles[$path])) {
            $this->state['skipped']++;
            return null;
        }
        if (isset($releaseFiles[$path])) {
            if ($size === $releaseFiles[$path] && $this->store->hash($path) === $this->release->hash($path)) {
                $this->state['same']++;
                return null;
            }
            return $this->compareTo($path, $path, 'edited', $size);
        }
        if (str_starts_with($path, 'zc_plugins/')) {
            $parts = explode('/', $path);
            if (count($parts) >= 4) {
                $this->state['plugins'][$parts[1]][$parts[2]] = true;
            }
            $this->state['skipped']++;
            return null;
        }
        if (Paths::isProjectDoc($path) || Paths::notOnLiveStore($path)) {
            $this->state['skipped']++;
            return null;
        }
        if (str_starts_with($path, '~admin/')) {
            return ['class' => 'added', 'size' => $size, 'note' => 'second_admin'];
        }
        if (isset($this->generated()[$path]) || (Paths::looksRuntime($path) && !isset($releaseFiles[$path]))) {
            $this->state['skipped']++;
            $this->state['generated'] = ($this->state['generated'] ?? 0) + 1;
            return null;
        }
        $store = $this->store->files();
        $exists = static fn(string $p): bool => isset($releaseFiles[$p]) || isset($store[$p]);
        if (Paths::looksLikeBackup($path)) {
            return ['class' => 'backup', 'size' => $size, 'of' => Paths::copyOf($path, $exists)];
        }
        foreach ([Paths::renamedCopyOf($path, $this->siblings($path, $releaseFiles)), Paths::numberedCopyOf($path, $exists)] as $original) {
            if ($original !== null && $this->looksAlike($path, $size, $original, (int)($store[$original] ?? $releaseFiles[$original] ?? 0))) {
                return ['class' => 'backup', 'size' => $size, 'of' => $original];
            }
        }
        $candidates = $this->overrideCandidates($path, $releaseFiles);
        if ($candidates !== []) {
            $best = null;
            foreach ($candidates as $candidate) {
                $result = $this->compareTo($path, $candidate, 'override', $size);
                if ($result['class'] === 'override_copy') {
                    return $result;
                }
                if ($best === null || ($result['added'] + $result['removed']) < ($best['added'] + $best['removed'])) {
                    $best = $result;
                }
            }
            if (($best['similar'] ?? 1.0) >= 0.3) {
                return $best;
            }
            return $this->addedEntry($path, $size) + ['replaces' => $best['original']];
        }
        return $this->addedEntry($path, $size);
    }

    private function compareTo(string $storePath, string $releasePath, string $class, int $size): array
    {
        $entry = ['class' => $class, 'size' => $size];
        if ($storePath !== $releasePath) {
            $entry['original'] = $releasePath;
        }
        if ($size > self::MAX_DIFF_BYTES || !self::isText($storePath)) {
            $same = $this->store->hash($storePath) === $this->release->hash($releasePath);
            if ($same) {
                $entry['class'] = $class === 'override' ? 'override_copy' : 'same';
            }
            $entry['added'] = $entry['removed'] = 0;
            $entry['binary'] = true;
            return $entry;
        }
        $mine = (string)$this->store->read($storePath);
        $theirs = (string)$this->release->read($releasePath);
        if ($mine === $theirs) {
            $entry['class'] = $class === 'override' ? 'override_copy' : 'same';
            $entry['added'] = $entry['removed'] = 0;
            return $entry;
        }
        if (self::normalize($mine) === self::normalize($theirs)) {
            $entry['class'] = $class === 'override' ? 'override_copy' : 'line_endings';
            $entry['added'] = $entry['removed'] = 0;
            return $entry;
        }
        $left = LineDiff::split($theirs);
        $right = LineDiff::split($mine);
        $diff = LineDiff::compare($left, $right, ['eol' => true]);
        $entry['added'] = $diff['added'];
        $entry['removed'] = $diff['removed'];
        $entry['similar'] = round((count($left) - $diff['removed']) / max(1, count($left), count($right)), 2);
        if ($diff['added'] === 0 && $diff['removed'] === 0) {
            $entry['class'] = $class === 'override' ? 'override_copy' : 'line_endings';
            return $entry;
        }
        $changed = [];
        foreach ($diff['modB'] as $idx => $flag) {
            if ($flag && isset($right[$idx])) {
                $changed[] = $right[$idx];
            }
        }
        if (!Paths::isPackageCode($storePath) && SecretScreen::flags($changed)) {
            $entry['secret'] = true;
        }
        return $entry;
    }

    /**
     * Code that was encoded so it cannot be read (ionCube, Zend Guard, SourceGuardian, or one big
     * base64 payload run through eval).
     */
    public static function isEncoded(string $text): bool
    {
        $head = substr($text, 0, 4096);
        if (preg_match('~ionCube Loader|extension_loaded\(\s*[\'"]ionCube|sg_load\(|SourceGuardian|@Zend;|Zend Guard|<\?php //0[0-9a-f]{2}~i', $head) === 1) {
            return true;
        }
        return preg_match('~eval\s*\(\s*(?:gz(?:inflate|uncompress)\s*\(\s*)?base64_decode\s*\(~i', $text) === 1
            && preg_match('~[A-Za-z0-9+/=]{2000,}~', $text) === 1;
    }

    private function addedEntry(string $path, int $size): array
    {
        $entry = ['class' => 'added', 'size' => $size];
        if (self::isText($path) && $size <= self::MAX_DIFF_BYTES) {
            $text = (string)$this->store->read($path);
            if (LineDiff::isBinary($text)) {
                $entry['binary'] = true;
            } else {
                $entry['lines'] = substr_count($text, "\n") + 1;
                if (self::isEncoded($text)) {
                    $entry['encoded'] = true;
                } elseif (!Paths::isPackageCode($path) && SecretScreen::flags(LineDiff::split($text))) {
                    $entry['secret'] = true;
                }
            }
        } else {
            $entry['binary'] = true;
        }
        return $entry;
    }

    public static function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string)preg_replace('~[ \t]+$~m', '', $text);
        return rtrim($text, "\n");
    }

    public static function isText(string $path): bool
    {
        $name = strtolower(basename($path));
        if ($name === '.htaccess') {
            return true;
        }
        $dot = strrpos($name, '.');
        return $dot !== false && in_array(substr($name, $dot + 1), self::TEXT_EXT, true);
    }

    private static function templatesIn(array $files): array
    {
        $names = [];
        foreach ($files as $path => $size) {
            if (preg_match('~^includes/templates/([^/]+)/~', $path, $m) === 1) {
                $names[$m[1]] = true;
            }
        }
        return array_keys($names);
    }

    /**
     * Release files a template override file may replace, closest kind first.
     */
    private function overrideCandidates(string $path, array $releaseFiles): array
    {
        $parts = explode('/', $path);
        $out = [];
        foreach ($this->state['custom_templates'] as $template) {
            $pos = array_search($template, $parts, true);
            if ($pos === false || $pos === 0) {
                continue;
            }
            $rest = array_slice($parts, $pos + 1);
            if ($rest === []) {
                continue;
            }
            $before = array_slice($parts, 0, $pos);
            if (implode('/', $before) === 'includes/templates') {
                foreach (array_merge(['template_default'], array_diff($this->state['stock_templates'], ['template_default'])) as $stock) {
                    $candidate = 'includes/templates/' . $stock . '/' . implode('/', $rest);
                    if (isset($releaseFiles[$candidate])) {
                        $out[] = $candidate;
                    }
                }
                continue;
            }
            $candidate = implode('/', array_merge($before, $rest));
            if (isset($releaseFiles[$candidate])) {
                $out[] = $candidate;
            }
            foreach ($this->state['stock_templates'] as $stock) {
                $candidate = implode('/', array_merge($before, [$stock], $rest));
                if (isset($releaseFiles[$candidate])) {
                    $out[] = $candidate;
                }
            }
        }
        return array_values(array_unique($out));
    }

    private array $folders = [];

    private ?array $series = null;

    private function generated(): array
    {
        return $this->series ??= Paths::generatedSeries($this->store->files());
    }

    /**
     * Whether a file is mostly the same as the file it seems to be a copy of.
     */
    private function looksAlike(string $path, int $size, string $original, int $originalSize): bool
    {
        if ($size === 0 || $originalSize === 0 || min($size, $originalSize) / max($size, $originalSize) < 0.3 || max($size, $originalSize) > 1048576) {
            return false;
        }
        $mine = $this->store->read($path);
        $theirs = isset($this->store->files()[$original]) ? $this->store->read($original) : $this->release->read($original);
        if ($mine === null || $theirs === null || LineDiff::isBinary($mine) || LineDiff::isBinary($theirs)) {
            return $mine !== null && $mine === $theirs;
        }
        $left = LineDiff::split($theirs);
        $right = LineDiff::split($mine);
        $diff = LineDiff::compare($left, $right);
        return (count($left) - $diff['removed']) / max(1, count($left), count($right)) >= 0.5;
    }

    /**
     * File names in the same folder, from the store and the release.
     */
    private function siblings(string $path, array $releaseFiles): array
    {
        if ($this->folders === []) {
            foreach ([$this->store->files(), $releaseFiles] as $files) {
                foreach (array_keys($files) as $p) {
                    $this->folders[dirname((string)$p)][basename((string)$p)] = true;
                }
            }
        }
        return $this->folders[dirname($path)] ?? [];
    }

    /**
     * Release files the store does not have, as whole missing folders plus a count of single files.
     */
    public function missing(): array
    {
        $store = $this->store->files();
        $missing = [];
        foreach ($this->release->files() as $path => $size) {
            if (!isset($store[$path]) && !Paths::notOnLiveStore($path) && Paths::skipReason($path) === '' && !Paths::isCredential($path)) {
                $missing[] = $path;
            }
        }
        $byFolder = [];
        foreach ($missing as $path) {
            $byFolder[dirname($path)][] = $path;
        }
        $folders = [];
        $single = [];
        $releaseByFolder = [];
        foreach ($this->release->files() as $path => $size) {
            $releaseByFolder[dirname($path)] = ($releaseByFolder[dirname($path)] ?? 0) + 1;
        }
        foreach ($byFolder as $folder => $paths) {
            if (count($paths) === ($releaseByFolder[$folder] ?? 0)) {
                $folders[$folder] = count($paths);
            } else {
                array_push($single, ...$paths);
            }
        }
        $folders = array_filter($folders, static function (string $folder) use ($folders): bool {
            foreach (array_keys($folders) as $other) {
                if ($other !== $folder && str_starts_with($folder, $other . '/')) {
                    return false;
                }
            }
            return true;
        }, ARRAY_FILTER_USE_KEY);
        return ['folders' => $folders, 'files' => $single, 'total' => count($missing)];
    }

    /**
     * Every folder of the release, as path => true.
     */
    public function releaseDirs(): array
    {
        $dirs = [];
        foreach ($this->release->files() as $path => $size) {
            $d = dirname($path);
            while ($d !== '.' && $d !== '' && !isset($dirs[$d])) {
                $dirs[$d] = true;
                $d = dirname($d);
            }
        }
        return $dirs;
    }

    public function releasePlugins(): array
    {
        $names = [];
        foreach ($this->release->files() as $path => $size) {
            if (preg_match('~^zc_plugins/([^/]+)/~', $path, $m) === 1) {
                $names[$m[1]] = true;
            }
        }
        return $names;
    }

    public function files(): array
    {
        return $this->state['files'];
    }
}
