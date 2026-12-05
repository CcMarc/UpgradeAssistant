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
 * Table definitions and setting names read from SQL. Row data is skipped. Setting values are kept only for
 * on/off and installed-module settings (keys ending in _STATUS or _INSTALLED), and rows are only counted.
 */
final class Schema
{
    private const KEPT_ROWS = [
        'configuration' => ['configuration_key', 'configuration_group_id', 'configuration_title', 'configuration_value'],
        'configuration_group' => ['configuration_group_id', 'configuration_group_title'],
        'admin_pages' => ['page_key', 'language_key', 'main_page', 'menu_key'],
        'product_type_layout' => ['configuration_key', 'product_type_id'],
    ];

    public array $tables = [];
    public array $rows = [];
    /** @var array<string,int> rows per table, by bare table name */
    public array $counts = [];
    /** @var array<string,string> values of on/off and installed-module settings */
    public array $status = [];
    private array $rawCounts = [];

    public const STATUS_KEY = '~(?:_STATUS|_INSTALLED)$~';
    public string $prefix = '';
    public array $charsets = [];

    /**
     * Reads a .sql, .sql.gz or .zip (first .sql inside) file. Returns null when no table definition is found.
     */
    public static function fromFile(string $file): ?self
    {
        $handle = self::open($file);
        if ($handle === null) {
            return null;
        }
        $schema = self::fromStream($handle);
        fclose($handle);
        return $schema;
    }

