<?php

namespace App\Services\Profiles;

/** Returns responses in a fixed order. Used by tests and incident:reproduce. */
final class ScriptedProfileSource implements ProfileSource
{
    /** @var list<UpstreamResponse> */
    private array $queue;

    public int $calls = 0;

    public function __construct(UpstreamResponse ...$responses)
    {
        $this->queue = $responses;
    }

    public function push(UpstreamResponse $response): void
    {
        $this->queue[] = $response;
    }

    public function fetch(string $username, string $account = 'default'): UpstreamResponse
    {
        $this->calls++;

        return array_shift($this->queue) ?? UpstreamResponse::networkError('Script exhausted');
    }
}
