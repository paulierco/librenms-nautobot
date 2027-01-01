<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Adapters;

/** Nautobot 2.x REST API adapter. */
final class NautobotV2Adapter implements NautobotAdapterInterface
{
    public function majorVersion(): int
    {
        return 2;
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
            'endpoint' => '/api/dcim/devices/',
            'query' => ['q' => $ip, 'depth' => 1, 'limit' => 10],
        ];
    }

    public function cableTerminationPatch(string $side, int $connector, ?string $termType, ?string $termId): array
    {
        $s = strtolower($side) === 'a' ? 'a' : 'b';

        return [
            'termination_'.$s.'_type' => $termType ?? 'dcim.interface',
            'termination_'.$s.'_id' => $termId,
        ];
    }

    public function supportsStructuredBreakout(): bool
    {
        return false;
    }

    public function m2mQueryParams(): array
    {
        return [];
    }
}
