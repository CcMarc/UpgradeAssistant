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

use UpgradeAssistant\{App, Job, Tree, FolderSource, ZipSource, Schema, LineDiff, SecretScreen, Kit, Finder, Remote, Vault};

const UA_RUN = true;
const UA_DIR = __DIR__;
require __DIR__ . '/version.php';
require __DIR__ . '/lib/App.php';
App::boot();

$action = (string)($_GET['a'] ?? '');
if (($_SERVER['HTTP_X_UA'] ?? '') !== '1' && !in_array($action, ['download', 'diagnostic'], true)) {
    App::fail('error.session', [], 403);
}
$why = App::claim();
if ($why !== '') {
    App::fail($why, [], 403);
}
if (App::data() === null) {
    App::fail('check.data_missing', [], 500);
}
session_start();

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$input = [];
if ($post && str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    $input = (array)json_decode((string)file_get_contents('php://input'), true);
}
$job = new Job();

function stores_list(array $trees): array
{
    $out = [];
    foreach ($trees as $tree) {
        $code = 0;
        foreach ($tree->files() as $path => $size) {
            if (UpgradeAssistant\Paths::skipReason($path) === '') {
                $code++;
            }
        }
        $out[] = ['prefix' => $tree->prefix, 'version' => $tree->version()['label'], 'files' => $code];
    }
    return $out;
}

function remember_source(array $source, array $trees): never
{
    if ($trees === []) {
        App::fail('error.no_store');
    }
    $_SESSION['pending'] = $source;
    $_SESSION['stores'] = stores_list($trees);
    App::json(['ok' => true, 'stores' => $_SESSION['stores'], 'where' => $source['label'] ?? '']);
}

