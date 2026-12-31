<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;

/** The database as SQL that mariadb and mysql understand, one statement on each line. No other program is needed. */
class Dump
{
    /** Their rows are worth nothing tomorrow. */
    private const array EMPTY = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'user_sessions'];

    /** A second connection, that sees the database as it is at one moment and does not take whole tables into the memory. */
    public static function connection(?string $database = null): Connection
    {
        $now = DB::connection();
        if (! in_array($now->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new Refused('Only MariaDB and MySQL can be saved.');
        }
        $config = $now->getConfig();
        unset($config['name'], $config['url']);
        $config['database'] = $database ?? $now->getDatabaseName();
        $config['strict'] = false;
        $config['options'] = array_replace($config['options'] ?? [], [PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false, PDO::ATTR_PERSISTENT => false]);
        config(['database.connections.bxbackups' => $config]);
        DB::purge('bxbackups');
        $new = DB::connection('bxbackups');
        // The same hour on both ways, whatever the clock of the server says, and every value is allowed back in.
        $new->getPdo()->exec("SET NAMES utf8mb4, time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO', foreign_key_checks = 0, unique_checks = 0");
        rescue(fn () => $new->getPdo()->exec('SET SESSION net_write_timeout = 600, net_read_timeout = 600, wait_timeout = 28800'), report: false);

        return $new;
    }

    /** @return list<string> */
    public static function tables(Connection $db): array
    {
        return array_values(array_map(fn (object $one): string => $one->n, array_filter($db->select("select table_name n from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE' order by table_name"), fn (object $one): bool => ! preg_match('/^bx[ro]_\d{4}$/', $one->n))));
    }

    /** The table without its keys to other tables, and those keys. @return array{string, list<string>} */
    public static function shape(Connection $db, string $table): array
    {
        $lines = explode("\n", ((array) $db->select('show create table '.self::name($table))[0])['Create Table']);
        $keys = [];
        foreach ($lines as $at => $line) {
            if (preg_match('/^\s*CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY /', $line)) {
                $keys[] = trim(rtrim($line, ','));
                unset($lines[$at]);
            }
        }
        $lines = array_values($lines);
        $last = count($lines) - 2;
        $lines[$last] = rtrim($lines[$last], ',');

        return [implode(' ', array_map(trim(...), $lines)), $keys];
    }

    public static function name(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * @param  callable(string $name, string $sql): void  $write
     * @param  list<string>|null  $only
     * @return array<string, int> how many rows each table has
     */
    public static function write(Connection $db, callable $write, ?array $only = null, int $part = 2097152): array
    {
        $pdo = $db->getPdo();
        $tables = $only ?? self::tables($db);
        $number = 0;
        $file = function (string $of, string $sql) use (&$number, $write): void {
            $write(sprintf('database/%05d-%s.sql', $number++, preg_replace('/[^\w-]/', '_', $of)), $sql);
        };
        $file('begin', "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET foreign_key_checks = 0;\nSET unique_checks = 0;\n");
        $keys = '';
        $shapes = [];
        foreach ($tables as $table) {
            [$shapes[$table], $links] = self::shape($db, $table);
            $keys .= $links === [] ? '' : 'ALTER TABLE '.self::name($table).' ADD '.implode(', ADD ', $links).";\n";
        }
        $kinds = [];
        foreach ($db->select('select table_name t, column_name c, data_type d, extra e from information_schema.columns where table_schema = database() order by table_name, ordinal_position') as $one) {
            // A column that is worked out from others cannot be written.
            if (! preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $one->e)) {
                $kinds[$one->t][$one->c] = match (true) {
                    in_array($one->d, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'year'], true) => 'number',
                    in_array($one->d, ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point'], true) => 'bytes',
                    default => 'text',
                };
            }
        }
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $counts = [];
        try {
            foreach ($tables as $table) {
                $sql = $shapes[$table].";\n";
                $counts[$table] = 0;
                if (! in_array($table, self::EMPTY, true)) {
                    $columns = array_keys($kinds[$table]);
                    $as = array_values($kinds[$table]);
                    $begin = 'INSERT INTO '.self::name($table).' ('.implode(', ', array_map(self::name(...), $columns)).') VALUES ';
                    $rows = $pdo->query('SELECT '.implode(', ', array_map(self::name(...), $columns)).' FROM '.self::name($table));
                    $many = 0;
                    $line = '';
                    $end = function () use (&$line, &$many, &$sql, $begin): void {
                        $many && $sql .= "$begin$line /*$many*/;\n";
                        [$line, $many] = ['', 0];
                    };
                    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                        foreach ($row as $at => $value) {
                            $row[$at] = match (true) {
                                $value === null => 'NULL',
                                $as[$at] === 'number' && is_numeric($value) => (string) $value,
                                $as[$at] === 'bytes' => $value === '' ? "''" : '0x'.bin2hex((string) $value),
                                default => $pdo->quote((string) $value),
                            };
                        }
                        $line .= ($many ? ',' : '').'('.implode(',', $row).')';
                        $many++;
                        $counts[$table]++;
                        if ($many >= 500 || strlen($line) > 524288) {
                            $end();
                        }
                        if (strlen($sql) > $part) {
                            $file($table, $sql);
                            $sql = '';
                        }
                    }
                    $end();
                    $rows->closeCursor();
                }
                $sql !== '' && $file($table, $sql);
            }
        } finally {
            rescue(fn () => $pdo->exec('ROLLBACK'), report: false);
        }
        $file('keys', $keys."SET foreign_key_checks = 1;\nSET unique_checks = 1;\n");

        return $counts;
    }
}
