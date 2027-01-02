<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Hooks;

use Illuminate\Contracts\Auth\Authenticatable;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

final class NautobotMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-nautobot';

    public function authorize(?Authenticatable $user): bool
    {
        return NautobotServiceProvider::isEnabled() && SettingsStore::canViewFleet($user);
    }

    public function data(): array
    {
        return [];
    }
}
