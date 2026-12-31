<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Places;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Paymenter\Extensions\Others\BloxentBackups\Outside;
use Paymenter\Extensions\Others\BloxentBackups\Refused;
use Throwable;

/** What S3 and WebDAV have in common: files over https. */
abstract class Web extends Store
{
    /** @param array<string, string> $headers */
    protected function ask(string $method, string $url, array $headers = [], ?string $from = null, ?string $to = null): Response
    {
        $file = null;
        try {
            $ask = $this->sign(Outside::to($url, $from || $to ? 14400 : 30, $this->inside(), $to ? PHP_INT_MAX : null), $method, $url, $headers);
            if ($from) {
                $file = fopen($from, 'rb') ?: throw new Refused('The backup cannot be read.');
                $ask = $ask->withBody(\GuzzleHttp\Psr7\Utils::streamFor($file), 'application/octet-stream')->withHeaders(['Content-Length' => (string) filesize($from)]);
            }
            $to && $ask = $ask->sink($to);
            $answer = $ask->send($method, $url);
        } catch (Refused $why) {
            throw $why;
        } catch (Throwable) {
            throw new Refused('Nobody answered.');
        } finally {
            is_resource($file) && fclose($file);
        }

        return $answer;
    }

    /** @param array<string, string> $headers */
    abstract protected function sign(PendingRequest $ask, string $method, string $url, array $headers): PendingRequest;

    protected function good(Response $answer): void
    {
        if (! $answer->successful()) {
            throw new Refused(match ($answer->status()) {
                401, 403 => 'The name or the password is not accepted, or it may not write there.',
                404, 409 => 'The place was not found.',
                413 => 'The file is too large for this place.',
                507 => 'There is no room left at this place.',
                default => 'The place answered with '.$answer->status().'.',
            });
        }
    }

    protected static function path(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }
}
