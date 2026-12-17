<?php

namespace App\Services\Profiles;

use Illuminate\Http\Client\Response;

/**
 * What came back from upstream, before we decide whether to trust it.
 * status 0 means the request never got an HTTP answer (timeout, DNS, connection reset).
 */
final class UpstreamResponse
{
    public function __construct(
        public readonly int $status,
        public readonly mixed $body,
        public readonly array $headers = [],
        public readonly ?string $error = null,
    ) {}

    public static function fromHttp(Response $response): self
    {
        return new self(
            status: $response->status(),
            body: $response->json(),
            headers: array_change_key_case(array_map(fn ($v) => is_array($v) ? ($v[0] ?? null) : $v, $response->headers()), CASE_LOWER),
        );
    }

    public static function networkError(string $message): self
    {
        return new self(status: 0, body: null, error: $message);
    }

    /** Shorthand for tests and the incident command. */
    public static function ok(mixed $body): self
    {
        return new self(200, $body);
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function rateLimited(): bool
    {
        return $this->status === 429;
    }

    public function notFound(): bool
    {
        return $this->status === 404;
    }

    /** Seconds to wait from a Retry-After header, if upstream sent one. */
    public function retryAfter(): ?int
    {
        $value = $this->headers['retry-after'] ?? null;

        if ($value === null) {
            return null;
        }

        if (ctype_digit((string) $value)) {
            return (int) $value;
        }

        $time = strtotime((string) $value);

        return $time === false ? null : max(0, $time - time());
    }
}
