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
 * Reads a store's database layout with the store's own settings, for a store on this server.
 * Only the database settings are taken from configure.php, as text, and kept in memory.
 */
final class DbReader
{
    private const KEY_COLUMNS = [
        'configuration' => ['configuration_key', 'configuration_group_id', 'configuration_title'],
        'configuration_group' => ['configuration_group_id', 'configuration_group_title'],
        'admin_pages' => ['page_key', 'language_key', 'main_page', 'menu_key'],
        'product_type_layout' => ['configuration_key', 'product_type_id'],
    ];

    public static function settings(string $storeRoot): ?array
    {
        $file = rtrim($storeRoot, '/') . '/includes/configure.php';
        if (!is_file($file) || !is_readable($file) || is_link($file) || filesize($file) > 65536) {
            return null;
        }
        $php = (string)file_get_contents($file);
        $out = [];
        foreach (['DB_SERVER', 'DB_SERVER_USERNAME', 'DB_SERVER_PASSWORD', 'DB_DATABASE', 'DB_PREFIX', 'DB_TYPE'] as $name) {
            $out[$name] = Tree::define($php, $name);
        }
        if ($out['DB_SERVER'] === null || $out['DB_SERVER_USERNAME'] === null || $out['DB_DATABASE'] === null) {
            return null;
        }
        return $out;
    }

    public static function read(array $settings): ?Schema
    {
        if (!extension_loaded('mysqli')) {
            return null;
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = mysqli_init();
        if ($db === false) {
            return null;
        }
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 8);
        $host = (string)$settings['DB_SERVER'];
        $port = null;
        $socket = null;
        if (str_contains($host, ':')) {
            [$host, $tail] = explode(':', $host, 2);
            if (ctype_digit($tail)) {
                $port = (int)$tail;
            } else {
                $socket = $tail;
            }
        }
        if (!@$db->real_connect($host, (string)$settings['DB_SERVER_USERNAME'], (string)$settings['DB_SERVER_PASSWORD'], (string)$settings['DB_DATABASE'], $port, $socket)) {
            return null;
        }
        $prefix = (string)($settings['DB_PREFIX'] ?? '');
        $name = (string)$settings['DB_DATABASE'];
        $schema = new Schema();
        $schema->prefix = $prefix;

        $stmt = $db->prepare('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
        if ($stmt === false || !$stmt->bind_param('s', $name) || !$stmt->execute()) {
            $db->close();
            return null;
        }
        $result = $stmt->get_result();
        while ($result !== false && ($row = $result->fetch_row()) !== null) {
            $bare = ($prefix !== '' && str_starts_with($row[0], $prefix)) ? substr($row[0], strlen($prefix)) : $row[0];
            $schema->tables[$bare][] = $row[1];
        }
        $stmt->close();

        $stmt = $db->prepare('SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
        if ($stmt !== false && $stmt->bind_param('s', $name) && $stmt->execute()) {
            $result = $stmt->get_result();
            while ($result !== false && ($row = $result->fetch_row()) !== null) {
                $bare = ($prefix !== '' && str_starts_with((string)$row[0], $prefix)) ? substr((string)$row[0], strlen($prefix)) : (string)$row[0];
                $schema->counts[$bare] = (int)$row[1];
            }
            $stmt->close();
        }
        if (isset($schema->tables['configuration'])) {
            $result = $db->query("SELECT `configuration_key`, `configuration_value` FROM `" . str_replace('`', '', $prefix . 'configuration') . "` WHERE `configuration_key` LIKE '%\\_STATUS' OR `configuration_key` LIKE '%\\_INSTALLED'");
            while ($result instanceof \mysqli_result && ($row = $result->fetch_row()) !== null) {
                if (preg_match(Schema::STATUS_KEY, (string)$row[0]) === 1) {
                    $schema->status[(string)$row[0]] = substr((string)$row[1], 0, 400);
                }
            }
        }

        $stmt = $db->prepare('SELECT TABLE_COLLATION, COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? GROUP BY TABLE_COLLATION');
        if ($stmt !== false && $stmt->bind_param('s', $name) && $stmt->execute()) {
            $result = $stmt->get_result();
            while ($result !== false && ($row = $result->fetch_row()) !== null) {
                $charset = strtolower(explode('_', (string)$row[0])[0]);
                $schema->charsets[$charset] = ($schema->charsets[$charset] ?? 0) + (int)$row[1];
            }
            $stmt->close();
        }

        foreach (self::KEY_COLUMNS as $table => $columns) {
            if (!isset($schema->tables[$table])) {
                continue;
            }
            $have = array_values(array_intersect($columns, $schema->tables[$table]));
            if ($have === []) {
                continue;
            }
            $sql = 'SELECT `' . implode('`, `', $have) . '` FROM `' . str_replace('`', '', $prefix . $table) . '`';
            $result = $db->query($sql);
            while ($result instanceof \mysqli_result && ($row = $result->fetch_assoc()) !== null) {
                $item = [];
                foreach ($columns as $col) {
                    $item[$col] = isset($row[$col]) ? (string)$row[$col] : null;
                }
                $schema->rows[$table][] = $item;
            }
        }
        $db->close();
        ksort($schema->tables, SORT_STRING);
        return $schema;
    }
}
