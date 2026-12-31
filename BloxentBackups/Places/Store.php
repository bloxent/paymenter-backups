<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Places;

use Paymenter\Extensions\Others\BloxentBackups\Models\Place;
use Paymenter\Extensions\Others\BloxentBackups\Refused;

/** Somewhere away from the shop. Files are encrypted before they get here. */
abstract class Store
{
    public function __construct(protected readonly Place $place) {}

    protected function is(string $key): string
    {
        return trim((string) ($this->place->config[$key] ?? ''));
    }

    protected function inside(): bool
    {
        return (bool) ($this->place->config['inside'] ?? false);
    }

    protected function folder(): string
    {
        $folder = trim(str_replace('\\', '/', $this->is('folder')), '/ ');
        if (preg_match('~(^|/)\.\.?(/|$)|[\x00-\x1f]~', $folder)) {
            throw new Refused('This folder cannot be used.');
        }

        return $folder;
    }

    protected function at(string $name): string
    {
        return ltrim($this->folder().'/'.basename($name), '/');
    }

    abstract public function put(string $path, string $name, ?callable $beat = null): void;

    abstract public function get(string $name, string $path): void;

    abstract public function delete(string $name): void;

    /** Writes a small file, reads it again and takes it away. */
    public function try(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bxb');
        $back = "$file.back";
        try {
            file_put_contents($file, $text = 'A test of your shop '.bin2hex(random_bytes(8)));
            $this->put($file, $name = 'test-'.bin2hex(random_bytes(4)).'.txt');
            $this->get($name, $back);
            @file_get_contents($back) === $text || throw new Refused('The file came back different.');
            $this->delete($name);
        } finally {
            @unlink($file);
            @unlink($back);
        }
    }
}
