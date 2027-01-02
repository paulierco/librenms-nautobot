<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\DeviceMatcher;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\PortCheckService;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;
use LibreNMS\Plugins\Nautobot\Services\WriteAuditStore;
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

    /** Lazy read-only Port check comparing LibreNMS polled ports against Nautobot interfaces. */
    public function portCheck(
        Device $device,
        Request $request,
        NautobotTab $tab,
        PortCheckService $portCheck,
        NautobotClient $client,
        DeviceMatcher $matcher,
    ): mixed {
        Gate::authorize('view', $device);
        abort_unless($tab->visible($device), 403);

        $payload = $portCheck->forDevice($device, $client, $matcher, $request->boolean('refresh'));
        if (strtolower((string) $request->query('format', '')) === 'csv') {
            if (empty($payload['ok'])) {
                return response()->json($payload, 502);
            }
            $csv = PortCheckService::toCsv($payload, $request->boolean('include_matching'));
            $safeHost = preg_replace('/[^a-zA-Z0-9._-]+/', '-', (string) ($device->hostname ?: $device->device_id)) ?: (string) $device->device_id;

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="port-check-'.$safeHost.'.csv"',
            ]);
        }

        return response()->json($payload);
    }

    /** Compact JSON Nautobot alert-enrichment payload for Alert Templates, Teams, ServiceNow, and AI workflows. */
    public function alertContext(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        if (! $request->attributes->get(\LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::ATTR_BEARER, false)) {
            Gate::authorize('view', $device);
        }
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        return response()->json($service->buildAlertContext($device));
    }

    /** Lightweight async payload for the LibreNMS Device -> Overview widget (zero slow module calls). */
    public function overviewWidget(Device $device, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled() && (bool) SettingsStore::get('enable_overview_widget', true), 403);

        return response()->json($service->overviewWidgetData($device));
    }

    /** Read-only Integration REST API endpoint returning normalized Nautobot device context JSON. */
    public function apiShow(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $isBearer = (bool) $request->attributes->get(\LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth::ATTR_BEARER, false);
        if (! $isBearer) {
            Gate::authorize('view', $device);
        }
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $ctx = $service->buildDeviceContext($device, $request->boolean('refresh'));
        if (! SettingsStore::canViewConfigText($request->user(), $isBearer)) {
            $ctx = NautobotDataService::redactConfigText($ctx);
        }

        return response()->json($ctx);
    }

    /** Pre-change impact comparison showing discovered relationships that may be affected. */
    public function changeImpact(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $action = trim((string) $request->query('action', 'update'));

        return response()->json($service->buildChangeImpact($device, $action));
    }

    /** On-demand cable / patch panel trace for an interface UUID on this device. */
    public function trace(Device $device, string $interfaceId, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled(), 403);

        $res = $service->traceInterface($interfaceId, $device);
        $status = $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 502);

        return response()->json($res, $status);
    }

    /** Persist an explicit LibreNMS device_id -> Nautobot UUID binding (admin only). */
    public function bindDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        $uuid = trim((string) $request->input('nautobot_uuid', ''));
        $res = $service->bindDevice($device, $uuid);
        $this->audit($request, $device, 'bind_device', $uuid, [], ['nautobot_uuid' => $uuid], $res);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Remove a persisted LibreNMS device_id -> Nautobot UUID binding (admin only). */
    public function unbindDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(NautobotServiceProvider::isEnabled() && SettingsStore::isAdmin($request->user()), 403);

        $prev = (string) (SettingsStore::getDeviceBinding((int) $device->device_id) ?? '');
        $res = $service->unbindDevice($device);
        $this->audit($request, $device, 'unbind_device', $prev, ['nautobot_uuid' => $prev], [], $res);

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

        $payload = $request->only(['name', 'device_type', 'role', 'location', 'platform', 'rack', 'position', 'serial', 'status', 'comments', 'import_interfaces', 'confirm_ip_name']);
        $res = $service->createNautobotDeviceFromProposal($device, $payload);
        $this->audit($request, $device, 'create_device', (string) ($res['device_id'] ?? ''), [], $payload, $res);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Trigger an allowlisted Nautobot Job for this device (enforces write toggle & safe match checks). */
    public function runJob(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        Gate::authorize('view', $device);
        abort_unless(
            NautobotServiceProvider::isEnabled()
                && (bool) SettingsStore::get('enable_write_actions', false)
                && SettingsStore::canRunJobs($request->user()),
            403
        );

        $safety = $service->checkWriteSafety($device);
        if (! $safety['ok']) {
            return response()->json([
                'ok' => false,
                'message' => $safety['reason'],
                'confidence' => $safety['confidence'],
            ], 409);
        }

        $jobId = trim((string) $request->input('job', ''));
        if ($jobId === '') {
            return response()->json(['ok' => false, 'message' => 'Missing job identifier.'], 422);
        }

        $res = $service->runAllowedJob($jobId, $device);
        $this->audit($request, $device, 'run_job', $jobId, [], ['job' => $jobId], $res);
        $status = $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : (! empty($res['conflict']) ? 409 : 400));

        return response()->json($res, $status);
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

    /** Connect a new Cable in Nautobot (Side A local interface/front/rear port <-> Side B remote port). */
    public function createCable(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $payload = $request->only(['termination_a_type', 'termination_a_id', 'termination_b_type', 'termination_b_id', 'label', 'label_a', 'label_b', 'type', 'color', 'length', 'length_unit', 'status']);
        $res = $service->createCable($payload, (int) $device->device_id, $device);
        $this->audit($request, $device, 'create_cable', '', [], $payload, $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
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
        $this->audit($request, $device, 'create_lldp_cable', '', [], $request->only(['local_interface', 'remote_device', 'remote_port', 'status']), $res);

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
        $this->audit($request, $device, 'bulk_create_lldp_cables', '', [], ['count' => count($links), 'status' => $status], $res);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Reconcile a mismatched Nautobot cable termination to match the live LLDP/CDP neighbor. */
    public function updateLldpCable(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->reconcileCableFromLldp(
            $device,
            (string) $request->input('local_interface', ''),
            (string) $request->input('remote_device', ''),
            (string) $request->input('remote_port', ''),
            (string) $request->input('protocol', 'lldp'),
            (string) $request->input('cable_id', '')
        );
        $before = is_array($res['before'] ?? null) ? $res['before'] : [];
        $after = is_array($res['after'] ?? null) ? $res['after'] : $request->only(['local_interface', 'remote_device', 'remote_port', 'cable_id']);
        $this->audit($request, $device, 'update_lldp_cable', (string) ($res['cable_id'] ?? $request->input('cable_id', '')), $before, $after, $res);

        $code = $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : (! empty($res['conflict']) ? 409 : 422));

        return response()->json($res, $code);
    }

    /** Reconcile a detected hardware replacement (approve RMA update or open investigation) and preserve history. */
    public function applyRmaUpdate(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $meta = $request->only([
            'action', 'member', 'expected_old_serial', 'expected_new_serial',
            'replacement_date', 'rma_number', 'change_ref', 'interface_changes', 'cable_count', 'rack_position',
        ]);
        $res = $service->applyHardwareReplacementUpdate($device, $meta);
        $this->audit(
            $request,
            $device,
            ($meta['action'] ?? 'approve') === 'investigate' ? 'rma_investigate' : 'rma_update',
            (string) ($res['target_device_uuid'] ?? ''),
            ['serial' => (string) ($res['old_serial'] ?? '')],
            array_merge($meta, ['observed_serial' => (string) ($res['new_serial'] ?? $device->serial ?? '')]),
            $res
        );

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['conflict']) ? 409 : 422));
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
        $this->audit($request, $device, 'sync_drift', (string) $request->input('interface_id', ''), is_array($res['before'] ?? null) ? $res['before'] : [], ['field' => $field, 'value' => (string) $request->input('value', '')], $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
    }

    /** Fetch full cable details including Side A / Side B (and breakout) terminations. */
    public function showCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->fetchCableDetail($cableId, $device);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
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
            (int) $device->device_id,
            $device
        );
        $this->audit(
            $request,
            $device,
            'update_cable_termination',
            $cableId,
            is_array($res['before'] ?? null) ? $res['before'] : [],
            ['side' => $side, 'connector' => $connector, 'termination_type' => $termType, 'termination_id' => $termId, 'link_id' => $linkId],
            $res
        );

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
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
            (int) $device->device_id,
            $device
        );
        $this->audit($request, $device, 'update_cable', $cableId, is_array($res['before'] ?? null) ? $res['before'] : [], $request->only(['label', 'label_a', 'label_b', 'type', 'color', 'length', 'status', 'description']), $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
    }

    /** Disconnect / delete a Nautobot Cable. */
    public function deleteCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'cables', $service);

        $res = $service->deleteCable($cableId, (int) $device->device_id, $device);
        $this->audit($request, $device, 'delete_cable', $cableId, is_array($res['before'] ?? null) ? $res['before'] : ['cable_id' => $cableId], ['deleted' => true], $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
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
        $this->audit(
            $request,
            $device,
            'update_status',
            (string) ($res['device_uuid'] ?? ''),
            is_array($res['before'] ?? null) ? $res['before'] : [],
            ['status' => $status],
            $res
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Add a Note to this Device in Nautobot. */
    public function addNote(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'notes_fields', $service);

        $note = (string) $request->input('note', '');
        $res = $service->addDeviceNote($device, $note);
        $this->audit($request, $device, 'add_note', '', [], ['note' => $note], $res);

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

        $scope = (string) $request->input('scope', 'device');
        $name = (string) $request->input('name', '');
        $res = $service->uploadImageAttachment(
            $device,
            $scope,
            $name,
            $bytes,
            (string) $file->getClientOriginalName(),
            $w,
            $h
        );
        $this->audit($request, $device, 'upload_photo', '', [], ['scope' => $scope, 'name' => $name, 'filename' => (string) $file->getClientOriginalName()], $res);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Delete an ImageAttachment in Nautobot. */
    public function deletePhoto(Device $device, string $attachmentId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $res = $service->deleteImageAttachment($attachmentId, (int) $device->device_id, $device);
        $this->audit($request, $device, 'delete_photo', $attachmentId, is_array($res['before'] ?? null) ? $res['before'] : ['attachment_id' => $attachmentId], ['deleted' => true], $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
    }

    /** Update Device physical & operational fields (Rack, U-Position, Face, Serial, Asset Tag, Comments). */
    public function updateDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'device_rack', $service);

        $payload = $request->only(['rack', 'position', 'face', 'serial', 'asset_tag', 'comments']);
        $res = $service->updateDeviceDetails($device, $payload);
        $this->audit($request, $device, 'update_device', (string) ($res['device_uuid'] ?? ''), is_array($res['before'] ?? null) ? $res['before'] : [], $payload, $res);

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
        $this->audit($request, $device, 'assign_contact', $contactId, [], ['contact' => $contactId, 'role' => $roleId], $res);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Unassign a ContactAssociation from this Device. */
    public function removeContact(Device $device, string $assocId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contacts', $service);

        $res = $service->removeContactAssociation($assocId, (int) $device->device_id, $device);
        $this->audit($request, $device, 'remove_contact', $assocId, is_array($res['before'] ?? null) ? $res['before'] : ['assoc_id' => $assocId], ['deleted' => true], $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
    }

    /** Update a WAN / ISP Circuit (status, commit_rate, description). */
    public function updateCircuit(Device $device, string $circuitId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'circuits', $service);

        $payload = $request->only(['status', 'commit_rate', 'description']);
        $res = $service->updateCircuit($circuitId, $payload, (int) $device->device_id, $device);
        $this->audit($request, $device, 'update_circuit', $circuitId, is_array($res['before'] ?? null) ? $res['before'] : [], $payload, $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
    }

    /** Update Device Custom Fields and/or local_config_context_data JSON. */
    public function updateFields(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'notes_fields', $service);

        $cf = is_array($request->input('custom_fields')) ? $request->input('custom_fields') : [];
        $ctx = $request->has('local_config_context_data') ? (string) $request->input('local_config_context_data', '') : null;

        $res = $service->updateCustomFieldsAndContext($device, $cf, $ctx);
        $afterAudit = [];
        if ($cf !== []) {
            $afterAudit['custom_fields'] = $cf;
        }
        if ($ctx !== null) {
            $afterAudit['local_config_context_data'] = $ctx;
        }
        $this->audit(
            $request,
            $device,
            'update_fields',
            (string) ($res['device_uuid'] ?? ''),
            is_array($res['before'] ?? null) ? $res['before'] : [],
            $afterAudit,
            $res
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a DLM Support Contract (number, start, end, comments). */
    public function updateContract(Device $device, string $contractId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contracts_vpn', $service);

        $payload = $request->only(['number', 'start', 'end', 'comments']);
        $res = $service->updateContract($contractId, $payload, (int) $device->device_id, $device);
        $this->audit($request, $device, 'update_contract', $contractId, is_array($res['before'] ?? null) ? $res['before'] : [], $payload, $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
    }

    /** Update a Nautobot 3.x VPN Tunnel (status, description). */
    public function updateVpnTunnel(Device $device, string $tunnelId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request, 'contracts_vpn', $service);

        $payload = $request->only(['status', 'description']);
        $res = $service->updateVpnTunnel($tunnelId, $payload, (int) $device->device_id, $device);
        $this->audit($request, $device, 'update_vpn_tunnel', $tunnelId, is_array($res['before'] ?? null) ? $res['before'] : [], $payload, $res);

        return response()->json($res, $res['ok'] ? 200 : (! empty($res['forbidden']) ? 403 : 422));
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

    /**
     * Record a write operation in the zero-migration WriteAuditStore.
     * Adds `audit_saved: false` to `$result` if the audit entry could not be persisted.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $result
     */
    private function audit(Request $request, Device $device, string $action, string $objectUuid, array $before, array $after, array &$result): void
    {
        $entry = WriteAuditStore::record(
            $request->user(),
            (int) $device->device_id,
            (string) ($device->hostname ?? ''),
            $action,
            $objectUuid,
            $before,
            $after,
            ! empty($result['ok']),
            (string) ($result['message'] ?? '')
        );
        if (empty($entry['audit_saved'])) {
            $result['audit_saved'] = false;
        }
    }
}
