<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Console;

use Illuminate\Console\Command;
use Paymenter\Extensions\Others\BloxentBackups\Key;
use Paymenter\Extensions\Others\BloxentBackups\Make;
use Paymenter\Extensions\Others\BloxentBackups\Refused;
use Paymenter\Extensions\Others\BloxentBackups\Unpack;

class Backup extends Command
{
    protected $signature = 'bloxent:backup {--due : Only what is due now, for the clock} {--check= : Reads a file to its end and says whether it is whole}';

    protected $description = 'Makes a backup of the shop: the database and the files, encrypted, in one file';

    public function handle(): int
    {
        if ($file = $this->option('check')) {
            try {
                $key = Key::now();
                try {
                    $found = Unpack::check($file, $key);
                } catch (Refused $why) {
                    if (! str_contains($why->getMessage(), 'another key')) {
                        throw $why;
                    }
                    $found = Unpack::check($file, Key::read((string) $this->secret('This file has another key. Which one?')));
                }
                $this->info('Whole. Made '.$found['about']['made'].', '.count($found['end']['tables']).' tables, '.array_sum($found['end']['tables']).' rows, '.$found['end']['files'].' files.');

                return self::SUCCESS;
            } catch (Refused $why) {
                $this->error($why->getMessage());

                return self::FAILURE;
            }
        }
        if ($this->option('due')) {
            Make::work();

            return self::SUCCESS;
        }
        $run = Make::begin('hand');
        Make::run($run);
        $run->refresh();
        $run->state === 'good' ? $this->info("Whole and checked: {$run->path()}") : $this->error((string) $run->problem);

        return $run->state === 'good' ? self::SUCCESS : self::FAILURE;
    }
}
