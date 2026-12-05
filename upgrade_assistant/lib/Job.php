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
 * The mapping job. Each call to run() works for a few seconds, saves where it got to and reports progress.
 */
final class Job
{
    public const STEPS = ['collect', 'release', 'database', 'compare', 'map', 'package'];

    public array $data = [];
    public ?array $login = null;
    private string $dir;

    public function __construct()
    {
        $this->dir = App::data() . '/work';
        $file = $this->dir . '/job.json';
        $this->data = is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : [];
    }

    public function save(): void
    {
        file_put_contents($this->dir . '/job.json', json_encode($this->data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    public function file(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    public function start(array $source, string $prefix, string $version): void
    {
        $this->reset();
        $this->data = [
            'source' => $source,
            'prefix' => $prefix,
            'version' => $version,
            'steps' => array_fill_keys(self::STEPS, ['status' => 'waiting']),
            'ask' => null,
            'problem' => null,
        ];
        $this->save();
    }

    public function reset(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->data = [];
    }

    public function source(): ?Source
    {
        $src = $this->data['source'] ?? [];
        return match ($src['type'] ?? '') {
            'folder' => new FolderSource((string)$src['root']),
            'zip', 'ftp' => is_file((string)($src['file'] ?? '')) ? new ZipSource((string)$src['file']) : null,
            default => null,
        };
    }

    public function store(): ?Tree
    {
        $source = $this->source();
        if ($source === null) {
            return null;
        }
        foreach (Tree::find($source) as $tree) {
            if ($tree->prefix === ($this->data['prefix'] ?? '')) {
                return $tree;
            }
        }
        return null;
    }

    public function release(): ?Tree
    {
        $file = $this->file('release.zip');
        if (!is_file($file)) {
            return null;
        }
        return Tree::find(new ZipSource($file))[0] ?? null;
    }

    public function schema(): ?Schema
    {
        $file = $this->file('schema.json');
        return is_file($file) ? Schema::fromArray((array)json_decode((string)file_get_contents($file), true)) : null;
    }

    public function saveSchema(Schema $schema): void
    {
        file_put_contents($this->file('schema.json'), json_encode($schema->toArray(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function set(string $step, string $status, array $extra = []): void
    {
        $this->data['steps'][$step] = ['status' => $status] + $extra;
    }

    public function status(): array
    {
        $steps = [];
        foreach (self::STEPS as $step) {
            $s = $this->data['steps'][$step] ?? ['status' => 'waiting'];
            $label = $step === 'release' ? App::t('step.release', (string)($this->data['version'] ?? '')) : App::t('step.' . $step);
            $note = '';
            if (($step === 'compare' || $step === 'collect') && isset($s['done'], $s['total']) && $s['status'] === 'working') {
                $note = App::t('step.compare_count', number_format((int)$s['done']), number_format((int)$s['total']));
            } elseif ($s['status'] === 'skipped') {
                $note = App::t('step.skipped');
            }
            $steps[] = ['key' => $step, 'label' => $label, 'status' => $s['status'], 'note' => $note, 'done' => $s['done'] ?? null, 'total' => $s['total'] ?? null];
        }
        $finished = ($this->data['steps']['package']['status'] ?? '') === 'done';
        return ['ok' => true, 'steps' => $steps, 'ask' => $this->data['ask'] ?? null, 'problem' => $this->data['problem'] ?? null, 'finished' => $finished];
    }

    public function run(float $budget = 4.0): array
    {
        $until = microtime(true) + $budget;
        @set_time_limit(60);
        while (microtime(true) < $until && ($this->data['ask'] ?? null) === null && ($this->data['problem'] ?? null) === null) {
            $step = $this->next();
            if ($step === null) {
                break;
            }
            $method = 'step' . ucfirst($step);
            $this->$method($until);
            $this->save();
        }
        return $this->status();
    }

    private function next(): ?string
    {
        foreach (self::STEPS as $step) {
            $status = $this->data['steps'][$step]['status'] ?? 'waiting';
            if (!in_array($status, ['done', 'skipped'], true)) {
                return $step;
            }
        }
        return null;
    }

    private function stepCollect(float $until): void
    {
        if (($this->data['source']['type'] ?? '') === 'ftp' && !is_file((string)($this->data['source']['file'] ?? ''))) {
            $this->collectFtp($until);
            return;
        }
        $store = $this->store();
        if ($store === null) {
            $this->data['problem'] = ['step' => 'collect', 'code' => 'error.no_store'];
            $this->set('collect', 'failed');
            return;
        }
        $this->set('collect', 'done');
    }

    private function collectFtp(float $until): void
    {
        $ftp = Remote::from($this->login);
        if (is_string($ftp)) {
            $this->data['problem'] = ['step' => 'collect', 'code' => $ftp];
            $this->set('collect', 'failed');
            return;
        }
        $root = (string)($this->data['source']['root'] ?? '');
        $target = $this->file('store.zip');
        if (($this->data['collect_mode'] ?? 'helper') === 'helper') {
            $this->set('collect', 'working');
            $this->save();
            $ok = $this->viaHelper($ftp, $root, $target);
            $this->data['collect_mode'] = $ok ? 'helper_done' : 'pull';
            if ($ok) {
                $ftp->close();
                $this->finishCollect($target);
                return;
            }
        }
        $done = $this->pull($ftp, $root, $target, $until);
        $ftp->close();
        if ($done) {
            $this->finishCollect($target);
        }
    }

    private function finishCollect(string $target): void
    {
        $this->data['source']['file'] = $target;
        $this->data['prefix'] = '';
        $store = $this->store();
        if ($store === null) {
            $this->data['problem'] = ['step' => 'collect', 'code' => 'error.no_store'];
            $this->set('collect', 'failed');
            return;
        }
        $this->set('collect', 'done');
        Vault::clear();
    }

    /**
     * Places the helper, has it pack the store and read the database, then removes it.
     */
    private function viaHelper(Remote $ftp, string $root, string $target): bool
    {
        $key = bin2hex(random_bytes(20));
        $name = 'ua_helper_' . bin2hex(random_bytes(6)) . '.php';
        $code = str_replace(['{{KEY}}', '{{UNTIL}}'], [$key, (string)(time() + 1800)], (string)file_get_contents(UA_DIR . '/helper/helper.txt'));
        if ($ftp instanceof Sftp) {
            $done = $this->viaCommand($ftp, $root, $name, $key, $code, $target);
            if ($done !== null) {
                return $done;
            }
        }
        $urls = $ftp->storeUrls($root);
        if ($urls === [] || !function_exists('curl_init')) {
            return false;
        }
        if (!$ftp->put($root . $name, $code)) {
            return false;
        }
        $base = '';
        $packed = false;
        try {
            foreach ($urls as $url) {
                $info = Fetch::call($url . $name . '?k=' . $key . '&do=info', null, 20);
                $meta = json_decode($info['body'], true);
                if ($info['status'] === 200 && is_array($meta) && !empty($meta['ok'])) {
                    $base = $url . $name . '?k=' . $key . '&do=';
                    break;
                }
            }
            if ($base === '') {
                return false;
            }
            $raw = $this->file('store.pack');
            $pack = Fetch::call($base . 'pack', $raw, 900);
            if ($pack['status'] === 200 && is_file($raw) && filesize($raw) > 0) {
                $packed = $pack['format'] === 'tar' ? self::tarToZip($raw, $target) : rename($raw, $target);
            }
            @unlink($raw);
            $schema = Fetch::call($base . 'schema', null, 120);
            $data = json_decode($schema['body'], true);
            if ($schema['status'] === 200 && is_array($data) && !empty($data['ok']) && is_array($data['schema'] ?? null)) {
                file_put_contents($this->file('schema_from_helper.json'), json_encode($data['schema'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            }
        } finally {
            if ($base !== '') {
                Fetch::call($base . 'bye', null, 15);
            }
            $ftp->delete($root . $name);
        }
        return $packed && (new ZipSource($target))->error() === '';
    }

    /**
     * Runs the helper on the old server as a command. Returns null when commands can't be run there,
     * so the web route is tried next.
     */
    private function viaCommand(Sftp $ftp, string $root, string $name, string $key, string $code, string $target): ?bool
    {
        if ($ftp->exec('echo ua_ok') === null) {
            return null;
        }
        $dir = $ftp->absolute($root);
        if (!$ftp->put($dir . $name, $code)) {
            return null;
        }
        try {
            $php = '';
            foreach (['php', 'php5', 'php7', '/usr/bin/php', '/usr/local/bin/php', '/opt/cpanel/ea-php74/root/usr/bin/php'] as $bin) {
                $out = $ftp->exec('cd ' . escapeshellarg($dir) . ' && ' . $bin . ' ' . escapeshellarg($name) . ' k=' . $key . ' do=info 2>/dev/null');
                $meta = is_string($out) ? json_decode(trim($out), true) : null;
                if (is_array($meta) && !empty($meta['ok'])) {
                    $php = $bin;
                    break;
                }
            }
            if ($php === '') {
                return null;
            }
            $run = 'cd ' . escapeshellarg($dir) . ' && ' . $php . ' ' . escapeshellarg($name) . ' k=' . $key . ' do=';
            $raw = $this->file('store.pack');
            $ftp->exec($run . 'pack 2>/dev/null', $raw);
            $packed = false;
            if (is_file($raw) && filesize($raw) > 0) {
                $head = (string)file_get_contents($raw, false, null, 0, 512);
                $packed = str_starts_with($head, "PK\x03\x04") ? rename($raw, $target) : (substr($head, 257, 5) === 'ustar' && self::tarToZip($raw, $target));
            }
            @unlink($raw);
            $schema = $ftp->exec($run . 'schema 2>/dev/null');
            $data = is_string($schema) ? json_decode(trim($schema), true) : null;
            if (is_array($data) && !empty($data['ok']) && is_array($data['schema'] ?? null)) {
                file_put_contents($this->file('schema_from_helper.json'), json_encode($data['schema'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            }
            return $packed && (new ZipSource($target))->error() === '';
        } finally {
            $ftp->delete($dir . $name);
        }
    }

    private static function tarToZip(string $tar, string $target): bool
    {
        if (!class_exists(\PharData::class)) {
            return false;
        }
        try {
            $phar = new \PharData($tar);
            $zip = new \ZipArchive();
            if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                return false;
            }
            $prefix = 'phar://' . realpath($tar) . '/';
            foreach (new \RecursiveIteratorIterator($phar) as $file) {
                $path = (string)$file->getPathname();
                $rel = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : basename($path);
                if (Paths::clean($rel) !== null) {
                    $zip->addFromString($rel, (string)file_get_contents($path));
                    $zip->setMtimeName($rel, (int)$file->getMTime());
                }
            }
            return $zip->close();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * File by file over FTP into the work zip, resumable across calls.
     */
    private function pull(Remote $ftp, string $root, string $target, float $until): bool
    {
        $stateFile = $this->file('pull.json');
        $state = is_file($stateFile) ? (array)json_decode((string)file_get_contents($stateFile), true) : ['dirs' => [''], 'files' => [], 'pos' => 0];
        while ($state['dirs'] !== [] && microtime(true) < $until) {
            $rel = array_pop($state['dirs']);
            $list = $ftp->listing($root . $rel);
            $isRoot = $rel === '';
            foreach ($list['dirs'] as $dir) {
                $lower = strtolower($dir);
                if (in_array($lower, ['.git', '.svn', '.hg', 'node_modules', 'bmz_cache', '.trash', 'awstats'], true)) {
                    continue;
                }
                if ($isRoot && in_array($lower, ['images', 'cache', 'logs', 'pub', 'media', 'download', 'backups', 'backup', 'zc_install', 'docs', 'tmp', 'temp', 'sessions', 'cgi-bin', '.well-known', 'error_logs', 'stats'], true)) {
                    continue;
                }
                $state['dirs'][] = $rel . $dir . '/';
            }
            foreach ($list['files'] as $file => $size) {
                $path = $rel . $file;
                if (Paths::isCredential($path) || Paths::skipReason($path) === 'type' || Paths::skipReason($path) === 'name' || $size > Source::MAX_FILE_BYTES) {
                    continue;
                }
                $state['files'][] = [$path, $size, (int)($list['mtimes'][$file] ?? 0)];
            }
        }
        if ($state['dirs'] === []) {
            $zip = new \ZipArchive();
            $zip->open($target, \ZipArchive::CREATE);
            $total = count($state['files']);
            while ($state['pos'] < $total && microtime(true) < $until) {
                [$path, , $mtime] = $state['files'][$state['pos']] + [2 => 0];
                $data = $ftp->get($root . $path);
                if ($data !== null) {
                    $zip->addFromString($path, $data);
                    if ($mtime > 0) {
                        $zip->setMtimeName($path, $mtime);
                    }
                }
                $state['pos']++;
            }
            $zip->close();
            $this->set('collect', 'working', ['done' => $state['pos'], 'total' => $total]);
        } else {
            $this->set('collect', 'working');
        }
        file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        return $state['dirs'] === [] && $state['pos'] >= count($state['files']);
    }

    private function stepRelease(float $until): void
    {
        $this->set('release', 'working');
        $version = ['label' => (string)$this->data['version']];
        $file = $this->file('release.zip');
        if (is_file($file)) {
            $this->set('release', 'done');
            return;
        }
        $tag = Tree::releaseTag($version);
        if ($tag !== null && Fetch::available() && empty($this->data['download_failed'])) {
            $result = Fetch::release($tag, $file);
            if ($result === '' && $this->acceptRelease($file) === '') {
                $this->set('release', 'done');
                return;
            }
            @unlink($file);
            $this->data['download_failed'] = true;
        }
        $this->set('release', 'needs');
        $this->data['ask'] = [
            'kind' => 'release',
            'version' => $version['label'],
            'link' => $tag !== null ? Fetch::releaseUrl($tag) : Fetch::OLD_RELEASES,
            'old' => $tag === null,
        ];
    }

    /**
     * Checks a release zip against the store version. Returns '' or a text key.
     */
    public function acceptRelease(string $file): string
    {
        $zip = new ZipSource($file);
        if ($zip->error() !== '') {
            return 'error.not_a_zip';
        }
        $tree = Tree::find($zip)[0] ?? null;
        if ($tree === null) {
            return 'error.not_release';
        }
        $label = $tree->version()['label'] ?? '';
        if ($label !== $this->data['version']) {
            $this->data['wrong_release'] = $label;
            return 'error.wrong_release';
        }
        if (!isset($tree->files()['zc_install/index.php']) && !isset($tree->files()['admin/index.php'])) {
            return 'error.not_release';
        }
        return '';
    }

    private function stepDatabase(float $until): void
    {
        if (is_file($this->file('schema.json'))) {
            $this->set('database', 'done');
            return;
        }
        $this->set('database', 'working');
        $src = $this->data['source'];
        if (($src['type'] ?? '') === 'folder' && empty($this->data['db_tried'])) {
            $this->data['db_tried'] = true;
            $settings = DbReader::settings(rtrim((string)$src['root'], '/') . '/' . $this->data['prefix']);
            $schema = $settings !== null ? DbReader::read($settings) : null;
            if ($schema !== null && $schema->tables !== []) {
                $this->saveSchema($schema);
                $this->set('database', 'done');
                return;
            }
        }
        if (is_file($this->file('schema_from_helper.json'))) {
            rename($this->file('schema_from_helper.json'), $this->file('schema.json'));
            $this->set('database', 'done');
            return;
        }
        $this->set('database', 'needs');
        $this->data['ask'] = ['kind' => 'database'];
    }

    public function skip(string $kind): void
    {
        if ($kind === 'database' && ($this->data['ask']['kind'] ?? '') === 'database') {
            $this->set('database', 'skipped');
            $this->data['ask'] = null;
            $this->save();
        }
    }

    public function answered(): void
    {
        $this->data['ask'] = null;
        $this->save();
    }

    private function stepCompare(float $until): void
    {
        $store = $this->store();
        $release = $this->release();
        if ($store === null || $release === null) {
            $this->data['problem'] = ['step' => 'compare', 'code' => 'error.generic'];
            return;
        }
        $stateFile = $this->file('analyzer.json');
        $state = is_file($stateFile) ? (array)json_decode((string)file_get_contents($stateFile), true) : [];
        $analyzer = new Analyzer($store, $release, $state);
        if ($state === []) {
            $analyzer->prepare();
        } else {
            $store->matchAdmin($release);
        }
        while (!$analyzer->done() && microtime(true) < $until) {
            $analyzer->batch();
        }
        [$done, $total] = $analyzer->progress();
        file_put_contents($stateFile, json_encode($analyzer->state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->set('compare', $analyzer->done() ? 'done' : 'working', ['done' => $done, 'total' => $total]);
    }

    private function stepMap(float $until): void
    {
        $store = $this->store();
        $release = $this->release();
        $state = (array)json_decode((string)file_get_contents($this->file('analyzer.json')), true);
        $store->matchAdmin($release);
        $analyzer = new Analyzer($store, $release, $state);
        $schema = $this->schema();
        $stock = $schema !== null ? Stock::fromRelease($release) : null;
        $report = Report::build($analyzer, $stock, $schema);
        file_put_contents($this->file('report.json'), json_encode($report, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->set('map', 'done');
    }

    private function stepPackage(float $until): void
    {
        $report = $this->report();
        $store = $this->store();
        $release = $this->release();
        if ($report === null || $store === null || $release === null) {
            $this->data['problem'] = ['step' => 'package', 'code' => 'error.generic'];
            return;
        }
        $store->matchAdmin($release);
        $size = Kit::build($report, $store, $release, $this->file('package.zip'), array_keys($this->data['dropped'] ?? []), Diagnostic::build($this, true));
        $this->set('package', 'done', ['size' => $size]);
    }

    /**
     * Marks a feature as no longer used, or brings it back. Takes effect at the next rebuild.
     */
    public function choose(string $id, bool $drop): void
    {
        if ($drop) {
            $this->data['dropped'][$id] = true;
        } else {
            unset($this->data['dropped'][$id]);
        }
        $this->save();
    }

    /**
     * How many kept files still refer to a feature, as path => names.
     */
    public function references(string $id): array
    {
        $report = $this->report();
        $store = $this->store();
        $release = $this->release();
        if ($report === null || $store === null || $release === null) {
            return [];
        }
        $store->matchAdmin($release);
        return Refs::find($report, $store, [$id])[$id] ?? [];
    }

    public function rebuild(): int
    {
        $this->stepPackage(microtime(true) + 60);
        $this->save();
        return (int)($this->data['steps']['package']['size'] ?? 0);
    }

    public function report(): ?array
    {
        $file = $this->file('report.json');
        return is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : null;
    }
}
