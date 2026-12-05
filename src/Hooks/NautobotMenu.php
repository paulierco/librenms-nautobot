<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Hooks;

use App\Models\User;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;

final class NautobotMenu extends \App\Plugins\Hooks\MenuEntryHook
{
    public string $view = 'hooks.menu-nautobot';

    public function authorize(User $user): bool
    {
        return NautobotServiceProvider::isEnabled() && auth()->user() !== null;
    }

    public function data(): array
    {
        return [];
    }
}
