<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Adapters;

/** Nautobot 3.x (including 3.2 breakout terminations & IPAM IP lookup) REST API adapter. */
final class NautobotV3Adapter implements NautobotAdapterInterface
{
    public function majorVersion(): int
    {
        return 3;
    }

    public function choiceLabel(mixed $value): string
    {
        if (is_array($value)) {
            return (string) ($value['label'] ?? $value['value'] ?? '');
        }

        return is_scalar($value) ? (string) $value : '';
    }

    public function ipLookupSpec(string $ip): array
    {
        return [
            'endpoint' => '/api/ipam/ip-addresses/',
            'query' => ['address' => $ip, 'limit' => 10],
        ];
    }

    public function cableTerminationPatch(string $side, int $connector, ?string $termType, ?string $termId): array
    {
        $s = strtolower($side) === 'a' ? 'a' : 'b';
        $slot = (string) max(1, $connector);
        $entry = ($termId === null || trim($termId) === '')
            ? null
            : ['object_type' => $termType ?? 'dcim.interface', 'object_id' => trim($termId)];

        return [
            'terminations' => [
                $s => [
                    $slot => $entry,
                ],
            ],
        ];
    }

    public function supportsStructuredBreakout(): bool
    {
        return true;
    }

    public function m2mQueryParams(): array
    {
        return ['exclude_m2m' => 'false'];
    }

    /** Factory helper selecting the right adapter from a Nautobot version string (e.g. "3.2.11" or "2.4.5"). */
    public static function forVersion(string $version): NautobotAdapterInterface
    {
        return str_starts_with(trim($version), '2.') ? new NautobotV2Adapter() : new NautobotV3Adapter();
    }
}
