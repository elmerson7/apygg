<?php

namespace App\Http\Middleware;

use App\Contracts\SecurityServiceInterface;
use App\Enums\ErrorCode;
use App\Helpers\ApiResponse;
use App\Services\LogService;
use App\Support\ApiPath;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * IpWhitelistMiddleware
 *
 * Middleware para restringir acceso a endpoints críticos solo desde IPs permitidas.
 * Utiliza SecurityServiceInterface para verificar IPs y soporta rangos CIDR.
 */
class IpWhitelistMiddleware
{
    public function __construct(private readonly SecurityServiceInterface $security) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip() ?? '';
        $path = ApiPath::path($request);

        // Verificar si la IP está en blacklist global
        if ($this->isIpBlacklisted($ip)) {
            $this->logBlockedAttempt($request, $ip, 'IP está en blacklist global');

            return $this->buildBlockedResponse();
        }

        // Verificar si la ruta requiere whitelist
        if (! $this->requiresWhitelist($path)) {
            return $next($request);
        }

        // Obtener whitelist específica para este endpoint o usar la global
        $whitelist = $this->getWhitelistForEndpoint($path);

        // Verificar si la IP está permitida
        if (! $this->security->isIpWhitelisted($ip, $whitelist)) {
            $this->logBlockedAttempt($request, $ip, 'IP no está en whitelist');

            return $this->buildBlockedResponse();
        }

        return $next($request);
    }

    /**
     * Verificar si la IP está en blacklist global
     */
    protected function isIpBlacklisted(string $ip): bool
    {
        /** @var list<string> $blacklist */
        $blacklist = config('security.ip_blacklist', []);

        if (empty($blacklist)) {
            return false;
        }

        foreach ($blacklist as $blockedIp) {
            // Soporte para rangos CIDR
            if (str_contains($blockedIp, '/')) {
                if ($this->ipInRange($ip, $blockedIp)) {
                    return true;
                }
            } elseif ($ip === $blockedIp) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verificar si IP está en rango CIDR
     *
     * @param  string  $range  Rango CIDR (ej: 192.168.1.0/24)
     */
    protected function ipInRange(string $ip, string $range): bool
    {
        [$subnet, $mask] = explode('/', $range);
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        $maskLong = -1 << (32 - (int) $mask);

        return ($ipLong & $maskLong) === ($subnetLong & $maskLong);
    }

    /**
     * Verificar si la ruta requiere whitelist
     */
    protected function requiresWhitelist(string $path): bool
    {
        /** @var list<string> $criticalEndpoints */
        $criticalEndpoints = config('security.critical_endpoints', []);

        if (empty($criticalEndpoints)) {
            return false; // Si no hay endpoints críticos configurados, no requiere whitelist
        }

        foreach ($criticalEndpoints as $pattern) {
            if ($this->matchesPattern($path, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Obtener whitelist específica para el endpoint o usar la global
     *
     * @return list<string>|null
     */
    protected function getWhitelistForEndpoint(string $path): ?array
    {
        /** @var array<string, list<string>> $endpointWhitelists */
        $endpointWhitelists = config('security.endpoint_whitelists', []);

        foreach ($endpointWhitelists as $pattern => $whitelist) {
            if ($this->matchesPattern($path, $pattern)) {
                return $whitelist;
            }
        }

        // Si no hay whitelist específica, usar la global
        /** @var list<string> $globalWhitelist */
        $globalWhitelist = config('security.ip_whitelist', []);

        return ! empty($globalWhitelist) ? $globalWhitelist : null;
    }

    /**
     * Verificar si la ruta coincide con un patrón
     */
    protected function matchesPattern(string $path, string $pattern): bool
    {
        // Convertir patrón wildcard a regex
        $pattern = str_replace('\\*', '.*', preg_quote($pattern, '/'));

        return (bool) preg_match("/^{$pattern}$/", $path);
    }

    /**
     * Registrar intento bloqueado
     */
    protected function logBlockedAttempt(Request $request, string $ip, string $reason): void
    {
        if (! config('security.log_blocked_attempts', true)) {
            return;
        }

        try {
            LogService::logSecurity('ip_blocked', "Intento de acceso bloqueado: {$reason}", [
                'ip' => $ip,
                'path' => $request->path(),
                'method' => $request->method(),
                'user_agent' => $request->userAgent(),
                'reason' => $reason,
            ]);
        } catch (\Exception $e) {
            // Silenciar errores de logging
        }
    }

    /**
     * Construir respuesta de acceso bloqueado
     */
    protected function buildBlockedResponse(): Response
    {
        $message = config('security.blocked_message', 'Acceso denegado desde esta dirección IP.');

        return ApiResponse::error(
            is_string($message) ? $message : 'Acceso denegado desde esta dirección IP.',
            403,
            ['reason' => ['code' => 'IP_NOT_ALLOWED']],
            'access_denied',
            ErrorCode::IpNotAllowed,
        );
    }
}
