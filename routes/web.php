<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotDeviceController;
use LibreNMS\Plugins\Nautobot\Http\Controllers\NautobotOverviewController;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/device/{device}/nautobot', [NautobotDeviceController::class, 'show'])
        ->whereNumber('device')
        ->name('device.nautobot');

    Route::get('/device/{device}/nautobot/trace/{interfaceId}', [NautobotDeviceController::class, 'trace'])
        ->whereNumber('device')
        ->where('interfaceId', '[a-f0-9-]{8,64}')
        ->name('device.nautobot.trace');

    Route::post('/device/{device}/nautobot/job', [NautobotDeviceController::class, 'runJob'])
        ->whereNumber('device')
        ->name('device.nautobot.job');

    Route::get('/plugin/nautobot', [NautobotOverviewController::class, 'index'])
        ->name('nautobot.overview');

    Route::get('/plugin/nautobot/export-eol', [NautobotOverviewController::class, 'exportEolCsv'])
        ->name('nautobot.export.eol');

    Route::get('/plugin/nautobot/image/{attachmentId}', [NautobotOverviewController::class, 'image'])
        ->where('attachmentId', '[a-f0-9-]{8,64}')
        ->name('nautobot.image');
});
