<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * The way back. Everything is read into new tables beside the ones in use; only when all of it is there do they change places, in one step.
 * If something breaks before that, the shop is as it was.
 */
class Load
{
    /** The list of backups on this machine is about the files that lie here now, not about those of then. */
    private const string OWN = 'ext_bloxent_backups_runs';

    public function __construct(private readonly string $path, private readonly string $key, private $say) {}

    /** @return array{tables: int, rows: int, left: list<string>} */
    public function database(?string $into = null): array
    {
        $db = Dump::connection($into);
        $pdo = $db->getPdo();
        $run = fn (string $sql) => $pdo->exec($sql);
        $this->sweep($db);
        $own = in_array(self::OWN, Dump::tables($db), true) ? self::OWN : null;
        $new = $keys = [];
        $rows = 0;
        $swapped = false;
        $old = $oldKeys = [];
        try {
            Unpack::each($this->path, $this->key, function (string $name) use (&$new, &$keys, &$rows, $run, $own): ?callable {
                if (! str_starts_with($name, 'database/')) {
                    return null;
                }

                return Lines::of(function (string $line) use (&$new, &$keys, &$rows, $run, $own): void {
                    if (! preg_match('/^(CREATE TABLE|INSERT INTO|ALTER TABLE) `((?:[^`]|``)+)`/', $line, $m)) {
                        return;
                    }
                    $table = str_replace('``', '`', $m[2]);
                    if ($table === $own) {
                        return;
                    }
                    if ($m[1] === 'ALTER TABLE') {
                        $keys[$table] = $line;

                        return;
                    }
                    if ($m[1] === 'CREATE TABLE') {
                        $new[$table] = sprintf('bxr_%04d', count($new));
                        ($this->say)($table);
                    }
                    $run("$m[1] `".($new[$table] ?? throw new Refused("The backup is not whole: $table.")).'`'.substr($line, strlen($m[0])));
                    $rows += preg_match('~/\*(\d+)\*/;$~', $line, $n) ? (int) $n[1] : 0;
                });
            });
            $new === [] && throw new Refused('There is no database in this backup.');

            // Keys to other tables have names that may exist only once, so those in use have to go first.
            $there = Dump::tables($db);
            foreach ($there as $table) {
                [, $links] = Dump::shape($db, $table);
                foreach ($links as $link) {
                    preg_match('/^CONSTRAINT (`(?:[^`]|``)+`)/', $link, $m);
                    // Those between tables that stay are left alone.
                    if (isset($new[$table]) || (preg_match('/ REFERENCES (`(?:[^`]|``)+`)/', $link, $to) && isset($new[str_replace('``', '`', substr($to[1], 1, -1))]))) {
                        $oldKeys[$table][$m[1]] = $link;
                    }
                }
            }
            ($this->say)('The new tables take their places');
            foreach ($oldKeys as $table => $links) {
                $run('ALTER TABLE '.Dump::name($table).' DROP FOREIGN KEY '.implode(', DROP FOREIGN KEY ', array_keys($links)));
            }
            $moves = [];
            foreach ($new as $table => $as) {
                if (in_array($table, $there, true)) {
                    $old[$table] = str_replace('bxr_', 'bxo_', $as);
                    $moves[] = Dump::name($table)." TO `$old[$table]`";
                }
                $moves[] = "`$as` TO ".Dump::name($table);
            }
            $run('RENAME TABLE '.implode(', ', $moves));
            $swapped = true;
            foreach ($keys as $line) {
                $run($line);
            }
            $left = array_values(array_diff($there, array_keys($new), [$own]));
            foreach ($left as $table) {
                isset($oldKeys[$table]) && $run('ALTER TABLE '.Dump::name($table).' ADD '.implode(', ADD ', $oldKeys[$table]));
            }
        } catch (Throwable $e) {
            $this->back($db, $swapped, $new, $old, $oldKeys, $keys);
            throw $e;
        }
        $this->sweep($db);
        DB::purge('bxbackups');

        return ['tables' => count($new), 'rows' => $rows, 'left' => $left];
    }

    /** Everything as it was before. */
    private function back(Connection $db, bool $swapped, array $new, array $old, array $oldKeys, array $keys): void
    {
        $try = fn (string $sql) => rescue(fn () => $db->getPdo()->exec($sql));
        if ($swapped) {
            foreach (array_keys($keys) as $table) {
                preg_match_all('/CONSTRAINT (`(?:[^`]|``)+`) FOREIGN KEY/', $keys[$table], $names);
                foreach ($names[1] as $name) {
                    rescue(fn () => $db->getPdo()->exec('ALTER TABLE '.Dump::name($table)." DROP FOREIGN KEY $name"), report: false);
                }
            }
            $moves = [];
            foreach ($new as $table => $as) {
                $moves[] = Dump::name($table)." TO `$as`";
                isset($old[$table]) && $moves[] = "`$old[$table]` TO ".Dump::name($table);
            }
            $try('RENAME TABLE '.implode(', ', $moves));
        }
        foreach ($oldKeys as $table => $links) {
            foreach ($links as $link) {
                rescue(fn () => $db->getPdo()->exec('ALTER TABLE '.Dump::name($table)." ADD $link"), report: false);
            }
        }
        // Only the new ones: should the way back have failed, the old tables are still there.
        foreach ($new as $as) {
            $try("DROP TABLE IF EXISTS `$as`");
        }
    }

