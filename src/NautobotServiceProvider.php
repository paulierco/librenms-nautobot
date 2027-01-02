<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot;

use App\View\Components\Device\PageTabs;
use Illuminate\Support\ServiceProvider;
use LibreNMS\Interfaces\Plugins\Hooks\DeviceOverviewHook;
use LibreNMS\Interfaces\Plugins\Hooks\MenuEntryHook;
use LibreNMS\Interfaces\Plugins\Hooks\PortTabHook;
use LibreNMS\Interfaces\Plugins\PluginManagerInterface;
use LibreNMS\Plugins\Nautobot\Console\ImportLegacyStateCommand;
use LibreNMS\Plugins\Nautobot\Console\RecordChangesCommand;
use LibreNMS\Plugins\Nautobot\Console\RecordTopologyHistoryCommand;
use LibreNMS\Plugins\Nautobot\Console\SyncCacheCommand;
use LibreNMS\Plugins\Nautobot\Console\SyncLocationsCommand;
use LibreNMS\Plugins\Nautobot\Console\SyncMaintenanceCommand;
use LibreNMS\Plugins\Nautobot\Console\SyncStatusCommand;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotDeviceOverview;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotMenu;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotPortTab;
use LibreNMS\Plugins\Nautobot\Hooks\NautobotSettingsMenu;
use LibreNMS\Plugins\Nautobot\Tabs\NautobotTab;

final class NautobotServiceProvider extends ServiceProvider
{
    public const NAME = 'nautobot';
    public const VERSION = '1.30.1';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nautobot.php', self::NAME);
    }

    public function boot(PluginManagerInterface $plugins): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::NAME);
        // LibreNMS resolves device.tabs.{slug} un-namespaced.
        $this->app['view']->addLocation(__DIR__.'/../resources/views');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (config('nautobot.device_tab', true) && class_exists(PageTabs::class) && $plugins->pluginEnabled(self::NAME)) {
            self::registerDeviceTab();
        }

        if (class_exists(\App\Plugins\Hooks\MenuEntryHook::class) && interface_exists(MenuEntryHook::class)) {
            $plugins->publishHook(self::NAME, MenuEntryHook::class, NautobotMenu::class);
            $plugins->publishHook(self::NAME, MenuEntryHook::class, NautobotSettingsMenu::class);
        }

        if (class_exists(\App\Plugins\Hooks\PortTabHook::class) && interface_exists(PortTabHook::class)) {
            $plugins->publishHook(self::NAME, PortTabHook::class, NautobotPortTab::class);
        }

        if (class_exists(\App\Plugins\Hooks\DeviceOverviewHook::class) && interface_exists(DeviceOverviewHook::class)) {
            $plugins->publishHook(self::NAME, DeviceOverviewHook::class, NautobotDeviceOverview::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncMaintenanceCommand::class,
                SyncLocationsCommand::class,
                SyncStatusCommand::class,
                SyncCacheCommand::class,
                RecordTopologyHistoryCommand::class,
                RecordChangesCommand::class,
                ImportLegacyStateCommand::class,
            ]);
        }
    }

    /** Insert the Nautobot tab immediately before Notes in LibreNMS 26.x. */
    public static function registerDeviceTab(): void
    {
        if (! property_exists(PageTabs::class, 'tabsClasses')) {
            return;
        }
        $tabs = PageTabs::$tabsClasses;
        if (isset($tabs['nautobot'])) {
            return;
        }
        $updated = [];
        $inserted = false;
        foreach ($tabs as $slug => $controller) {
            if ($slug === 'notes') {
                $updated['nautobot'] = NautobotTab::class;
                $inserted = true;
            }
            $updated[$slug] = $controller;
        }
        if (! $inserted) {
            $updated['nautobot'] = NautobotTab::class;
        }
        PageTabs::$tabsClasses = $updated;
    }

    public static function isEnabled(?PluginManagerInterface $plugins = null): bool
    {
        if ($plugins !== null) {
            return $plugins->pluginEnabled(self::NAME);
        }
        if (class_exists(\Illuminate\Container\Container::class) && interface_exists(PluginManagerInterface::class)) {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound(PluginManagerInterface::class)) {
                return $container->make(PluginManagerInterface::class)->pluginEnabled(self::NAME);
            }
        }

        return true;
    }

    /** Check live DB plugin_active state for CLI commands (avoids stale PluginManager singleton cache). */
    public static function isEnabledFresh(): bool
    {
        if (class_exists(\Illuminate\Support\Facades\DB::class) && Services\StateTableHelper::hasTable('plugins')) {
            try {
                $active = \Illuminate\Support\Facades\DB::table('plugins')
                    ->where('plugin_name', self::NAME)
                    ->value('plugin_active');
                if ($active !== null) {
                    return (int) $active === 1;
                }
            } catch (\Throwable) {
            }
        }

        return self::isEnabled();
    }
}
