<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** The key of the backups. Without it nobody can open one: not a thief, and not the owner either. */
class Key
{
    private const string TABLE = 'ext_bloxent_backups_keys';

    public static function now(): string
    {
        $read = fn (): ?string => ($kept = DB::table(self::TABLE)->latest('id')->value('key')) ? base64_decode(Crypt::decryptString($kept)) : null;

        return $read() ?? Cache::lock('bxbackups:key', 10)->block(8, function () use ($read): string {
            if ($key = $read()) {
                return $key;
            }
            DB::table(self::TABLE)->insert(['key' => Crypt::encryptString(base64_encode($key = random_bytes(32))), 'created_at' => now(), 'updated_at' => now()]);

            return $key;
        });
    }

    /** Eight groups to write down, and a ninth that notices a slip of the pen. */
    public static function written(string $key): string
    {
        return strtoupper(implode('-', [...str_split(bin2hex($key), 8), self::sum($key)]));
    }

    public static function read(string $written): string
    {
        $hex = strtolower(preg_replace('/[^0-9a-f]/i', '', $written) ?? '');
        if (strlen($hex) !== 72 || ! hash_equals(self::sum($key = hex2bin(substr($hex, 0, 64))), substr($hex, 64))) {
            throw new Refused('This is not a whole key. It has nine groups of eight signs.');
        }

        return $key;
    }

    private static function sum(string $key): string
    {
        return substr(hash('sha256', "bxbackup-sum$key"), 0, 8);
    }

    /** Stands in front of every backup, so a wrong key is told from a damaged file. */
    public static function name(string $key): string
    {
        return substr(hash('sha256', "bxbackup-name$key"), 0, 8);
    }

    public static function isKept(): bool
    {
        return DB::table(self::TABLE)->latest('id')->value('kept_at') !== null;
    }

    public static function kept(): void
    {
        self::now();
        DB::table(self::TABLE)->whereNull('kept_at')->update(['kept_at' => Carbon::now()]);
    }
}