    /** What an earlier try left behind. */
    private function sweep(Connection $db): void
    {
        foreach ($db->select("select table_name n from information_schema.tables where table_schema = database() and table_name regexp '^bx[ro]_[0-9]{4}$'") as $one) {
            $db->getPdo()->exec("DROP TABLE IF EXISTS `$one->n`");
        }
    }

    /** Files go into a folder beside first and then to their places. @return array{files: int, key: ?string} */
    public function files(bool $code = false, ?string $to = null): array
    {
        $to ??= base_path();
        $beside = Make::folder().'/back-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($beside, 0700);
        $wanted = $code ? '~^files/(storage/(?:app/|oauth-)|extensions/|themes/)~' : '~^files/storage/(?:app/|oauth-)~';
        $all = [];
        $env = '';
        try {
            Unpack::each($this->path, $this->key, function (string $name) use (&$all, &$env, $beside, $wanted): ?callable {
                if ($name === 'files/.env') {
                    return function (string $bytes) use (&$env): void {
                        $env .= $bytes;
                    };
                }
                if (! preg_match($wanted, $name) || preg_match('~(^|/)\.\.?(/|$)|[\\\\\x00-\x1f]~', $name)) {
                    return null;
                }
                $file = fopen($beside.'/'.count($all), 'xb') ?: throw new Refused('The folder for backups cannot be written to.');
                $all[] = substr($name, 6);

                return function (string $bytes, bool $end) use ($file): void {
                    $bytes !== '' && fwrite($file, $bytes) !== strlen($bytes) && throw new Refused('There is no room left on the disk.');
                    $end && fclose($file);
                };
            });
            // First looked at, then written: either all of them can be put back, or none is touched.
            $write = $locked = [];
            foreach ($all as $at => $name) {
                $goal = "$to/$name";
                for ($folder = dirname($goal); ! is_dir($folder); $folder = dirname($folder));
                // Never through a link to somewhere else.
                if (! str_starts_with(realpath($folder).'/', realpath($to).'/')) {
                    continue;
                }
                if (is_file($goal) && ! is_link($goal) && filesize($goal) === filesize("$beside/$at") && hash_file('xxh128', $goal) === hash_file('xxh128', "$beside/$at")) {
                    continue;
                }
                is_writable(is_file($goal) && ! is_link($goal) ? $goal : $folder) ? $write[$at] = $goal : $locked[] = $name;
            }
            if ($locked !== []) {
                throw new Refused(count($locked).' files belong to another user and cannot be written, the first is '.$locked[0].'. Nothing was changed. Give them to the user of the web server first, or run this as their owner.');
            }
            foreach ($write as $at => $goal) {
                File::ensureDirectoryExists(dirname($goal));
                is_link($goal) && unlink($goal);
                copy("$beside/$at", $goal) || throw new Refused("This file could not be written: $goal");
                str_contains($goal, 'oauth-private') && chmod($goal, 0600);
            }
        } finally {
            File::deleteDirectory($beside);
        }

        return ['files' => count($all), 'key' => preg_match('/^APP_KEY=["\']?([^"\'\s]+)/m', $env, $m) ? $m[1] : null];
    }

    /** Passwords and settings in the database are locked with the key of the shop they come from. */
    public static function appKey(string $key, ?string $file = null): string
    {
        $file ??= base_path('.env');
        $now = is_file($file) ? (string) file_get_contents($file) : '';
        if (preg_match('/^APP_KEY=["\']?([^"\'\s]*)/m', $now, $m) && $m[1] === $key) {
            return 'same';
        }
        if ($now === '' || ! is_writable($file)) {
            return 'by hand';
        }
        $line = "APP_KEY=$key";
        // The one until now stays readable: what was locked with it can still be opened.
        $before = isset($m[1]) && $m[1] !== '' ? $m[1] : null;
        $now = $before === null && ! preg_match('/^APP_KEY=/m', $now) ? rtrim($now)."\n$line\n" : preg_replace_callback('/^APP_KEY=.*$/m', fn (): string => $line, $now);
        if ($before !== null && ! preg_match('/^APP_PREVIOUS_KEYS=.*'.preg_quote($before, '/').'/m', $now)) {
            $now = preg_match('/^APP_PREVIOUS_KEYS=(.*)$/m', $now, $p) ? preg_replace_callback('/^APP_PREVIOUS_KEYS=.*$/m', fn (): string => 'APP_PREVIOUS_KEYS='.trim(trim($p[1], "\"' ").",$before", ','), $now) : rtrim($now)."\nAPP_PREVIOUS_KEYS=$before\n";
        }

        return file_put_contents($file, $now) === false ? 'by hand' : 'changed';
    }
}
