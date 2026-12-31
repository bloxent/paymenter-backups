<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Places;

use Illuminate\Http\Client\PendingRequest;

class Dav extends Web
{
    private function url(string $path): string
    {
        return rtrim($this->is('address'), '/').'/'.self::path($path);
    }

    public function put(string $path, string $name, ?callable $beat = null): void
    {
        $made = '';
        foreach (array_filter(explode('/', $this->folder()), fn (string $one): bool => $one !== '') as $one) {
            // It says 405 when the folder is already there.
            $this->ask('MKCOL', $this->url($made = ltrim("$made/$one", '/')));
        }
        $this->good($this->ask('PUT', $this->url($this->at($name)), from: $path));
    }

    public function get(string $name, string $path): void
    {
        $this->good($this->ask('GET', $this->url($this->at($name)), to: $path));
    }

    public function delete(string $name): void
    {
        $answer = $this->ask('DELETE', $this->url($this->at($name)));
        $answer->status() === 404 || $this->good($answer);
    }

    protected function sign(PendingRequest $ask, string $method, string $url, array $headers): PendingRequest
    {
        return $ask->withBasicAuth($this->is('user'), $this->is('password'));
    }
}
