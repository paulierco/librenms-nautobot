<?php

declare(strict_types=1);

// Minimal host-application stubs for running PHPStan standalone (outside LibreNMS).
namespace Illuminate\Console {
    class Command {
        public function option(?string $key = null): mixed { return null; }
        public function info(string $msg): void {}
        public function line(string $msg): void {}
        public function warn(string $msg): void {}
        public function error(string $msg): void {}
        public const SUCCESS = 0;
        public const FAILURE = 1;
    }
}
namespace Illuminate\Support {
    class ServiceProvider {
        protected mixed $app;
        protected function mergeConfigFrom(string $path, string $key): void {}
        protected function loadViewsFrom(string $path, string $namespace): void {}
        protected function loadRoutesFrom(string $path): void {}
        protected function loadMigrationsFrom(string $path): void {}
        /** @param list<class-string> $commands */
        protected function commands(array $commands): void {}
    }
}
namespace Illuminate\Http\Client {
    class ConnectionException extends \RuntimeException {}
}

namespace Illuminate\Http {
    class Request {
        public object $attributes;
        public function user(): mixed { return null; }
        public function input(string $key, mixed $default = null): mixed { return $default; }
        public function query(?string $key = null, mixed $default = null): mixed { return $default; }
        public function has(string $key): bool { return false; }
        public function boolean(string $key, bool $default = false): bool { return $default; }
        public function only(mixed $keys): array { return []; }
        public function all(): array { return []; }
        public function file(string $key): mixed { return null; }
        public function header(string $key, mixed $default = null): mixed { return $default; }
        public function getContent(): string { return ''; }
    }
    class JsonResponse {}
    class RedirectResponse {}
}
namespace Illuminate\Database\Migrations {
    abstract class Migration {
        public function up(): void {}
        public function down(): void {}
    }
}
namespace Illuminate\Database\Schema {
    class Blueprint {
        public function __call(string $name, array $args): mixed { return $this; }
    }
}
namespace Illuminate\Support\Facades {
    class Schema {
        public static function hasTable(string $table): bool { return false; }
        public static function hasColumn(string $table, string $column): bool { return false; }
        public static function create(string $table, callable $callback): void {}
        public static function dropIfExists(string $table): void {}
    }
    class Log {
        public static function warning(string $message, array $context = []): void {}
        public static function error(string $message, array $context = []): void {}
        public static function __callStatic(string $n, array $a): void {}
    }
    class Cache {
        public static function get(string $key, mixed $default = null): mixed { return $default; }
        public static function put(string $key, mixed $value, mixed $ttl = null): bool { return true; }
        public static function has(string $key): bool { return false; }
        public static function forget(string $key): bool { return true; }
        public static function remember(string $key, mixed $ttl, callable $callback): mixed { return null; }
    }
    class Crypt {
        public static function encryptString(string $value): string { return $value; }
        public static function decryptString(string $payload): string { return $payload; }
    }
    class DB {
        public static function connection(?string $name = null): mixed { return null; }
        public static function table(string $table): mixed { return null; }
        public static function transaction(callable $callback, int $attempts = 1): mixed { return $callback(); }
        public static function __callStatic(string $n, array $a): mixed { return null; }
    }
    class Gate {
        public static function authorize(string $ability, mixed $args = null): void {}
        public static function allows(string $ability, mixed $args = null): bool { return false; }
    }
    class Http {
        public static function timeout(int|float $seconds): mixed { return null; }
        public static function connectTimeout(int|float $seconds): mixed { return null; }
        public static function __callStatic(string $n, array $a): mixed { return null; }
    }
    class Route {
        public static function middleware(mixed $middleware): mixed { return null; }
        public static function get(string $uri, mixed $action = null): mixed { return null; }
        public static function post(string $uri, mixed $action = null): mixed { return null; }
        public static function patch(string $uri, mixed $action = null): mixed { return null; }
        public static function delete(string $uri, mixed $action = null): mixed { return null; }
    }
    class Artisan {
        public static function call(string $command, array $parameters = []): int { return 0; }
        public static function output(): string { return ''; }
    }
}
namespace Illuminate\Routing\Middleware {
    class SubstituteBindings {}
}
namespace Illuminate\Contracts\Auth {
    interface Authenticatable {}
}
namespace Illuminate\Container {
    class Container { public static function getInstance(): self { return new self(); } public function bound(string $k): bool { return false; } public function make(string $k): mixed { return null; } }
}
namespace App\Models {
    class Device { public static function query(): mixed { return null; } public int $device_id = 0; public string $hostname = ''; public string $sysName = ''; public ?string $ip = null; public string $serial = ''; public string $hardware = ''; public string $version = ''; public string $os = ''; public int $disable_notify = 0; public function save(): bool { return true; } }
    class Port { public static function query(): mixed { return null; } }
    class Location { public static function query(): mixed { return null; } }
    class Link { public static function query(): mixed { return null; } }
    class Sensor { public static function query(): mixed { return null; } }
    class Plugin { public static function query(): mixed { return null; } }
    class AlertSchedule { public static function query(): mixed { return null; } public int $schedule_id = 0; public string $title = ''; public string $notes = ''; public int $recurring = 0; public mixed $start; public mixed $end; public function save(): bool { return true; } }
    class User implements \Illuminate\Contracts\Auth\Authenticatable { public function can(string $p): bool { return false; } public function hasRole(string $r): bool { return false; } }
}
namespace App\Plugins\Hooks {
    class DeviceOverviewHook {}
    class MenuEntryHook {}
    class PortTabHook {}
}
namespace App\View\Components\Device {
    class PageTabs { /** @var array<string, class-string> */ public static array $tabsClasses = []; }
}
namespace LibreNMS\Interfaces\Plugins {
    interface PluginManagerInterface {
        public function pluginEnabled(string $name): bool;
        public function publishHook(string $pluginName, string $hookClass, string $class): bool;
    }
}
namespace LibreNMS\Interfaces\Plugins\Hooks {
    interface DeviceOverviewHook {}
    interface MenuEntryHook {}
    interface PortTabHook {}
}
namespace LibreNMS\Interfaces\UI {
    interface DeviceTab {}
}
namespace {
    function config(string $key, mixed $default = null): mixed { return $default; }
    function env(string $key, mixed $default = null): mixed { return $default; }
    function url(string $path = ''): string { return $path; }
    function route(string $name, mixed $params = []): string { return $name; }
    function view(string $name, array $data = []): mixed { return null; }
    function abort(int|object $code, string $message = ''): never { exit(1); }
    function abort_unless(bool $condition, int $code, string $message = ''): void {}
    function response(mixed $content = '', int $status = 200, array $headers = []): mixed { return null; }
    function redirect(string $to = ''): mixed { return null; }
    function auth(): mixed { return null; }
    function app(?string $abstract = null): mixed { return null; }
    function storage_path(string $path = ''): string { return $path; }
    function session(?string $key = null): mixed { return null; }
    function request(?string $key = null, mixed $default = null): mixed { return null; }
}
