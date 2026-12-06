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

    /** Update a Nautobot Cable's metadata (and optionally interface description). */
    public function updateCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

        $ifId = trim((string) $request->input('interface_id', ''));
        $ifDesc = $request->has('description') ? (string) $request->input('description', '') : null;

        $res = $service->updateCable(
            $cableId,
            $request->only(['label', 'type', 'color', 'length', 'length_unit', 'status']),
            $ifId !== '' ? $ifId : null,
            $ifDesc,
            (int) $device->device_id
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Disconnect / delete a Nautobot Cable. */
    public function deleteCable(Device $device, string $cableId, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

        $res = $service->deleteCable($cableId, (int) $device->device_id);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update a Device's operational status in Nautobot. */
    public function updateStatus(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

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
        $this->authorizeWrite($device, $request);

        $res = $service->addDeviceNote($device, (string) $request->input('note', ''));

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Upload a photo (Device, Rack, or Location ImageAttachment) to Nautobot. */
    public function uploadPhoto(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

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
        $this->authorizeWrite($device, $request);

        $res = $service->deleteImageAttachment($attachmentId, (int) $device->device_id);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Update Device physical & operational fields (Rack, U-Position, Face, Serial, Asset Tag, Comments). */
    public function updateDevice(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

        $res = $service->updateDeviceDetails(
            $device,
            $request->only(['rack', 'position', 'face', 'serial', 'asset_tag', 'comments'])
        );

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Load Racks, Contacts, and Roles for inline write dropdowns. */
    public function writeOptions(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

        return response()->json($service->fetchWriteFormOptions($device));
    }

    /** Assign a Contact + Role to this Device in Nautobot. */
    public function assignContact(Device $device, Request $request, NautobotDataService $service): JsonResponse
    {
        $this->authorizeWrite($device, $request);

        $contactId = trim((string) $request->input('contact', ''));
        $roleId = trim((string) $request->input('role', ''));
        if ($contactId === '' || $roleId === '') {
            return response()->json(['ok' => false, 'message' => 'Select both a contact and a role.'], 422);
        }

        $res = $service->assignContactToDevice($device, $contactId, $roleId);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    private function authorizeWrite(Device $device, Request $request): void
    {
        Gate::authorize('view', $device);
        abort_unless(
            NautobotServiceProvider::isEnabled()
                && SettingsStore::isAdmin($request->user())
                && (bool) SettingsStore::get('enable_write_actions', false),
            403
        );
    }
}
