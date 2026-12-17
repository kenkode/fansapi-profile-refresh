<?php

namespace App\Services\Profiles;

/** A response that passed validation. Every field here is safe to store. */
final class ParsedProfile
{
    public function __construct(
        public readonly int $likes,
        public readonly ?int $revision,
        public readonly ?string $name = null,
        public readonly ?int $onlyfansId = null,
        public readonly array $raw = [],
    ) {}
}
