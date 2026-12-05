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
 * Finds where kept code still refers to features marked as no longer used: their functions, classes,
 * constants, file names and tables.
 */
final class Refs
{
    private const MAX_BYTES = 1048576;
    private const MAX_FILES_PER_FEATURE = 25;
    private const COMMON_LIMIT = 40;

    /**
     * @return array feature id => [kept path => [names it uses]]
     */
    public static function find(array $report, Tree $store, array $droppedIds): array
    {
        $dropped = array_flip($droppedIds);
        $owner = [];
        $keptPaths = [];
        foreach ($report['features'] as $f) {
            foreach ($f['files'] as $path) {
                if (isset($dropped[$f['id']])) {
                    $owner[$path] = $f['id'];
                } else {
                    $keptPaths[$path] = true;
                }
            }
        }
        foreach ($report['loose'] ?? [] as $paths) {
            foreach ($paths as $path) {
                $keptPaths[$path] = true;
            }
        }
        foreach (array_keys($report['edited'] ?? []) as $path) {
            $keptPaths[$path] = true;
        }
        foreach (array_keys($report['overrides'] ?? []) as $path) {
            $keptPaths[$path] = true;
        }

        $names = [];
        foreach ($owner as $path => $id) {
            $base = basename($path);
            if (strlen($base) >= 8 && Analyzer::isText($path)) {
                $names[$base][$id] = true;
            }
            $text = self::text($store, $path);
            if ($text === null) {
                continue;
            }
            foreach (self::definitions($text) as $name) {
                $names[$name][$id] = true;
            }
        }
        foreach ($report['features'] as $f) {
            if (isset($dropped[$f['id']])) {
                foreach ($f['tables'] ?? [] as $table) {
                    if (strlen($table) >= 6) {
                        $names[$table][$f['id']] = true;
                    }
                }
            }
        }
        if ($names === []) {
            return [];
        }

        $hits = [];
        $seen = [];
        foreach (array_keys($keptPaths) as $path) {
            if (isset($owner[$path]) || !Analyzer::isText($path)) {
                continue;
            }
            $text = self::text($store, $path);
            if ($text === null) {
                continue;
            }
            foreach (self::definitions($text) as $name) {
                unset($names[$name]);
            }
            if (preg_match_all('~[A-Za-z_][A-Za-z0-9_.\-]{4,}~', $text, $m) < 1) {
                continue;
            }
            foreach (array_unique($m[0]) as $word) {
                if (!isset($names[$word])) {
                    continue;
                }
                $seen[$word] = ($seen[$word] ?? 0) + 1;
                foreach (array_keys($names[$word]) as $id) {
                    $hits[$id][$path][$word] = true;
                }
            }
        }

        $out = [];
        foreach ($hits as $id => $files) {
            foreach ($files as $path => $words) {
                $words = array_values(array_filter(array_keys($words), static fn(string $w): bool => isset($names[$w]) && ($seen[$w] ?? 0) <= self::COMMON_LIMIT));
                if ($words !== []) {
                    $out[$id][$path] = array_slice($words, 0, 6);
                }
            }
            if (isset($out[$id])) {
                ksort($out[$id], SORT_STRING);
                $out[$id] = array_slice($out[$id], 0, self::MAX_FILES_PER_FEATURE, true);
            }
        }
        return $out;
    }

    private static function text(Tree $store, string $path): ?string
    {
        if (!Analyzer::isText($path)) {
            return null;
        }
        $text = $store->read($path, self::MAX_BYTES);
        return ($text === null || LineDiff::isBinary($text)) ? null : $text;
    }

    /**
     * Names a file declares: functions, classes, interfaces, traits and constants.
     */
    private static function definitions(string $text): array
    {
        $out = [];
        if (preg_match_all('~\bfunction\s+&?\s*([A-Za-z_]\w{4,})\s*\(~', $text, $m) > 0) {
            array_push($out, ...$m[1]);
        }
        if (preg_match_all('~\b(?:class|interface|trait)\s+([A-Za-z_]\w{4,})~', $text, $m) > 0) {
            array_push($out, ...$m[1]);
        }
        if (preg_match_all('~define\(\s*[\'"]([A-Z_][A-Z0-9_]{5,})[\'"]~', $text, $m) > 0) {
            array_push($out, ...$m[1]);
        }
        return array_values(array_unique($out));
    }
}
