<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Places;

use Paymenter\Extensions\Others\BloxentBackups\Outside;
use Paymenter\Extensions\Others\BloxentBackups\Refused;
use Throwable;

/** With phpseclib 4, that Paymenter brings now, and 3, that it brought before: the one throws where the other says false. */
class Sftp extends Store
{
    /** A file on this machine, not the text itself: the same number in both versions. */
    private const int FILE = 1;

    private static function lib(string $class): string
    {
        foreach (['phpseclib4', 'phpseclib3'] as $lib) {
            if (class_exists("$lib\\$class")) {
                return "$lib\\$class";
            }
        }
        throw new Refused('This Paymenter has no program for SFTP.');
    }

    /** True when it neither said false nor threw. */
    private static function went(callable $do): bool
    {
        try {
            return $do() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    private function open(): object
    {
        $host = $this->is('address');
        $port = (int) ($this->is('port') ?: 22);
        // The same door as for web addresses: not into the own network, unless the owner says so.
        $address = Outside::host($host, $this->inside());
        $kind = self::lib('Net\SFTP');
        try {
            $line = new $kind($address, $port, 20);
            $line->setTimeout(60);
            $theirs = $line->getServerPublicHostKey() ?: throw new Refused('Nobody answered.');
        } catch (Refused $why) {
            throw $why;
        } catch (Throwable) {
            throw new Refused('Nobody answered.');
        }
        $print = 'SHA256:'.rtrim(base64_encode(hash('sha256', base64_decode(explode(' ', $theirs)[1] ?? ''), true)), '=');
        $known = $this->is('print');
        // Checked before a password is sent.
        if ($known !== '' && ! hash_equals($known, $print)) {
            throw new Refused('Another server answers at this address than before. If you set it up anew, empty the field with its fingerprint.');
        }
        try {
            $with = $this->is('password');
            if ($this->is('private') !== '') {
                $with = self::lib('Crypt\PublicKeyLoader')::load($this->is('private'), ...($with === '' ? [] : [$with]));
            }
            $in = $line->login($this->is('user'), $with);
        } catch (Throwable) {
            $in = false;
        }
        $in || throw new Refused('The name, the password or the key is not accepted.');
        if ($known === '' && $this->place->exists) {
            $this->place->update(['config' => ['print' => $print] + $this->place->config]);
        }

        return $line;
    }

    public function put(string $path, string $name, ?callable $beat = null): void
    {
        $line = $this->open();
        $to = $this->path($name);
        $folder = dirname($to);
        if ($folder !== '.' && ! $line->is_dir($folder)) {
            self::went(fn () => $line->mkdir($folder, 0700, true));
        }
        $part = "$to.part";
        $sent = self::went(fn () => $line->put($part, $path, self::FILE, -1, -1, fn () => $beat && $beat())) && self::went(fn () => $line->filesize($part) === filesize($path));
        if (! $sent || ! self::went(fn () => $line->rename($part, $to))) {
            self::went(fn () => $line->delete($part, false));
            throw new Refused('It could not be written there.');
        }
    }

    public function get(string $name, string $path): void
    {
        $line = $this->open();
        self::went(fn () => $line->get($this->path($name), $path)) || throw new Refused('It could not be read there.');
    }

    public function delete(string $name): void
    {
        $line = $this->open();
        $to = $this->path($name);
        $line->file_exists($to) && ! self::went(fn () => $line->delete($to, false)) && throw new Refused('It could not be deleted there.');
    }

    /** A folder with a line in front is one from the root of the machine. */
    private function path(string $name): string
    {
        return (str_starts_with($this->is('folder'), '/') ? '/' : '').$this->at($name);
    }
}
