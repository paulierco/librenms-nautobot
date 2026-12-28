<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\SettingsStore;

/**
 * Bearer-only authentication middleware for stateless read-only plugin API & MCP routes
 * (`/api/nautobot/v1/*`).
 *
 * Validates `Authorization: Bearer <token>` in constant time against the encrypted
 * plugin API token (`NAUTOBOT_PLUGIN_API_TOKEN` / Settings UI). Fails closed with HTTP 401
 * when the token is unconfigured, missing, malformed, or invalid.
 *
 * Security note: this token bypasses per-device LibreNMS permissions and grants read-only
 * access to the entire fleet. Browser session users should use the session-authenticated
 * `/device/{device}/nautobot/*` and `/plugin/nautobot/*` routes instead.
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
        $token = '';
        if (stripos($header, 'Bearer ') === 0) {
            $token = trim(substr($header, 7));
        }

        $expected = trim((string) SettingsStore::get('api_token', ''));
        if (! self::validateBearer($token, $expected)) {
            return response()->json(['ok' => false, 'error' => 'Invalid or missing Bearer API token.'], 401);
        }

        $request->attributes->set(self::ATTR_BEARER, true);

        return $next($request);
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
