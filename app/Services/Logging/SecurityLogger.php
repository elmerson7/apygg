<?php

namespace App\Services\Logging;

use App\Helpers\Redactor;
use App\Models\ApiKey;
use App\Models\Logs\SecurityLog;
use App\Models\User;
use App\Services\LogService;
use Illuminate\Http\Request;

/**
 * SecurityLogger
 *
 * Logger especializado para registrar eventos de seguridad.
 * Registra permisos denegados, actividades sospechosas, bloqueos de cuenta, etc.
 */
class SecurityLogger
{
    /**
     * Registrar permiso denegado
     *
     * @param  User|null  $user  Usuario que intentó acceder
     * @param  string  $permission  Permiso requerido
     * @param  string|null  $resource  Recurso al que intentó acceder
     * @param  Request|null  $request  Request actual
     */
    public static function logPermissionDenied(
        ?User $user,
        string $permission,
        ?string $resource = null,
        ?Request $request = null
    ): ?SecurityLog {
        try {
            $request = $request ?? request();

            return SecurityLog::create([
                'user_id' => $user?->id,
                'event_type' => SecurityLog::EVENT_PERMISSION_DENIED,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'details' => [
                    'permission' => $permission,
                    'resource' => $resource,
                    'route' => $request->route()?->getName(),
                    'url' => $request->fullUrl(),
                    'method' => $request->method(),
                    'denied_at' => now()->toIso8601String(),
                ],
            ]);
        } catch (\Exception $e) {
            LogService::error('Failed to log permission denied', [
                'user_id' => $user?->id,
                'permission' => $permission,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Registrar actividad sospechosa
     *
     * @param  string  $description  Descripción de la actividad sospechosa
     * @param  User|null  $user  Usuario relacionado
     * @param  array<string, mixed>  $details  Detalles adicionales
     * @param  Request|null  $request  Request actual
     */
    public static function logSuspiciousActivity(
        string $description,
        ?User $user = null,
        array $details = [],
        ?Request $request = null
    ): ?SecurityLog {
        try {
            $request = $request ?? request();

            $log = SecurityLog::create([
                'user_id' => $user?->id,
                'event_type' => SecurityLog::EVENT_SUSPICIOUS_ACTIVITY,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'details' => array_merge([
                    'description' => $description,
                    'detected_at' => now()->toIso8601String(),
                    'route' => $request->route()?->getName(),
                    'url' => $request->fullUrl(),
                ], self::redactDetails($details)),
            ]);

            // Log crítico para actividades sospechosas (solo si no estamos en modo testing)
            // Verificar tanto runningUnitTests como APP_ENV para mayor seguridad
            $isTesting = app()->runningUnitTests()
                || app()->runningInConsole()
                || config('app.env') === 'testing';

            if (! $isTesting) {
                LogService::critical('Suspicious activity detected', [
                    'user_id' => $user?->id,
                    'description' => $description,
                    'details' => Redactor::redact($details),
                ]);
            }

            return $log;
        } catch (\Exception $e) {
            LogService::error('Failed to log suspicious activity', [
                'user_id' => $user?->id,
                'description' => $description,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Registrar bloqueo de cuenta
     *
     * @param  User  $user  Usuario bloqueado
     * @param  string  $reason  Razón del bloqueo
     * @param  User|null  $blockedBy  Usuario que bloqueó (si es admin)
     */
    public static function logAccountLocked(
        User $user,
        string $reason,
        ?User $blockedBy = null
    ): ?SecurityLog {
        try {
            return SecurityLog::create([
                'user_id' => $user->id,
                'event_type' => SecurityLog::EVENT_ACCOUNT_LOCKED,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'details' => [
                    'reason' => $reason,
                    'locked_by' => $blockedBy?->id,
                    'locked_at' => now()->toIso8601String(),
                ],
            ]);
        } catch (\Exception $e) {
            LogService::error('Failed to log account locked', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Registrar desbloqueo de cuenta
     *
     * @param  User  $user  Usuario desbloqueado
     * @param  User|null  $unlockedBy  Usuario que desbloqueó (si es admin)
     */
    public static function logAccountUnlocked(
        User $user,
        ?User $unlockedBy = null
    ): ?SecurityLog {
        try {
            return SecurityLog::create([
                'user_id' => $user->id,
                'event_type' => SecurityLog::EVENT_ACCOUNT_UNLOCKED,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'details' => [
                    'unlocked_by' => $unlockedBy?->id,
                    'unlocked_at' => now()->toIso8601String(),
                ],
            ]);
        } catch (\Exception $e) {
            LogService::error('Failed to log account unlocked', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Registrar uso de API Key
     *
     * @param  ApiKey  $apiKey  API Key utilizada
     * @param  Request|null  $request  Request actual
     */
    public static function logApiKeyUsage(
        ApiKey $apiKey,
        ?Request $request = null
    ): ?SecurityLog {
        try {
            $request = $request ?? request();

            return SecurityLog::create([
                'trace_id' => LogService::getTraceId(),
                'user_id' => $apiKey->user_id,
                'event_type' => SecurityLog::EVENT_API_KEY_USED,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'details' => [
                    'api_key_id' => $apiKey->id,
                    'api_key_name' => $apiKey->name,
                    'route' => $request->route()?->getName(),
                    'url' => $request->fullUrl(),
                    'method' => $request->method(),
                    'used_at' => now()->toIso8601String(),
                ],
            ]);
        } catch (\Exception $e) {
            LogService::error('Failed to log API Key usage', [
                'api_key_id' => $apiKey->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Registrar evento de seguridad personalizado
     *
     * @param  string  $eventType  Tipo de evento (debe ser uno de los EVENT_*)
     * @param  User|null  $user  Usuario relacionado
     * @param  array<string, mixed>  $details  Detalles del evento
     * @param  Request|null  $request  Request actual
     */
    public static function logEvent(
        string $eventType,
        ?User $user = null,
        array $details = [],
        ?Request $request = null
    ): ?SecurityLog {
        try {
            $request = $request ?? request();

            return SecurityLog::create([
                'user_id' => $user?->id,
                'event_type' => $eventType,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'details' => array_merge([
                    'logged_at' => now()->toIso8601String(),
                ], self::redactDetails($details)),
            ]);
        } catch (\Exception $e) {
            LogService::error('Failed to log security event', [
                'event_type' => $eventType,
                'user_id' => $user?->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private static function redactDetails(array $details): array
    {
        /** @var array<string, mixed> $redacted */
        $redacted = Redactor::redact($details);

        return $redacted;
    }
}
