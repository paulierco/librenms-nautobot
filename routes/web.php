<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotDeviceController;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotMcpController;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotOverviewController;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotSettingsController;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotWebhookController;
use LibreNMS\Plugins\Nautobot\Http\Middleware\NautobotApiAuth;

// Nautobot Webhook receiver (HMAC-SHA512 verified via X-Hook-Signature; no session/CSRF middleware).
Route::post('/plugin/nautobot/webhook', [NautobotWebhookController::class, 'receive'])
    ->name('nautobot.webhook');

// Stateless Bearer-only read-only API & standard JSON-RPC 2.0 MCP endpoints.
// SubstituteBindings MUST run AFTER NautobotApiAuth so unauthenticated callers get 401 and cannot probe device IDs.
// Note: the Bearer token bypasses per-device permissions and grants read-only access to the entire fleet.
Route::middleware([NautobotApiAuth::class, \Illuminate\Routing\Middleware\SubstituteBindings::class])->prefix('/api/nautobot/v1')->group(function (): void {
    Route::post('/mcp', [NautobotMcpController::class, 'jsonRpc'])
        ->name('nautobot.v1.mcp');
    Route::get('/mcp/tools', [NautobotMcpController::class, 'tools'])
        ->name('nautobot.v1.mcp.tools');
    Route::get('/devices/{device}/alert-context', [NautobotDeviceController::class, 'alertContext'])
        ->whereNumber('device')
        ->name('nautobot.v1.alert_context');
    Route::get('/devices/{device}', [NautobotDeviceController::class, 'apiShow'])
        ->whereNumber('device')
        ->name('nautobot.v1.device');
    Route::get('/health', [NautobotSettingsController::class, 'healthJson'])
        ->name('nautobot.v1.health');
});

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/device/{device}/nautobot', [NautobotDeviceController::class, 'show'])
        ->whereNumber('device')
        ->name('device.nautobot');

    Route::get('/device/{device}/nautobot/port-check', [NautobotDeviceController::class, 'portCheck'])
        ->whereNumber('device')
        ->name('device.nautobot.port_check');

    Route::get('/device/{device}/nautobot/alert-context', [NautobotDeviceController::class, 'alertContext'])
        ->whereNumber('device')
        ->name('device.nautobot.alert_context');

    Route::get('/device/{device}/nautobot/overview-widget', [NautobotDeviceController::class, 'overviewWidget'])
        ->whereNumber('device')
        ->name('device.nautobot.overview_widget');

    Route::get('/device/{device}/nautobot/api', [NautobotDeviceController::class, 'apiShow'])
        ->whereNumber('device')
        ->name('device.nautobot.api');

    Route::get('/device/{device}/nautobot/impact', [NautobotDeviceController::class, 'changeImpact'])
        ->whereNumber('device')
        ->name('device.nautobot.impact');

    Route::get('/device/{device}/nautobot/trace/{interfaceId}', [NautobotDeviceController::class, 'trace'])
        ->whereNumber('device')
        ->where('interfaceId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.trace');

    Route::post('/device/{device}/nautobot/bind', [NautobotDeviceController::class, 'bindDevice'])
        ->whereNumber('device')
        ->name('device.nautobot.bind');

    Route::delete('/device/{device}/nautobot/bind', [NautobotDeviceController::class, 'unbindDevice'])
        ->whereNumber('device')
        ->name('device.nautobot.unbind');

    Route::get('/device/{device}/nautobot/propose', [NautobotDeviceController::class, 'proposeDevice'])
        ->whereNumber('device')
        ->name('device.nautobot.propose');

    Route::post('/device/{device}/nautobot/create', [NautobotDeviceController::class, 'createDevice'])
        ->whereNumber('device')
        ->name('device.nautobot.create');

    Route::post('/device/{device}/nautobot/job', [NautobotDeviceController::class, 'runJob'])
        ->whereNumber('device')
        ->name('device.nautobot.job');

    Route::get('/device/{device}/nautobot/cable-options', [NautobotDeviceController::class, 'cableOptions'])
        ->whereNumber('device')
        ->name('device.nautobot.cable.options');

    Route::get('/device/{device}/nautobot/peer-ports', [NautobotDeviceController::class, 'peerPorts'])
        ->whereNumber('device')
        ->name('device.nautobot.cable.peer_ports');

    Route::post('/device/{device}/nautobot/cable', [NautobotDeviceController::class, 'createCable'])
        ->whereNumber('device')
        ->name('device.nautobot.cable.create');

    Route::post('/device/{device}/nautobot/lldp-cable', [NautobotDeviceController::class, 'createLldpCable'])
        ->whereNumber('device')
        ->name('device.nautobot.lldp_cable.create');

    Route::post('/device/{device}/nautobot/lldp-cable/bulk', [NautobotDeviceController::class, 'bulkCreateLldpCables'])
        ->whereNumber('device')
        ->name('device.nautobot.lldp_cable.bulk');

    Route::post('/device/{device}/nautobot/lldp-cable/update', [NautobotDeviceController::class, 'updateLldpCable'])
        ->whereNumber('device')
        ->name('device.nautobot.lldp_cable.update');

    Route::post('/device/{device}/nautobot/rma-update', [NautobotDeviceController::class, 'applyRmaUpdate'])
        ->whereNumber('device')
        ->name('device.nautobot.rma_update');

    Route::post('/device/{device}/nautobot/sync-drift', [NautobotDeviceController::class, 'syncDrift'])
        ->whereNumber('device')
        ->name('device.nautobot.sync_drift');

    Route::get('/device/{device}/nautobot/cable/{cableId}', [NautobotDeviceController::class, 'showCable'])
        ->whereNumber('device')
        ->where('cableId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.cable.show');

    Route::patch('/device/{device}/nautobot/cable/{cableId}/termination', [NautobotDeviceController::class, 'updateCableTermination'])
        ->whereNumber('device')
        ->where('cableId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.cable.termination');

    Route::patch('/device/{device}/nautobot/cable/{cableId}', [NautobotDeviceController::class, 'updateCable'])
        ->whereNumber('device')
        ->where('cableId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.cable.update');

    Route::delete('/device/{device}/nautobot/cable/{cableId}', [NautobotDeviceController::class, 'deleteCable'])
        ->whereNumber('device')
        ->where('cableId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.cable.delete');

    Route::patch('/device/{device}/nautobot/status', [NautobotDeviceController::class, 'updateStatus'])
        ->whereNumber('device')
        ->name('device.nautobot.status');

    Route::post('/device/{device}/nautobot/note', [NautobotDeviceController::class, 'addNote'])
        ->whereNumber('device')
        ->name('device.nautobot.note');

    Route::post('/device/{device}/nautobot/photo', [NautobotDeviceController::class, 'uploadPhoto'])
        ->whereNumber('device')
        ->name('device.nautobot.photo.upload');

    Route::delete('/device/{device}/nautobot/photo/{attachmentId}', [NautobotDeviceController::class, 'deletePhoto'])
        ->whereNumber('device')
        ->where('attachmentId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.photo.delete');

    Route::patch('/device/{device}/nautobot/device', [NautobotDeviceController::class, 'updateDevice'])
        ->whereNumber('device')
        ->name('device.nautobot.device.update');

    Route::get('/device/{device}/nautobot/options', [NautobotDeviceController::class, 'writeOptions'])
        ->whereNumber('device')
        ->name('device.nautobot.options');

    Route::post('/device/{device}/nautobot/contact', [NautobotDeviceController::class, 'assignContact'])
        ->whereNumber('device')
        ->name('device.nautobot.contact.assign');

    Route::delete('/device/{device}/nautobot/contact/{assocId}', [NautobotDeviceController::class, 'removeContact'])
        ->whereNumber('device')
        ->where('assocId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.contact.remove');

    Route::patch('/device/{device}/nautobot/circuit/{circuitId}', [NautobotDeviceController::class, 'updateCircuit'])
        ->whereNumber('device')
        ->where('circuitId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.circuit.update');

    Route::patch('/device/{device}/nautobot/fields', [NautobotDeviceController::class, 'updateFields'])
        ->whereNumber('device')
        ->name('device.nautobot.fields.update');

    Route::patch('/device/{device}/nautobot/contract/{contractId}', [NautobotDeviceController::class, 'updateContract'])
        ->whereNumber('device')
        ->where('contractId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.contract.update');

    Route::patch('/device/{device}/nautobot/vpn/{tunnelId}', [NautobotDeviceController::class, 'updateVpnTunnel'])
        ->whereNumber('device')
        ->where('tunnelId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.vpn.update');

    Route::get('/plugin/nautobot', [NautobotOverviewController::class, 'index'])
        ->name('nautobot.overview');

    Route::get('/plugin/nautobot/firmware', [NautobotOverviewController::class, 'firmware'])
        ->name('nautobot.firmware');

    Route::get('/plugin/nautobot/security', [NautobotOverviewController::class, 'security'])
        ->name('nautobot.security');

    Route::get('/plugin/nautobot/spares', [NautobotOverviewController::class, 'spares'])
        ->name('nautobot.spares');

    Route::post('/plugin/nautobot/add-device', [NautobotOverviewController::class, 'addDevice'])
        ->name('nautobot.add.device');

    Route::post('/plugin/nautobot/exception', [NautobotOverviewController::class, 'addException'])
        ->name('nautobot.exception.add');

    Route::delete('/plugin/nautobot/exception/{exceptionId}', [NautobotOverviewController::class, 'removeException'])
        ->where('exceptionId', 'exc-[a-f0-9]{8}')
        ->name('nautobot.exception.remove');

    Route::post('/plugin/nautobot/queue/approve', [NautobotOverviewController::class, 'approveQueueBatch'])
        ->name('nautobot.queue.approve');

    Route::get('/plugin/nautobot/site-package', [NautobotOverviewController::class, 'sitePackage'])
        ->name('nautobot.site.package');

    Route::get('/plugin/nautobot/settings', [NautobotSettingsController::class, 'show'])
        ->name('nautobot.settings');

    Route::post('/plugin/nautobot/settings', [NautobotSettingsController::class, 'save'])
        ->name('nautobot.settings.save');

    Route::post('/plugin/nautobot/settings/test', [NautobotSettingsController::class, 'testConnection'])
        ->name('nautobot.settings.test');

    Route::get('/plugin/nautobot/settings/jobs', [NautobotSettingsController::class, 'listJobs'])
        ->name('nautobot.settings.jobs');

    Route::get('/plugin/nautobot/health', [NautobotSettingsController::class, 'health'])
        ->name('nautobot.health');

    Route::get('/plugin/nautobot/api/health', [NautobotSettingsController::class, 'healthJson'])
        ->name('nautobot.api.health');

    Route::get('/plugin/nautobot/mcp/tools', [NautobotMcpController::class, 'tools'])
        ->name('nautobot.mcp.tools');

    Route::post('/plugin/nautobot/mcp/call', [NautobotMcpController::class, 'call'])
        ->name('nautobot.mcp.call');

    Route::get('/plugin/nautobot/export-eol', [NautobotOverviewController::class, 'exportEolCsv'])
        ->name('nautobot.export.eol');

    Route::get('/plugin/nautobot/image/{attachmentId}', [NautobotOverviewController::class, 'image'])
        ->where('attachmentId', '[a-f0-9-]{8,64}')
        ->name('nautobot.image');
});
