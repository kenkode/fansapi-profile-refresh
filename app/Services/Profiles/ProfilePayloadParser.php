<?php

namespace App\Services\Profiles;

use App\Exceptions\InvalidProfilePayload;

/**
 * Turns an upstream body into a ParsedProfile, or refuses it.
 *
 * Accepted shapes for likes:
 *   {"likes": N, "revision": R}                  old format
 *   {"profile": {"likes": N}, "revision": R}     new format (the one that caused the incident)
 *   {"data": {"favoritedCount": N, ...}}         FansAPI / OnlyFans live payload (no revision)
 *
 * Rules:
 *   - A missing likes value is an invalid response, never 0.
 *   - An explicit 0 is valid.
 *   - Only non-negative integers, or numeric strings in canonical form ("0", "121000").
 *   - If two locations are present and disagree, the response is rejected.
 */
final class ProfilePayloadParser
{
    private const LIKES_PATHS = [
        'likes',
        'profile.likes',
        'data.likes',
        'data.favoritedCount',
        'favoritedCount',
    ];

    private const REVISION_PATHS = [
        'revision',
        'profile.revision',
        'data.revision',
    ];

    public function parse(mixed $body): ParsedProfile
    {
        if (! is_array($body) || $body === [] || array_is_list($body)) {
            throw new InvalidProfilePayload('Body is not a JSON object.');
        }

        $likes = $this->pickOne($body, self::LIKES_PATHS, 'likes');

        if ($likes === null) {
            throw new InvalidProfilePayload('No likes value in the response.');
        }

        $revision = $this->pickOne($body, self::REVISION_PATHS, 'revision');

        $source = is_array($body['data'] ?? null) ? $body['data'] : (is_array($body['profile'] ?? null) ? $body['profile'] : $body);

        return new ParsedProfile(
            likes: $likes,
            revision: $revision,
            name: isset($source['name']) && is_string($source['name']) ? $source['name'] : null,
            onlyfansId: isset($source['id']) && is_int($source['id']) && $source['id'] > 0 ? $source['id'] : null,
            raw: $body,
        );
    }

    /**
     * Reads every path that exists. Returns null if none exist.
     * Throws if a present value is not a valid count, or if present values disagree.
     */
    private function pickOne(array $body, array $paths, string $field): ?int
    {
        $found = [];

        foreach ($paths as $path) {
            if (! $this->has($body, $path)) {
                continue;
            }

            $found[$path] = $this->toCount($this->get($body, $path), "{$field} at {$path}");
        }

        if ($found === []) {
            return null;
        }

        if (count(array_unique($found)) > 1) {
            $pairs = implode(', ', array_map(fn ($p, $v) => "{$p}={$v}", array_keys($found), $found));
            throw new InvalidProfilePayload("Conflicting {$field} values: {$pairs}.");
        }

        return reset($found);
    }

    private function toCount(mixed $value, string $label): int
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new InvalidProfilePayload("{$label} is negative.");
            }

            return $value;
        }

        // "121000" is fine. "", " 5", "+5", "05", "5.0", "1e5", "-1" are not.
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]{0,17})$/', $value) === 1) {
            return (int) $value;
        }

        $type = get_debug_type($value);
        throw new InvalidProfilePayload("{$label} is not a valid count ({$type}).");
    }

    private function has(array $data, string $path): bool
    {
        foreach (explode('.', $path) as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return false;
            }
            $data = $data[$key];
        }

        return true;
    }

    private function get(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            $data = $data[$key];
        }

        return $data;
    }
}
