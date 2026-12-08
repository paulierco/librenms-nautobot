<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use LibreNMS\Plugins\Nautobot\Tabs\NautobotTab;

final class NautobotDeviceController
{
    public function show(Device $device, Request $request, NautobotTab $tab): mixed
    {
        Gate::authorize('view', $device);
        abort_unless($tab->visible($device), 403);

        return view('device.tabs.nautobot', [
            'device' => $device,
            'data' => $tab->data($device, $request),
        ]);
    }

    /** On-demand cable / patch panel trace for an interface UUID on this device. */
    public function trace(Device $device, string $interfaceId, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $res = $service->traceInterface($interfaceId);

        return response()->json($res, $res['ok'] ? 200 : 502);
    }

    /** Persist an explicit LibreNMS device_id -> Nautobot UUID binding (admin only). */
    public function bindDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        $uuid = trim((string) $request->input('nautobot_uuid', ''));
        $res = $service->bindDevice($device, $uuid);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Remove a persisted LibreNMS device_id -> Nautobot UUID binding (admin only). */
    public function unbindDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        $res = $service->unbindDevice($device);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Build a Nautobot Device creation proposal from an undocumented LibreNMS device (admin write). */
    public function proposeDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service, false);

        return response()->json($service->buildDeviceProposal($device));
    }

    /** Create a new Nautobot Device from a reviewed LibreNMS proposal and bind its UUID (admin write). */
    public function createDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service, false);

        $res = $service->createNautobotDeviceFromProposal(
            $device,
            $request->only(['name', 'device_type', 'role', 'location', 'platform', 'rack', 'position', 'serial', 'status', 'comments', 'import_interfaces'])
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Trigger an allowlisted Nautobot Job for this device. */
    public function runJob(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $jobId = trim((string) $request->input('job', ''));
        if ($jobId === '') {
            return response()->json(['ok' => false, 'message' => 'Missing job identifier.'], 422);
        }

        $res = $service->runAllowedJob($jobId, $device);

        return response()->json($res, $res['ok'] ? 200 : 400);
    }

    /** Load uncabled local interfaces + Nautobot devices for the Connect Cable form. */
    public function cableOptions(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        return response()->json($service->fetchCableFormOptions($device));
    }

    /** Load uncabled ports (interface / frontport / rearport) on a selected remote peer device. */
    public function peerPorts(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $peerId = trim((string) $request->query('device', ''));
        $termType = trim((string) $request->query('type', 'dcim.interface'));
        if ($peerId === '') {
            return response()->json(['ok' => true, 'ports' => []]);
        }

        return response()->json($service->fetchPeerPorts($peerId, $termType));
    }

    /** Connect a new Cable in Nautobot (Side A local interface <-> Side B remote port). */
    public function createCable(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->createCable(
            $request->only(['termination_a_type', 'termination_a_id', 'termination_b_type', 'termination_b_id', 'label', 'label_a', 'label_b', 'type', 'color', 'length', 'length_unit', 'status']),
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** 1-click document an undocumented LLDP/CDP neighbor as a Nautobot Cable (default Planned/observed). */
    public function createLldpCable(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->createCableFromLldp(
            $device,
            (string) $request->input('local_interface', ''),
            (string) $request->input('remote_device', ''),
            (string) $request->input('remote_port', ''),
            (string) $request->input('protocol', 'lldp'),
            (string) $request->input('status', 'Planned')
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Batch-document selected undocumented LLDP/CDP links as Nautobot Cables. */
    public function bulkCreateLldpCables(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $links = is_array($request->input('links')) ? $request->input('links') : [];
        $status = (string) $request->input('status', 'Planned');
        if ($links === []) {
            return response()->json(['ok' => false, 'message' => 'Select at least one link to document.'], 422);
        }

        $res = $service->bulkCreateCablesFromLldp($device, $links, $status);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Reconcile a detected hardware replacement: update Nautobot serial and preserve history in Notes. */
    public function applyRmaUpdate(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $res = $service->applyHardwareReplacementUpdate($device);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Push a live LibreNMS discovered field (serial or port description) into Nautobot to reconcile drift. */
    public function syncDrift(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $field = strtolower(trim((string) $request->input('field', '')));
        $scope = $field === 'port_description' ? 'cables' : 'device_rack';
        $this->authorizeWrite($device, $request, $scope, $service);

        $res = $service->syncDriftToNautobot(
            $device,
            $field,
            $request->has('interface_id') ? (string) $request->input('interface_id', '') : null,
            $request->has('value') ? (string) $request->input('value', '') : null
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Fetch full cable details including Side A / Side B (and breakout) terminations. */
    public function showCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->fetchCableDetail($cableId);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Connect, reassign, or disconnect a single termination slot (Side A/B, connector 1..N) on a Cable. */
    public function updateCableTermination(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $side = (string) $request->input('side', 'b');
        $connector = (int) $request->input('connector', 1);
        $termType = $request->input('termination_type');
        $termId = $request->input('termination_id');
        $linkId = $request->input('link_id');

        $res = $service->updateCableTermination(
            $cableId,
            $side,
            $connector,
            is_string($termType) ? $termType : null,
            is_string($termId) ? $termId : null,
            is_string($linkId) ? $linkId : null,
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a Nautobot Cable's metadata (and optionally interface description). */
    public function updateCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $ifId = trim((string) $request->input('interface_id', ''));
        $ifDesc = $request->has('description') ? (string) $request->input('description', '') : null;

        $res = $service->updateCable(
            $cableId,
            $request->only(['label', 'label_a', 'label_b', 'type', 'color', 'length', 'length_unit', 'status']),
            $ifId !== '' ? $ifId : null,
            $ifDesc,
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Disconnect / delete a Nautobot Cable. */
    public function deleteCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->deleteCable($cableId, (int) $device->device_id);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a Device's operational status in Nautobot. */
    public function updateStatus(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $status = trim((string) $request->input('status', ''));
        if ($status === '') {
            return response()->json(['ok' => false, 'message' => 'Status is required.'], 422);
        }

        $res = $service->updateDeviceStatus($device, $status);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Add a Note to this Device in Nautobot. */
    public function addNote(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'notes_fields', $service);

        $res = $service->addDeviceNote($device, (string) $request->input('note', ''));

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Upload a photo (Device, Rack, or Location ImageAttachment) to Nautobot. */
    public function uploadPhoto(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $file = $request->file('image');
        if ($file === null || ! $file->isValid()) {
            return response()->json(['ok' => false, 'message' => 'Please choose a valid image file.'], 422);
        }
        if ($file->getSize() > 8 * 1024 * 1024) {
            return response()->json(['ok' => false, 'message' => 'Image exceeds 8 MB limit.'], 422);
        }
        $mime = strtolower((string) $file->getMimeType());
        if (! str_starts_with($mime, 'image/')) {
            return response()->json(['ok' => false, 'message' => 'Only image files are allowed.'], 422);
        }

        $bytes = (string) file_get_contents($file->getRealPath());
        $dims = @getimagesize($file->getRealPath());
        $w = is_array($dims) ? (int) ($dims[0] ?? 0) : 0;
        $h = is_array($dims) ? (int) ($dims[1] ?? 0) : 0;

        $res = $service->uploadImageAttachment(
            $device,
            (string) $request->input('scope', 'device'),
            (string) $request->input('name', ''),
            $bytes,
            (string) $file->getClientOriginalName(),
            $w,
            $h
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Delete an ImageAttachment in Nautobot. */
    public function deletePhoto(Device $device, string $attachmentId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $res = $service->deleteImageAttachment($attachmentId, (int) $device->device_id);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update Device physical & operational fields (Rack, U-Position, Face, Serial, Asset Tag, Comments). */
    public function updateDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $res = $service->updateDeviceDetails(
            $device,
            $request->only(['rack', 'position', 'face', 'serial', 'asset_tag', 'comments'])
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Load Racks, Contacts, and Roles for inline write dropdowns. */
    public function writeOptions(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, '', $service, false);

        return response()->json($service->fetchWriteFormOptions($device));
    }

    /** Assign a Contact + Role to this Device in Nautobot. */
    public function assignContact(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contacts', $service);

        $contactId = trim((string) $request->input('contact', ''));
        $roleId = trim((string) $request->input('role', ''));
        if ($contactId === '' || $roleId === '') {
            return response()->json(['ok' => false, 'message' => 'Select both a contact and a role.'], 422);
        }

        $res = $service->assignContactToDevice($device, $contactId, $roleId);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Unassign a ContactAssociation from this Device. */
    public function removeContact(Device $device, string $assocId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contacts', $service);

        $res = $service->removeContactAssociation($assocId, (int) $device->device_id);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a WAN / ISP Circuit (status, commit_rate, description). */
    public function updateCircuit(Device $device, string $circuitId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'circuits', $service);

        $res = $service->updateCircuit(
            $circuitId,
            $request->only(['status', 'commit_rate', 'description']),
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update Device Custom Fields and/or local_config_context_data JSON. */
    public function updateFields(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'notes_fields', $service);

        $cf = is_array($request->input('custom_fields')) ? $request->input('custom_fields') : [];
        $ctx = $request->has('local_config_context_data') ? (string) $request->input('local_config_context_data', '') : null;

        $res = $service->updateCustomFieldsAndContext($device, $cf, $ctx);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a DLM Support Contract (number, start, end, comments). */
    public function updateContract(Device $device, string $contractId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contracts_vpn', $service);

        $res = $service->updateContract(
            $contractId,
            $request->only(['number', 'start', 'end', 'comments']),
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a Nautobot 3.x VPN Tunnel (status, description). */
    public function updateVpnTunnel(Device $device, string $tunnelId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contracts_vpn', $service);

        $res = $service->updateVpnTunnel(
            $tunnelId,
            $request->only(['status', 'description']),
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    private function authorizeWrite(Device $device, Request $request, string $scope, ?NautobotDataService $service = null, bool $requireSafeMatch = true): void
    {
        Gate::authorize('view', $device);
        $allowed = $scope === ''
            ? (SettingsStore::isAdmin($request->user()) && (bool) SettingsStore::get('enable_write_actions', false))
            : SettingsStore::canWrite($request->user(), $scope);
        abort_unless(NautobotServiceProvider::isEnabled() && $allowed, 403);

        if ($requireSafeMatch && $service !== null) {
            $safety = $service->checkWriteSafety($device);
            if (! $safety['ok']) {
                abort(response()->json([
                    'ok' => false,
                    'message' => $safety['reason'],
                    'confidence' => $safety['confidence'],
                ], 409));
            }
        }
    }
}
