<?php

namespace App\Services\Profiles;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Live profile data through the FansAPI REST API.
 *
 * RAM: one profile is a few KB of JSON. We decode it once, keep it in the job only
 * for the length of the request, and jobs carry IDs, not models or payloads.
 */
final class FansApiProfileSource implements ProfileSource
{
    public function fetch(string $username, string $account = 'default'): UpstreamResponse
    {
        $config = config('fansapi.live');

        $path = strtr($config['profile_path'], [
            '{account}' => (string) $config['account'],
            '{username}' => rawurlencode($username),
        ]);

        try {
            $response = Http::baseUrl($config['base_url'])
                ->withToken((string) $config['key'])
                ->acceptJson()
                ->timeout($config['timeout'])
                ->connectTimeout($config['connect_timeout'])
                ->get($path);
        } catch (ConnectionException $e) {
            return UpstreamResponse::networkError($e->getMessage());
        }

        return UpstreamResponse::fromHttp($response);
    }
}
