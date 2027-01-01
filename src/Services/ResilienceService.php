<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Services;

use Throwable;

/**
 * Pure domain service for WAN circuit health/sizing classification and
 * fleet/device single-point-of-failure (SPOF) resilience audits.
 */
final class ResilienceService
{
    public static function formatKbps(int $kbps): string
    {
        if ($kbps <= 0) {
            return '';
        }
        if ($kbps >= 1_000_000) {
            return round($kbps / 1_000_000, 2).' Gbps';
        }
        if ($kbps >= 1_000) {
            return round($kbps / 1_000, 1).' Mbps';
        }

        return $kbps.' Kbps';
    }

    /**
     * Pure circuit health & sizing classifier (actual bandwidth vs. contracted CIR).
     *
     * @return array{utilization_pct:int,live_label:string,health:string,sizing:string}
     */
    public static function evaluateCircuitUtilization(int $cirKbps, ?float $inBps, ?float $outBps, ?bool $operUp, float $errorRate = 0.0): array
    {
        if ($operUp === false) {
            return ['utilization_pct' => 0, 'live_label' => 'Down', 'health' => 'Down', 'sizing' => 'Link Down'];
        }
        if ($inBps === null && $outBps === null) {
            return ['utilization_pct' => 0, 'live_label' => 'Unmonitored', 'health' => 'Unmonitored', 'sizing' => '—'];
        }
        $peakBps = max((float) ($inBps ?? 0.0), (float) ($outBps ?? 0.0));
        $peakKbps = (int) round($peakBps / 1000.0);
        $liveLabel = $peakKbps > 0 ? self::formatKbps($peakKbps) : '0 Kbps';
        $pct = $cirKbps > 0 ? min(100, (int) round(($peakKbps / $cirKbps) * 100)) : 0;

        if ($pct >= 85) {
            return ['utilization_pct' => $pct, 'live_label' => $liveLabel, 'health' => 'Congested', 'sizing' => 'Undersized (≥85%)'];
        }
        if ($pct >= 70 || $errorRate >= 1.0) {
            return ['utilization_pct' => $pct, 'live_label' => $liveLabel, 'health' => 'High', 'sizing' => $errorRate >= 1.0 ? 'Packet Errors' : 'Monitor Capacity'];
        }

        return [
            'utilization_pct' => $pct,
            'live_label' => $liveLabel,
            'health' => 'Up',
            'sizing' => ($cirKbps > 0 && $pct > 0 && $pct < 10) ? 'Potentially Oversized (<10%)' : 'Right-sized',
        ];
    }

    /**
     * Fleet-level Network Resilience & SPOF Audit.
     *
     * @param list<array<string, mixed>> $circuitHealth
     * @param list<object>               $lnmsDevices
     * @return array{findings:list<array{type:string,severity:string,target:string,detail:string,url:string}>,total_findings:int}
     */
    public static function buildFleetResilienceAudit(array $circuitHealth, array $lnmsDevices): array
    {
        $findings = [];

        $seenSites = [];
        foreach ($circuitHealth as $ch) {
            $loc = trim((string) ($ch['location'] ?? ''));
            if ($loc === '' || isset($seenSites[$loc])) {
                continue;
            }
            $seenSites[$loc] = true;
            if (empty($ch['redundant']) && (int) ($ch['site_circuit_count'] ?? 0) === 1) {
                $findings[] = [
                    'type' => 'Single WAN Circuit (SPOF)',
                    'severity' => 'danger',
                    'target' => $loc,
                    'detail' => "Only 1 active WAN circuit ({$ch['cid']} via {$ch['provider']}). No circuit failover.",
                    'url' => (string) ($ch['url'] ?? ''),
                ];
            }
        }

        if (class_exists(\App\Models\Link::class) && count($lnmsDevices) > 0) {
            try {
                $devMap = [];
                foreach ($lnmsDevices as $ld) {
                    $devMap[(int) ($ld->device_id ?? 0)] = $ld;
                }
                $links = \App\Models\Link::query()
                    ->where('active', 1)
                    ->get(['local_device_id', 'remote_device_id', 'remote_hostname']);
                $peersByDev = [];
                foreach ($links as $lnk) {
                    $lid = (int) ($lnk->local_device_id ?? 0);
                    $peerKey = ((int) ($lnk->remote_device_id ?? 0)) > 0
                        ? 'id:'.((int) $lnk->remote_device_id)
                        : strtolower(trim((string) ($lnk->remote_hostname ?? '')));
                    if ($lid > 0 && $peerKey !== '') {
                        $peersByDev[$lid][$peerKey] = true;
                    }
                }
                foreach ($peersByDev as $devId => $peers) {
                    if (count($peers) !== 1 || ! isset($devMap[$devId])) {
                        continue;
                    }
                    $ld = $devMap[$devId];
                    $role = NautobotDataService::inferDeviceRole((string) ($ld->hostname ?? ''), (string) ($ld->os ?? ''), '');
                    if (! in_array($role, ['Switch', 'Firewall', 'Router'], true)) {
                        continue;
                    }
                    $findings[] = [
                        'type' => 'Single Uplink '.$role.' (SPOF)',
                        'severity' => 'warning',
                        'target' => (string) ($ld->hostname ?? 'Device #'.$devId),
                        'device_id' => $devId,
                        'detail' => 'Only 1 distinct active LLDP/CDP neighbor detected — no redundant uplink.',
                        'url' => '/device/device='.$devId.'/tab=nautobot/',
                    ];
                }
            } catch (Throwable) {
            }
        }

        $totalFindings = count($findings);

        return [
            'findings' => array_slice($findings, 0, 50),
            'all_findings' => $findings,
            'total_findings' => $totalFindings,
        ];
    }

    /**
     * Device-level Redundancy & SPOF Checks.
     *
     * @param list<array<string, mixed>>  $cables
     * @param list<array<string, string>> $powerPorts
     * @return list<array{type:string,severity:string,detail:string}>
     */
    public static function evaluateDeviceResilience(array $cables, array $powerPorts): array
    {
        $checks = [];

        if (count($powerPorts) > 0) {
            $pdus = [];
            foreach ($powerPorts as $pp) {
                $peer = trim((string) ($pp['peer'] ?? ''));
                if ($peer !== '') {
                    $pduName = str_contains($peer, ' : ') ? trim(explode(' : ', $peer, 2)[0]) : $peer;
                    if ($pduName !== '') {
                        $pdus[strtolower($pduName)] = $pduName;
                    }
                }
            }
            if (count($pdus) === 1) {
                $onlyPdu = array_values($pdus)[0];
                $checks[] = [
                    'type' => 'Single-PDU Power SPOF',
                    'severity' => 'warning',
                    'detail' => "All documented power feeds connect to a single PDU ({$onlyPdu}).",
                ];
            }
        }

        $peerDevices = [];
        foreach ($cables as $cb) {
            $rem = trim((string) ($cb['remote'] ?? ''));
            if ($rem === '') {
                continue;
            }
            $dev = str_contains($rem, ' : ') ? trim(explode(' : ', $rem, 2)[0]) : $rem;
            if ($dev !== '' && ! str_starts_with(strtoupper($dev), 'PP-')) {
                $peerDevices[strtolower($dev)] = $dev;
            }
        }
        if (count($peerDevices) === 1) {
            $onlyPeer = array_values($peerDevices)[0];
            $checks[] = [
                'type' => 'Single Documented Peer (SPOF)',
                'severity' => 'warning',
                'detail' => "All documented cables connect to a single peer ({$onlyPeer}) — no redundant uplink documented.",
            ];
        }

        return $checks;
    }
}
