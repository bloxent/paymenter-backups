<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Places;

use Illuminate\Http\Client\PendingRequest;
use Paymenter\Extensions\Others\BloxentBackups\Refused;

/** Any storage that speaks S3, signed with AWS Signature Version 4. */
class S3 extends Web
{
    /** The most one upload may have; every storage takes at least this. */
    private const int MOST = 5_000_000_000;

    private function url(string $name): string
    {
        return rtrim($this->is('address'), '/').'/'.self::path($this->is('bucket').'/'.$this->at($name));
    }

    public function put(string $path, string $name, ?callable $beat = null): void
    {
        filesize($path) > self::MOST && throw new Refused('Above 5 GB this place cannot take a backup. Use WebDAV or SFTP.');
        $this->good($this->ask('PUT', $this->url($name), from: $path));
    }

    public function get(string $name, string $path): void
    {
        $this->good($this->ask('GET', $this->url($name), to: $path));
    }

    public function delete(string $name): void
    {
        $answer = $this->ask('DELETE', $this->url($name));
        $answer->status() === 404 || $this->good($answer);
    }

    protected function sign(PendingRequest $ask, string $method, string $url, array $headers): PendingRequest
    {
        return $ask->withHeaders(self::signature($method, $url, $this->is('user'), $this->is('password'), $this->is('region') ?: 'us-east-1', gmdate('Ymd\THis\Z')));
    }

    /** @return array<string, string> */
    public static function signature(string $method, string $url, string $user, string $secret, string $region, string $time, string $sum = 'UNSIGNED-PAYLOAD'): array
    {
        $parts = parse_url($url);
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $day = substr($time, 0, 8);
        $names = 'host;x-amz-content-sha256;x-amz-date';
        $asked = implode("\n", [$method, $parts['path'] ?? '/', $parts['query'] ?? '', "host:$host", "x-amz-content-sha256:$sum", "x-amz-date:$time", '', $names, $sum]);
        $scope = "$day/$region/s3/aws4_request";
        $key = "AWS4$secret";
        foreach ([$day, $region, 's3', 'aws4_request'] as $one) {
            $key = hash_hmac('sha256', $one, $key, true);
        }
        $sign = hash_hmac('sha256', "AWS4-HMAC-SHA256\n$time\n$scope\n".hash('sha256', $asked), $key);

        return ['x-amz-content-sha256' => $sum, 'x-amz-date' => $time, 'Authorization' => "AWS4-HMAC-SHA256 Credential=$user/$scope,SignedHeaders=$names,Signature=$sign"];
    }
}