switch ($action) {
    case 'state':
        $state = ['ok' => true, 'checks' => App::checks(), 'chunk' => min(4 * 1024 * 1024, max(256 * 1024, App::uploadLimit() - 64 * 1024))];
        if (($job->data['steps'] ?? null) !== null) {
            $state['job'] = $job->status();
            $state['version'] = $job->data['version'];
        }
        App::json($state);

    case 'discover':
        App::json(['ok' => true, 'found' => Finder::nearby()]);

    case 'local':
        $path = rtrim(trim((string)($input['path'] ?? '')), '/');
        if ($path === '' || !is_dir($path) || !is_readable($path)) {
            App::fail('error.path');
        }
        $real = (string)realpath($path);
        remember_source(['type' => 'folder', 'root' => $real, 'label' => $real], Tree::find(new FolderSource($real)));

    case 'ftp':
        $login = [
            'type' => ($input['proto'] ?? '') === 'sftp' ? 'sftp' : 'ftp',
            'host' => Remote::cleanHost((string)($input['host'] ?? '')),
            'port' => (int)($input['port'] ?? 0),
            'user' => (string)($input['user'] ?? ''),
            'pass' => (string)($input['pass'] ?? ''),
            'key' => substr((string)($input['key'] ?? ''), 0, 32768),
        ];
        if ($login['port'] <= 0) {
            $login['port'] = $login['type'] === 'sftp' ? 22 : 21;
        }
        $remote = Remote::from($login);
        if (is_string($remote)) {
            App::fail($remote);
        }
        $found = $remote->findStores((string)($input['path'] ?? ''));
        $remote->close();
        if ($found === []) {
            App::fail('error.no_store');
        }
        Vault::put($login);
        $_SESSION['pending'] = ['type' => 'ftp', 'proto' => $login['type'], 'label' => $login['host']];
        $_SESSION['stores'] = $found;
        App::json(['ok' => true, 'stores' => $found, 'where' => $login['host']]);

    case 'chunk':
        if (!$post) {
            App::fail('error.upload');
        }
        $kind = (string)($_GET['kind'] ?? '');
        $id = preg_replace('~[^a-f0-9]~', '', (string)($_GET['id'] ?? ''));
        $index = (int)($_GET['i'] ?? -1);
        $total = (int)($_GET['n'] ?? 0);
        if (!in_array($kind, ['store', 'release', 'database'], true) || strlen((string)$id) !== 32 || $index < 0 || $total < 1 || $index >= $total) {
            App::fail('error.upload');
        }
        $part = App::data() . '/uploads/' . $kind . '-' . $id . '.part';
        if ($index === 0) {
            @unlink($part);
        } elseif (!is_file($part)) {
            App::fail('error.upload');
        }
        $in = fopen('php://input', 'rb');
        $out = fopen($part, 'ab');
        if ($in === false || $out === false) {
            App::fail('error.upload');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        if ($index < $total - 1) {
            App::json(['ok' => true]);
        }
        $file = App::data() . '/uploads/' . $kind . '.upload';
        rename($part, $file);
        if ($kind === 'store') {
            $zip = new ZipSource($file);
            if ($zip->error() !== '') {
                @unlink($file);
                App::fail('error.not_a_zip');
            }
            remember_source(['type' => 'zip', 'file' => $file, 'label' => (string)($_GET['name'] ?? '')], Tree::find($zip));
        }
        if ($kind === 'release') {
            $target = $job->file('release.zip');
            rename($file, $target);
            $why = $job->acceptRelease($target);
            if ($why !== '') {
                @unlink($target);
                App::fail($why, ['args' => [(string)($job->data['wrong_release'] ?? ''), (string)$job->data['version']]]);
            }
            $job->answered();
            App::json(['ok' => true]);
        }
        $schema = Schema::fromFile($file);
        @unlink($file);
        if ($schema === null) {
            App::fail('error.not_backup');
        }
        $job->saveSchema($schema);
        $job->answered();
        App::json(['ok' => true]);

    case 'confirm':
        $prefix = (string)($input['prefix'] ?? '');
        $pending = $_SESSION['pending'] ?? null;
        $chosen = null;
        foreach ($_SESSION['stores'] ?? [] as $store) {
            if ($store['prefix'] === $prefix) {
                $chosen = $store;
            }
        }
        if (!is_array($pending) || $chosen === null) {
            App::fail('error.session');
        }
        if ($pending['type'] === 'ftp') {
            $pending['root'] = $chosen['root'] ?? '';
        }
        $job->start($pending, $pending['type'] === 'ftp' ? '' : $prefix, $chosen['version']);
        App::json(['ok' => true]);

    case 'run':
        $job->login = Vault::get();
        App::json($job->run());

    case 'skip':
        $job->skip((string)($input['kind'] ?? ''));
        App::json(['ok' => true]);

    case 'retry':
        $job->data['problem'] = null;
        $job->save();
        App::json(['ok' => true]);

    case 'result':
        $report = $job->report();
        if ($report === null) {
            App::fail('error.generic');
        }
        $size = (int)($job->data['steps']['package']['size'] ?? 0);
        App::json(['ok' => true, 'report' => $report, 'prompt' => Kit::prompt($report, count($job->data['dropped'] ?? [])), 'package_size' => App::size($size), 'version' => $job->data['version'], 'dropped' => array_keys($job->data['dropped'] ?? [])]);

    case 'compare':
        $report = $job->report();
        $path = (string)($_GET['path'] ?? '');
        $entry = $report['edited'][$path] ?? $report['overrides'][$path] ?? null;
        if ($report === null || $entry === null || in_array($path, $report['secret'], true)) {
            App::fail('error.generic', [], 404);
        }
        $store = $job->store();
        $release = $job->release();
        $store?->matchAdmin($release);
        $mine = (string)$store?->read($path);
        $theirs = (string)$release?->read($entry['original'] ?? $path);
        if (LineDiff::isBinary($mine) || LineDiff::isBinary($theirs)) {
            App::json(['ok' => true, 'binary' => true]);
        }
        $left = LineDiff::split($theirs);
        $right = LineDiff::split($mine);
        foreach (SecretScreen::scan($right) as $idx => $hits) {
            $right[$idx] = SecretScreen::mask($right[$idx], $hits);
        }
        $rows = LineDiff::rows(LineDiff::compare($left, $right, ['eol' => true]), 3);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                't' => $row['type'],
                'l' => $row['l'],
                'r' => $row['r'],
                'a' => $row['l'] !== null ? rtrim($left[$row['l']], "\r") : null,
                'b' => $row['r'] !== null ? rtrim($right[$row['r']], "\r") : null,
                'n' => $row['count'] ?? null,
            ];
        }
        App::json(['ok' => true, 'path' => $path, 'original' => $entry['original'] ?? $path, 'rows' => $out]);

    case 'choose':
        $id = (string)($input['id'] ?? '');
        $drop = !empty($input['drop']);
        $job->choose($id, $drop);
        App::json(['ok' => true, 'dropped' => array_keys($job->data['dropped'] ?? []), 'refs' => $drop ? count($job->references($id)) : 0]);

    case 'build':
        $size = $job->rebuild();
        App::json(['ok' => true, 'package_size' => App::size($size)]);

    case 'download':
        $file = $job->file('package.zip');
        if (!is_file($file)) {
            App::fail('error.generic', [], 404);
        }
        $name = 'store-package-zen-cart-' . preg_replace('~[^0-9a-z.]~i', '', (string)$job->data['version']) . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: no-store');
        readfile($file);
        exit;

    case 'diagnostic':
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="upgrade-assistant-diagnostic.txt"');
        header('Cache-Control: no-store');
        echo UpgradeAssistant\Diagnostic::build($job);
        exit;

    case 'finish':
        App::json(['ok' => true] + UpgradeAssistant\Cleanup::run());

    default:
        App::fail('error.generic', [], 404);
}
