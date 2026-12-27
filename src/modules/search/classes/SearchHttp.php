<?php

namespace Quanta\Common;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/SearchTransport.php';

final class SearchHttp implements SearchTransport
{
    public function __construct(private string $origin, private string $apiKey = '')
    {
        // Only a configured origin. Never attach a credential to a redirected request.
        $this->origin = rtrim($origin, '/');
        if (
            !preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?$~D', $this->origin)
            && !preg_match('~^http://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$~D', $this->origin)
        ) {
            throw new InvalidArgumentException('Use an HTTPS Elasticsearch origin or local loopback HTTP.');
        }
        if (preg_match('/[[:cntrl:]]/', $apiKey)) {
            throw new InvalidArgumentException('Invalid Elasticsearch API key.');
        }
    }

    public function send(string $method, string $path, string $body = '', bool $bulk = false): array
    {
        $headers = ['Content-Type: application/' . ($bulk ? 'x-ndjson' : 'json')];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: ApiKey ' . $this->apiKey;
        }
        $curl = curl_init($this->origin . '/' . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => $method === 'GET' || str_ends_with($path, '/_search') ? 4000 : 30000,
        ]);
        if ($body !== '') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!$status || !is_array($data)) {
            throw new RuntimeException('Elasticsearch unavailable or invalid response.');
        }
        return [$status, $data];
    }
}