    /**
     * @return resource|null
     */
    private static function open(string $file)
    {
        $head = (string)@file_get_contents($file, false, null, 0, 4);
        if (str_starts_with($head, "\x1f\x8b")) {
            $h = @fopen('compress.zlib://' . $file, 'rb');
            return $h === false ? null : $h;
        }
        if (str_starts_with($head, "PK\x03\x04") && class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
                return null;
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if (preg_match('~\.sql(\.gz)?$~i', $name) === 1) {
                    $tmp = tempnam(sys_get_temp_dir(), 'ua');
                    $in = $zip->getStreamIndex($i);
                    $out = fopen($tmp, 'wb');
                    if ($in === false || $out === false) {
                        return null;
                    }
                    stream_copy_to_stream($in, $out);
                    fclose($in);
                    fclose($out);
                    $zip->close();
                    $h = self::open($tmp);
                    @unlink($tmp);
                    return $h;
                }
            }
            $zip->close();
            return null;
        }
        $h = @fopen($file, 'rb');
        return $h === false ? null : $h;
    }

    /**
     * @param resource $handle
     */
    public static function fromStream($handle): ?self
    {
        $schema = new self();
        $buffer = '';
        $mode = '';
        $counting = '';
        while (($line = fgets($handle)) !== false) {
            if ($mode === '') {
                $trim = ltrim($line);
                if ($trim === '' || str_starts_with($trim, '--') || str_starts_with($trim, '#')) {
                    continue;
                }
                if (preg_match('~^CREATE\s+TABLE~i', $trim) === 1) {
                    $mode = 'create';
                } elseif (preg_match('~^(INSERT|REPLACE)\s+(IGNORE\s+)?INTO\s+`?(?:\w+`?\.`?)?(\w+)`?~i', $trim, $m) === 1) {
                    $mode = $schema->wantsRows($m[3]) ? 'insert' : 'skip';
                    $counting = $m[3];
                    $schema->rawCounts[$counting] = ($schema->rawCounts[$counting] ?? 0) + 1;
                } else {
                    $mode = 'skip';
                }
                $buffer = '';
            }
            if ($mode !== 'skip') {
                $buffer .= $line;
            }
            if ($counting !== '') {
                $schema->rawCounts[$counting] += substr_count($line, '),(') + substr_count($line, "),\n(");
            }
            if (str_ends_with(rtrim($line), ';')) {
                if ($mode === 'create') {
                    $schema->addCreate($buffer);
                } elseif ($mode === 'insert') {
                    $schema->addInsert($buffer);
                }
                $mode = '';
                $counting = '';
                $buffer = '';
            }
        }
        if ($schema->tables === []) {
            return null;
        }
        $schema->settle();
        return $schema;
    }

    public static function fromString(string $sql): ?self
    {
        $h = fopen('php://memory', 'w+b');
        fwrite($h, $sql);
        rewind($h);
        $schema = self::fromStream($h);
        fclose($h);
        return $schema;
    }

    private function wantsRows(string $table): bool
    {
        foreach (array_keys(self::KEPT_ROWS) as $name) {
            if (strcasecmp($table, $name) === 0 || str_ends_with(strtolower($table), '_' . $name) || str_ends_with(strtolower($table), $name)) {
                return true;
            }
        }
        return false;
    }

    private function addCreate(string $sql): void
    {
        if (preg_match('~^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(?:\w+`?\.`?)?(\w+)`?\s*\((.*)\)([^)]*);\s*$~is', $sql, $m) !== 1) {
            return;
        }
        $columns = [];
        foreach (self::splitTop($m[2]) as $item) {
            $item = trim($item);
            if ($item === '' || preg_match('~^(PRIMARY|KEY|UNIQUE|INDEX|CONSTRAINT|FULLTEXT|SPATIAL|FOREIGN|CHECK)\b~i', $item) === 1) {
                continue;
            }
            if (preg_match('~^`?(\w+)`?~', $item, $c) === 1) {
                $columns[] = $c[1];
            }
        }
        $this->tables[$m[1]] = $columns;
        if (preg_match('~(?:DEFAULT\s+)?(?:CHARSET|CHARACTER\s+SET)\s*=?\s*(\w+)~i', $m[3], $cs) === 1) {
            $this->charsets[strtolower($cs[1])] = ($this->charsets[strtolower($cs[1])] ?? 0) + 1;
        }
    }

    private function addInsert(string $sql): void
    {
        if (preg_match('~^\s*(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?(?:\w+`?\.`?)?(\w+)`?\s*(\(([^)]*)\))?\s*VALUES\s*~is', $sql, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return;
        }
        $table = $m[1][0];
        $columns = null;
        if (isset($m[3]) && $m[3][1] >= 0) {
            $columns = array_map(static fn(string $c): string => trim($c, " \t\n\r`"), explode(',', $m[3][0]));
        }
        $rest = substr($sql, strlen($m[0][0]));
        foreach (self::tuples($rest) as $values) {
            $this->rows[$table][] = ['columns' => $columns, 'values' => $values];
        }
    }

    /**
     * Splits on commas that are not inside brackets or quotes.
     */
    private static function splitTop(string $s): array
    {
        $out = [];
        $depth = 0;
        $quote = '';
        $start = 0;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== '') {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $out[] = substr($s, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $out[] = substr($s, $start);
        return $out;
    }

    /**
     * Each "(a, 'b', NULL)" group of a VALUES list as a list of scalar strings (null for NULL).
     */
    private static function tuples(string $s): array
    {
        $rows = [];
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && $s[$i] !== '(') {
                if ($s[$i] === ';') {
                    return $rows;
                }
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            $i++;
            $row = [];
            $depth = 0;
            while ($i < $len) {
                while ($i < $len && ctype_space($s[$i])) {
                    $i++;
                }
                if ($i < $len && $s[$i] === "'") {
                    $i++;
                    $val = '';
                    while ($i < $len) {
                        $ch = $s[$i];
                        if ($ch === '\\' && $i + 1 < $len) {
                            $next = $s[$i + 1];
                            $val .= match ($next) { 'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", default => $next };
                            $i += 2;
                            continue;
                        }
                        if ($ch === "'") {
                            if ($i + 1 < $len && $s[$i + 1] === "'") {
                                $val .= "'";
                                $i += 2;
                                continue;
                            }
                            $i++;
                            break;
                        }
                        $val .= $ch;
                        $i++;
                    }
                    $row[] = $val;
                } else {
                    $startTok = $i;
                    while ($i < $len) {
                        $ch = $s[$i];
                        if ($ch === '(') {
                            $depth++;
                        } elseif ($ch === ')') {
                            if ($depth === 0) {
                                break;
                            }
                            $depth--;
                        } elseif ($ch === ',' && $depth === 0) {
                            break;
                        }
                        $i++;
                    }
                    $tok = trim(substr($s, $startTok, $i - $startTok));
                    $row[] = strcasecmp($tok, 'NULL') === 0 ? null : $tok;
                }
                while ($i < $len && ctype_space($s[$i])) {
                    $i++;
                }
                if ($i < $len && $s[$i] === ',') {
                    $i++;
                    continue;
                }
                if ($i < $len && $s[$i] === ')') {
                    $i++;
                    break;
                }
                break;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Works out the table prefix and turns kept rows into plain lists. Values outside KEPT_ROWS are dropped.
     */
    private function settle(?array $known = null): void
    {
        $names = array_keys($this->tables);
        $best = '';
        $bestScore = -1;
        $candidates = [''];
        foreach ($names as $name) {
            if (preg_match('~^(\w*?)configuration$~i', $name, $m) === 1) {
                $candidates[] = $m[1];
            }
        }
        foreach (array_unique($candidates) as $prefix) {
            $score = 0;
            foreach ($names as $name) {
                if ($prefix === '' || str_starts_with($name, $prefix)) {
                    $bare = substr($name, strlen($prefix));
                    if (in_array($bare, ['configuration', 'configuration_group', 'products', 'customers', 'orders', 'admin', 'categories', 'admin_pages'], true)) {
                        $score++;
                    }
                }
            }
            if ($score > $bestScore || ($score === $bestScore && strlen($prefix) > strlen($best))) {
                $best = $prefix;
                $bestScore = $score;
            }
        }
        $this->prefix = $best;

        $tables = [];
        foreach ($this->tables as $name => $columns) {
            $bare = ($best !== '' && str_starts_with($name, $best)) ? substr($name, strlen($best)) : $name;
            $tables[$bare] = $columns;
        }
        ksort($tables, SORT_STRING);
        foreach ($this->rawCounts as $name => $n) {
            $bare = ($best !== '' && str_starts_with($name, $best)) ? substr($name, strlen($best)) : $name;
            $this->counts[$bare] = ($this->counts[$bare] ?? 0) + $n;
        }
        $this->rawCounts = [];
        $kept = [];
        foreach ($this->rows as $name => $list) {
            $bare = ($best !== '' && str_starts_with($name, $best)) ? substr($name, strlen($best)) : $name;
            if (!isset(self::KEPT_ROWS[$bare])) {
                continue;
            }
            $order = $this->tables[$name] ?? $tables[$bare] ?? [];
            foreach ($list as $row) {
                $columns = $row['columns'] ?? $order;
                $item = [];
                foreach (self::KEPT_ROWS[$bare] as $col) {
                    $pos = array_search($col, $columns, true);
                    $item[$col] = ($pos !== false && array_key_exists($pos, $row['values'])) ? (string)$row['values'][$pos] : null;
                }
                $kept[$bare][] = $item;
            }
        }
        foreach ($kept['configuration'] ?? [] as $i => $item) {
            $key = (string)($item['configuration_key'] ?? '');
            if (preg_match(self::STATUS_KEY, $key) === 1 && $item['configuration_value'] !== null) {
                $this->status[$key] = substr((string)$item['configuration_value'], 0, 400);
            }
            unset($kept['configuration'][$i]['configuration_value']);
        }
        $this->tables = $tables;
        $this->rows = $kept;
    }

    public function charset(): string
    {
        if ($this->charsets === []) {
            return '';
        }
        arsort($this->charsets);
        return (string)array_key_first($this->charsets);
    }

    public function settingKeys(): array
    {
        $keys = [];
        foreach ($this->rows['configuration'] ?? [] as $row) {
            if (($row['configuration_key'] ?? '') !== '') {
                $keys[$row['configuration_key']] = [
                    'group' => (string)($row['configuration_group_id'] ?? ''),
                    'title' => (string)($row['configuration_title'] ?? ''),
                ];
            }
        }
        foreach ($this->rows['product_type_layout'] ?? [] as $row) {
            if (($row['configuration_key'] ?? '') !== '') {
                $keys[$row['configuration_key']] = ['group' => 'product_type_layout', 'title' => ''];
            }
        }
        return $keys;
    }

    public function groups(): array
    {
        $groups = [];
        foreach ($this->rows['configuration_group'] ?? [] as $row) {
            $groups[(string)$row['configuration_group_id']] = (string)$row['configuration_group_title'];
        }
        return $groups;
    }

    public function adminPages(): array
    {
        $pages = [];
        foreach ($this->rows['admin_pages'] ?? [] as $row) {
            if (($row['page_key'] ?? '') !== '') {
                $pages[$row['page_key']] = ['main_page' => (string)$row['main_page'], 'menu' => (string)$row['menu_key'], 'language_key' => (string)$row['language_key']];
            }
        }
        return $pages;
    }

    public function toArray(): array
    {
        return ['tables' => $this->tables, 'rows' => $this->rows, 'prefix' => $this->prefix, 'charsets' => $this->charsets, 'counts' => $this->counts, 'status' => $this->status];
    }

    public static function fromArray(array $data): self
    {
        $s = new self();
        $s->tables = (array)($data['tables'] ?? []);
        $s->rows = (array)($data['rows'] ?? []);
        $s->prefix = (string)($data['prefix'] ?? '');
        $s->charsets = (array)($data['charsets'] ?? []);
        $s->counts = array_map('intval', (array)($data['counts'] ?? []));
        $s->status = array_map('strval', (array)($data['status'] ?? []));
        return $s;
    }
}
