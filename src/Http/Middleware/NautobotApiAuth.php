<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

/**
 * Dual-mode authentication middleware for stateless read-only plugin API & MCP endpoints:
 *
 * 1. If an `Authorization: Bearer <token>` header is present, validates it in constant time
 *    against the encrypted plugin API token (`NAUTOBOT_PLUGIN_API_TOKEN` / Settings UI).
 *    Valid tokens bypass browser session & CSRF checks and set `nautobot_bearer_auth=true`.
 *    Invalid tokens always fail closed with HTTP 401 JSON.
 * 2. If no Authorization header is sent, allows an authenticated LibreNMS web session user
 *    (subject to normal device/fleet authorization checks in controllers).
 */
final class NautobotApiAuth
{
    public const ATTR_BEARER = 'nautobot_bearer_auth';

    /** @param Closure(Request): mixed $next */
    public function handle(Request $request, Closure $next): mixed
    {
        if (! NautobotServiceProvider::isEnabled()) {
            return response()->json(['ok' => false, 'error' => 'Nautobot plugin is disabled.'], 403);
        }

        $header = trim((string) $request->header('Authorization', ''));
        if ($header !== '') {
            $token = '';
            if (stripos($header, 'Bearer ') === 0) {
                $token = trim(substr($header, 7));
            }
            $expected = trim((string) SettingsStore::get('api_token', ''));
            if ($expected === '' || $token === '' || ! hash_equals($expected, $token)) {
                return response()->json(['ok' => false, 'error' => 'Invalid or unconfigured Bearer API token.'], 401);
            }
            $request->attributes->set(self::ATTR_BEARER, true);

            return $next($request);
        }

        $user = $request->user();
        if ($user === null && function_exists('auth')) {
            try {
                $guard = auth();
                if (is_object($guard) && method_exists($guard, 'user')) {
                    $user = $guard->user();
                }
            } catch (\Throwable) {
            }
        }

        if ($user !== null) {
            $request->attributes->set(self::ATTR_BEARER, false);

            return $next($request);
        }

        return response()->json(['ok' => false, 'error' => 'Authentication required (Bearer token or active LibreNMS session).'], 401);
    }

    /** Check whether a raw bearer token matches the configured plugin API token in constant time. */
    public static function validateBearer(?string $provided, string $expected): bool
    {
        $p = trim((string) $provided);
        $e = trim($expected);
        if ($p === '' || $e === '') {
            return false;
        }

        return hash_equals($e, $p);
    }
}
