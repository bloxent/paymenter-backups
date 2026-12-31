<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Others\BloxentBackups\Key;
use Paymenter\Extensions\Others\BloxentBackups\Load;
use Paymenter\Extensions\Others\BloxentBackups\Make;
use Paymenter\Extensions\Others\BloxentBackups\Refused;
use Paymenter\Extensions\Others\BloxentBackups\Unpack;
use Throwable;

class Restore extends Command
{
    protected $signature = 'bloxent:restore {file : The backup} {--code : Also bring back extensions and themes} {--only-files : Leave the database as it is} {--only-database : Leave the files as they are} {--no-backup : Do not save the present state first} {--force : Do not ask}';

    protected $description = 'Brings the shop back from a backup';

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        $file = is_file($file) ? (string) realpath($file) : Make::folder().'/'.basename($file);
        $down = false;
        try {
            $key = $this->key($file);
            $this->line('Reading the backup to its end');
            $found = Unpack::check($file, $key);
            $this->info('It is whole. Made '.$found['about']['made'].' from '.$found['about']['shop'].', '.count($found['end']['tables']).' tables, '.$found['end']['files'].' files.');
            if (! $this->option('force') && ! $this->confirm('Everything that happened in this shop since then is lost: orders, payments, customers. Go on?')) {
                return self::FAILURE;
            }
            if (! $this->option('no-backup')) {
                $this->line('Saving the present state first');
                $before = Make::folder().'/before-'.now()->format('Y-m-d-His').'.bxb';
                // With the key of the backup: that one is in the shop afterwards, and it is the one written down.
                Make::pack($before, $key);
                Unpack::check($before, $key);
                $this->info("The way back from here: $before");
            }
            $this->callSilently('down');
            $down = true;
            $load = new Load($file, $key, fn (string $what) => $this->line("  $what", verbosity: 'v'));
            // Files first: they can be read again, and the database changes in one step at the end.
            $files = $this->option('only-database') ? ['files' => 0, 'key' => null] : $load->files((bool) $this->option('code'));
            if (! $this->option('only-files')) {
                $done = $load->database();
                $this->info("$done[tables] tables with $done[rows] rows are back.");
                $done['left'] !== [] && $this->warn('Newer than the backup and left as they are: '.implode(', ', $done['left']).'. Turn the extension they belong to off and on again.');
                if ($files['key'] !== null) {
                    match (Load::appKey($files['key'])) {
                        'changed' => $this->info('APP_KEY in .env is the one of the backup now. Restart the shop and its workers.'),
                        'by hand' => $this->warn('APP_KEY in .env has to be the one of the backup, but .env cannot be written to. It stands in the .env inside the backup; tools/open.php opens it.'),
                        default => null,
                    };
                }
            }
            $files['files'] && $this->info("$files[files] files are back.");
            DB::purge();
            $this->callSilently('optimize:clear');
            $this->callSilently('queue:restart');
            $this->info('Your shop is back. If it is a newer version of Paymenter than in the backup, run: php artisan migrate');

            return self::SUCCESS;
        } catch (Refused $why) {
            $this->error($why->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->error('It broke off, and the database is as it was before. '.mb_substr($e->getMessage(), 0, 300));
        } finally {
            $down && $this->callSilently('up');
        }

        return self::FAILURE;
    }

    /** The one of this shop, or the one that was written down. */
    private function key(string $file): string
    {
        $head = @file_get_contents($file, length: 16);
        if ($head === false) {
            throw new Refused('The backup cannot be read.');
        }
        try {
            $own = Key::now();
        } catch (Throwable) {
            $own = null;
        }

        return $own !== null && substr($head, 8) === Key::name($own) ? $own : Key::read((string) $this->secret('The key you wrote down'));
    }
}
