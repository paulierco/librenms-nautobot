<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

/**
 * Pure domain service for optical power diagnostics, attenuation calculation,
 * transceiver-to-port sensor matching, and physical vs. LLDP/CDP cable confidence classification.
 */
final class FiberDiagnosticsService
{
    /**
     * Compute end-to-end fiber attenuation & optical diagnostics across near/far ports.
     *
     * @param array{tx:?float,rx:?float,status:string,label:string}|null $nearOpt
     * @param array{tx:?float,rx:?float,status:string,label:string}|null $farOpt
     * @param array<string, mixed> $nearStats
     * @param array<string, mixed> $farStats
     * @return array<string, mixed>|null
     */
    public static function computeFiberDiagnostics(?array $nearOpt, ?array $farOpt, array $nearStats = [], array $farStats = []): ?array
    {
        if ($nearOpt === null && $farOpt === null) {
            return null;
        }
        $nTx = $nearOpt['tx'] ?? null;
        $nRx = $nearOpt['rx'] ?? null;
        $fTx = $farOpt['tx'] ?? null;
        $fRx = $farOpt['rx'] ?? null;

        $lossAB = ($nTx !== null && $fRx !== null) ? round((float) $nTx - (float) $fRx, 1) : null;
        $lossBA = ($fTx !== null && $nRx !== null) ? round((float) $fTx - (float) $nRx, 1) : null;

        $status = 'operational';
        if (($nearOpt['status'] ?? '') === 'crit' || ($farOpt['status'] ?? '') === 'crit'
            || ($lossAB !== null && $lossAB >= 12.0) || ($lossBA !== null && $lossBA >= 12.0)) {
            $status = 'critical';
        } elseif (($nearOpt['status'] ?? '') === 'warn' || ($farOpt['status'] ?? '') === 'warn'
            || ($lossAB !== null && $lossAB >= 6.0) || ($lossBA !== null && $lossBA >= 6.0)) {
            $status = 'warning';
        }

        return [
            'status' => $status,
            'near' => [
                'device' => (string) ($nearStats['device'] ?? ''),
                'port' => (string) ($nearStats['port'] ?? ''),
                'tx' => $nTx,
                'rx' => $nRx,
                'temp_c' => $nearStats['temp_c'] ?? null,
                'crc_errors' => (int) ($nearStats['crc_errors'] ?? 0),
                'oper_status' => (string) ($nearStats['oper_status'] ?? ''),
            ],
            'far' => [
                'device' => (string) ($farStats['device'] ?? ''),
                'port' => (string) ($farStats['port'] ?? ''),
                'tx' => $fTx,
                'rx' => $fRx,
                'temp_c' => $farStats['temp_c'] ?? null,
                'crc_errors' => (int) ($farStats['crc_errors'] ?? 0),
                'oper_status' => (string) ($farStats['oper_status'] ?? ''),
            ],
            'loss_a_to_b_db' => $lossAB,
            'loss_b_to_a_db' => $lossBA,
        ];
    }

    /**
     * Match LibreNMS dBm optical power sensors (TX/RX) to a Nautobot interface name.
     *
     * @param list<array{descr:string,current:float,low_limit:?float,low_warn:?float}> $sensors
     * @return array{tx:?float,rx:?float,status:string,label:string}|null
     */
    public static function matchOpticalSensorsToPort(string $ifName, array $sensors): ?array
    {
        $canon = static function (string $s): string {
            $s = strtolower(trim($s));
            $map = [
                'twentyfivegige' => 'twe',
                'hundredgige' => 'hu',
                'fortygige' => 'fo',
                'tengigabitethernet' => 'te',
                'gigabitethernet' => 'gi',
                'fastethernet' => 'fa',
                'ethernet' => 'et',
            ];
            foreach ($map as $long => $short) {
                $s = str_replace($long, $short, $s);
            }

            return preg_replace('/\s+/', '', $s) ?? $s;
        };

        $needle = strtolower(trim($ifName));
        if ($needle === '' || $sensors === []) {
            return null;
        }
        $normNeedle = $canon($needle);
        $tx = null;
        $rx = null;
        $status = 'ok';

        foreach ($sensors as $s) {
            $descr = strtolower(trim((string) ($s['descr'] ?? '')));
            if ($descr === '') {
                continue;
            }
            $firstTok = preg_split('/\s+/', $descr)[0] ?? '';
            $matches = str_contains($descr, $needle)
                || ($normNeedle !== '' && str_contains($canon($descr), $normNeedle))
                || ($normNeedle !== '' && $firstTok !== '' && $canon($firstTok) === $normNeedle);
            if (! $matches) {
                continue;
            }
            $val = round((float) $s['current'], 1);
            $isTx = (bool) preg_match('/\b(tx|transmit|output)\b/i', $descr);
            $isRx = (bool) preg_match('/\b(rx|receive|input)\b/i', $descr);
            if ($isTx && $tx === null) {
                $tx = $val;
            } elseif ($isRx && $rx === null) {
                $rx = $val;
            } elseif ($rx === null) {
                $rx = $val;
            }

            if ($s['low_limit'] !== null && $val <= (float) $s['low_limit']) {
                $status = 'crit';
            } elseif ($s['low_warn'] !== null && $val <= (float) $s['low_warn'] && $status !== 'crit') {
                $status = 'warn';
            } elseif ($val <= -25.0) {
                $status = 'crit';
            } elseif ($val <= -18.0 && $status !== 'crit') {
                $status = 'warn';
            }
        }

        if ($tx === null && $rx === null) {
            return null;
        }

        $parts = [];
        if ($tx !== null) {
            $parts[] = 'TX '.$tx;
        }
        if ($rx !== null) {
            $parts[] = 'RX '.$rx;
        }

        return [
            'tx' => $tx,
            'rx' => $rx,
            'status' => $status,
            'label' => implode(' / ', $parts).' dBm',
        ];
    }

    /**
     * Classify a documented Nautobot cable as physically verified cabling vs. a discovered
     * logical adjacency (LLDP/CDP).
     *
     * @param array<string, mixed> $cableItem
     * @return array{level:string,label:string,badge:string,tooltip:string}
     */
    public static function classifyCableConfidence(array $cableItem): array
    {
        $label = trim((string) ($cableItem['cable_label'] ?? $cableItem['label'] ?? ''));
        $labelA = trim((string) ($cableItem['cable_label_a'] ?? ''));
        $status = strtolower(trim((string) ($cableItem['cable_status'] ?? $cableItem['status'] ?? '')));
        $combined = strtolower($label.' '.$labelA);

        $isLogical = (bool) preg_match('/\[(?:lldp|cdp)\b|\b(?:lldp|cdp)\s*(?:observed|fiber|:)|\bdiscovered\b/i', $combined);
        if ($isLogical) {
            return [
                'level' => 'discovered_adjacency',
                'label' => 'Logical Adjacency',
                'badge' => 'label-warning',
                'tooltip' => 'Discovered via LLDP/CDP — may traverse patch panels, media converters, passive optical infrastructure, unmanaged switches, or breakout cables. Verify physical path before marking Connected.',
            ];
        }

        if (in_array($status, ['planned', 'proposed', 'staging', 'decommissioning'], true)) {
            return [
                'level' => 'planned_unverified',
                'label' => 'Planned / Unverified',
                'badge' => 'label-default',
                'tooltip' => 'Cable status is '.ucfirst($status).' — not yet marked physically connected and verified.',
            ];
        }

        return [
            'level' => 'physically_verified',
            'label' => 'Physically Verified',
            'badge' => 'label-success',
            'tooltip' => 'Physically verified cabling documented in Nautobot.',
        ];
    }
}
