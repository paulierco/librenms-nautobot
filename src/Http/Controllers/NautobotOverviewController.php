<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use Illuminate\Http\Request;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;

final class NautobotOverviewController
{
    public function index(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && $request->user() !== null, 403);

        $refresh = $request->query('refresh') === '1';

        return view('nautobot::overview.index', [
            'fleet' => $service->fleetOverview($refresh),
            'eolWindow' => (int) $request->query('eol_days', 0),
        ]);
    }

    /** Proxy a Nautobot ImageAttachment (Device / Rack / Location photo) without exposing the API token. */
    public function image(string $attachmentId, Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && $request->user() !== null, 403);

        $res = $service->proxyImage($attachmentId);
        if (! $res['ok']) {
            abort($res['status'] === 404 ? 404 : 502, $res['error'] ?? 'Image unavailable');
        }

        return response($res['body'], 200, [
            'Content-Type' => $res['content_type'],
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Export Hardware EoS / EoL notices as CSV for lifecycle planning. */
    public function exportEolCsv(Request $request, NautobotDataService $service): mixed
    {
        abort_unless(NautobotServiceProvider::isEnabled() && $request->user() !== null, 403);

        $fleet = $service->fleetOverview(false);
        $rows = is_array($fleet['hwNotices'] ?? null) ? $fleet['hwNotices'] : [];

        $lines = ["Device Type,End of Sale,End of Support,Days Until EoL,Documentation URL"];
        foreach ($rows as $hw) {
            $dt = (string) ($hw['device_type']['model'] ?? $hw['device_type']['display'] ?? '');
            $eosale = (string) ($hw['end_of_sale'] ?? '');
            $eos = (string) ($hw['end_of_support'] ?? '');
            $days = $hw['days_until_eol'] !== null ? (string) $hw['days_until_eol'] : '';
            $url = (string) ($hw['documentation_url'] ?? '');
            $lines[] = implode(',', array_map(static fn (string $v): string => '"'.str_replace('"', '""', $v).'"', [$dt, $eosale, $eos, $days, $url]));
        }

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="nautobot-lifecycle-eol.csv"',
        ]);
    }
}
