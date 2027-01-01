<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Adapters;

/**
 * Encapsulates Nautobot major-version API differences (2.x vs 3.x) so domain services
 * stay clean and version-agnostic.
 */
interface NautobotAdapterInterface
{
    public function majorVersion(): int;

    /** Extract a human-readable choice label (Nautobot 2.x returns `{value,label}`, 3.x returns string). */
    public function choiceLabel(mixed $value): string;

    /** Query parameters used to look up a device by management IP address. @return array{endpoint:string,query:array<string,mixed>} */
    public function ipLookupSpec(string $ip): array;

    /** Build a cable termination PATCH payload for the given side ('a'|'b') and connector slot (1..N). @return array<string,mixed> */
    public function cableTerminationPatch(string $side, int $connector, ?string $termType, ?string $termId): array;

    /** Whether this Nautobot major version supports structured 1xN breakout cable terminations. */
    public function supportsStructuredBreakout(): bool;

    /**
     * Extra query parameters required to include many-to-many fields on REST endpoints that need them.
     * Nautobot 3.x excludes M2M fields by default unless `exclude_m2m=false` is passed.
     *
     * @return array<string, string>
     */
    public function m2mQueryParams(): array;
}
