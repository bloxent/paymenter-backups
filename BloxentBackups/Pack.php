<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

/**
 * Writes one encrypted file: a tar, packed with gzip, in pieces of 64 KB sealed with libsodium's secretstream (XChaCha20-Poly1305).
 * Nothing is ever written to the disk in the clear.
 */
class Pack
{
    public const string BEGIN = "BXBACK1\n";

    public const int PIECE = 65536;

    /** @var resource */
    private $file;

    private \DeflateContext $zip;

    private string $state;

    private string $wait = '';

    public int $entries = 0;

    public function __construct(string $path, string $key)
    {
        $old = umask(0077);
        $this->file = @fopen($path, 'xb') ?: throw new Refused('The folder for backups cannot be written to.');
        umask($old);
        [$this->state, $head] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $this->zip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        $this->put(self::BEGIN.Key::name($key).$head);
    }

    public function text(string $name, string $text): void
    {
        $this->head($name, strlen($text));
        $this->add($text);
        $this->fill(strlen($text));
    }

    /** False when it is gone or cannot be read: files come and go while a shop runs. */
    public function file(string $name, string $path): bool
    {
        $from = @fopen($path, 'rb');
        if (! $from) {
            return false;
        }
        $size = fstat($from)['size'];
        $this->head($name, $size);
        $left = $size;
        while ($left > 0) {
            // One that gets shorter meanwhile is filled up, one that grows is cut: the next entry has to begin where the first says.
            $part = fread($from, min(262144, $left));
            $part = $part === false || $part === '' ? str_repeat("\0", min(262144, $left)) : $part;
            $this->add($part);
            $left -= strlen($part);
        }
        fclose($from);
        $this->fill($size);

        return true;
    }

    private function head(string $name, int $size): void
    {
        if (strlen($name) > 100) {
            $this->add(self::block('././@LongLink', strlen($name) + 1, 'L').$name."\0");
            $this->fill(strlen($name) + 1);
        }
        $this->add(self::block(substr($name, 0, 100), $size, '0'));
        $this->entries++;
    }

    private static function block(string $name, int $size, string $type): string
    {
        // Above 8 GB the size no longer fits as text.
        $long = $size > 0o77777777777 ? "\x80\0\0\0".pack('J', $size) : sprintf("%011o\0", $size);
        $head = str_pad($name, 100, "\0")."0000600\0"."0000000\0"."0000000\0".$long.sprintf("%011o\0", time()).'        '.$type.str_repeat("\0", 100)."ustar\00000".str_repeat("\0", 247);
        $head = str_pad($head, 512, "\0");

        return substr_replace($head, sprintf("%06o\0 ", array_sum(unpack('C*', $head))), 148, 8);
    }

    private function fill(int $size): void
    {
        $size % 512 && $this->add(str_repeat("\0", 512 - $size % 512));
    }

    private function add(string $bytes): void
    {
        $this->seal(deflate_add($this->zip, $bytes, ZLIB_NO_FLUSH));
    }

    private function seal(string $bytes): void
    {
        $this->wait .= $bytes;
        while (strlen($this->wait) > self::PIECE) {
            $this->put(sodium_crypto_secretstream_xchacha20poly1305_push($this->state, substr($this->wait, 0, self::PIECE)));
            $this->wait = substr($this->wait, self::PIECE);
        }
    }

    private function put(string $bytes): void
    {
        if (@fwrite($this->file, $bytes) !== strlen($bytes)) {
            throw new Refused('There is no room left on the disk.');
        }
    }

    public function close(): void
    {
        $this->add(str_repeat("\0", 1024));
        $this->seal(deflate_add($this->zip, '', ZLIB_FINISH));
        // The last piece says that it is the last: a file that was cut off is noticed.
        $this->put(sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $this->wait, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL));
        fflush($this->file) && (! function_exists('fsync') || fsync($this->file));
        fclose($this->file);
    }
}
