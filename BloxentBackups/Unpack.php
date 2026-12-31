<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

/** Reads what Pack wrote, piece by piece. A single changed bit or a missing end stops it. */
class Unpack
{
    /**
     * @param  callable(string $name, int $size): (?callable(string $bytes, bool $end): void)  $entry  null when the entry is not wanted
     */
    public static function each(string $path, string $key, callable $entry): void
    {
        $file = @fopen($path, 'rb') ?: throw new Refused('The backup cannot be read.');
        $begin = (string) fread($file, 16 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (strlen($begin) !== 16 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES || ! str_starts_with($begin, Pack::BEGIN)) {
            throw new Refused('This file is not a backup of a shop.');
        }
        if (substr($begin, 8, 8) !== Key::name($key)) {
            throw new Refused('This backup was made with another key.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($begin, 16), $key);
        $zip = inflate_init(ZLIB_ENCODING_GZIP);
        $tar = self::tar($entry);
        $last = false;
        while (! feof($file)) {
            $piece = '';
            while (strlen($piece) < Pack::PIECE + 17 && ! feof($file)) {
                $piece .= fread($file, Pack::PIECE + 17 - strlen($piece));
            }
            if ($piece === '') {
                break;
            }
            $open = $last ? false : @sodium_crypto_secretstream_xchacha20poly1305_pull($state, $piece);
            if ($open === false) {
                throw new Refused('The backup is damaged.');
            }
            $last = $open[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            // In small bites, so that well packed zeros do not fill the memory.
            foreach (str_split($open[0], 8192) as $bite) {
                $plain = @inflate_add($zip, $bite);
                $plain === false && throw new Refused('The backup is damaged.');
                $plain !== '' && $tar->send($plain);
            }
        }
        fclose($file);
        $tar->send(null);
        if (! $last || ! $tar->getReturn()) {
            throw new Refused('The end of the backup is missing.');
        }
    }

    /** Takes bytes and gives entries. */
    private static function tar(callable $entry): \Generator
    {
        $run = (function () use ($entry): \Generator {
            $wait = '';
            $long = null;
            $done = false;
            $more = function (int $need) use (&$wait): \Generator {
                while (strlen($wait) < $need) {
                    $new = yield;
                    if ($new === null) {
                        return false;
                    }
                    $wait .= $new;
                }

                return true;
            };
            while (true) {
                if (! yield from $more(512)) {
                    return $done;
                }
                $head = substr($wait, 0, 512);
                $wait = substr($wait, 512);
                if ($head === str_repeat("\0", 512)) {
                    $done = true;

                    continue;
                }
                $size = $head[124] === "\x80" ? unpack('J', substr($head, 128, 8))[1] : (int) octdec(trim(substr($head, 124, 12), "\0 "));
                $name = $long ?? rtrim(substr($head, 0, 100), "\0");
                $isLong = $head[156] === 'L';
                $long = null;
                $take = $isLong ? null : $entry($name, $size);
                $left = $size;
                $title = '';
                while ($left > 0) {
                    if ($wait === '' && ! yield from $more(1)) {
                        return false;
                    }
                    $part = substr($wait, 0, $left);
                    $wait = substr($wait, strlen($part));
                    $left -= strlen($part);
                    $isLong ? $title .= $part : ($take && $take($part, false));
                }
                $isLong ? $long = rtrim($title, "\0") : ($take && $take('', true));
                if ($size % 512) {
                    if (! yield from $more(512 - $size % 512)) {
                        return false;
                    }
                    $wait = substr($wait, 512 - $size % 512);
                }
            }
        })();
        $run->current();

        return $run;
    }

    /** Reads a backup to its end and counts. @return array{about: array<string, mixed>, end: array<string, mixed>} */
    public static function check(string $path, string $key, ?callable $beat = null): array
    {
        $texts = ['about.json' => '', 'end.json' => ''];
        $rows = [];
        $files = 0;
        self::each($path, $key, function (string $name) use (&$texts, &$rows, &$files, $beat): ?callable {
            $beat && $beat();
            if (isset($texts[$name])) {
                return function (string $bytes) use ($name, &$texts): void {
                    $texts[$name] .= $bytes;
                };
            }
            if (str_starts_with($name, 'database/')) {
                return Lines::of(function (string $line) use (&$rows): void {
                    // Every line with rows says at its end how many it has.
                    if (preg_match('/^INSERT INTO `((?:[^`]|``)+)`/', $line, $m) && preg_match('~/\*(\d+)\*/;$~', $line, $n)) {
                        $rows[str_replace('``', '`', $m[1])] = ($rows[str_replace('``', '`', $m[1])] ?? 0) + (int) $n[1];
                    }
                });
            }
            $files++;

            return null;
        });
        $about = json_decode($texts['about.json'], true);
        $end = json_decode($texts['end.json'], true);
        if (! is_array($about) || ! is_array($end) || ($about['format'] ?? null) !== 1) {
            throw new Refused('The backup is not whole.');
        }
        foreach ($end['tables'] ?? [] as $table => $many) {
            if (($rows[$table] ?? 0) !== $many) {
                throw new Refused("The backup is not whole: $table.");
            }
        }
        if ($files !== ($end['files'] ?? -1)) {
            throw new Refused('The backup is not whole: files are missing.');
        }

        return ['about' => $about, 'end' => $end];
    }
}
