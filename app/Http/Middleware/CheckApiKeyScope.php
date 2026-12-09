<?php

namespace App\Http\Middleware;

use App\Contracts\ApiKeyServiceInterface;
use App\Enums\ErrorCode;
use App\Helpers\ApiResponse;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Logging\SecurityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CheckApiKeyScope Middleware
 *
 * Middleware para verificar que la API Key tenga los scopes requeridos.
 * FALLA EN CERRADO: solo deja pasar una petición autenticada con API Key (guard `api-key`)
 * cuya key tenga al menos uno de los scopes. Sin API Key responde 401; una key sin scopes
 * no tiene acceso (el acceso total es el scope explícito `*`).
 *
 * Uso en rutas (siempre tras `auth:api-key`):
 * Route::get('/users', [Controller::class, 'method'])->middleware(['auth:api-key', 'api-key-scope:users.read']);
 * Route::post('/users', [Controller::class, 'method'])->middleware(['auth:api-key', 'api-key-scope:users.write,users.create']);
 */
class CheckApiKeyScope
{
    public function __construct(private readonly ApiKeyServiceInterface $apiKeys) {}

    /**
     * Handle an incoming request.
     *
     * @param  string  ...$scopes  Scopes requeridos (puede ser múltiples)
     */
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        // Verificar que la autenticación fue con API Key
        if ($request->attributes->get('authenticated_via') !== 'api-key') {
            return ApiResponse::error(
                'Esta ruta requiere una API Key',
                401,
                ['reason' => ['code' => 'API_KEY_REQUIRED']],
                'api_key_missing',
                ErrorCode::ApiKeyRequired,
            );
        }

        // Obtener API Key ID del request
        $apiKeyId = $request->attributes->get('api_key_id');

        if (! $apiKeyId) {
            return ApiResponse::error(
                'API Key no encontrada en el request',
                401,
                ['reason' => ['code' => 'API_KEY_NOT_FOUND']],
                'api_key_missing',
                ErrorCode::ApiKeyInvalid,
            );
        }

        // Obtener API Key (una revocada entre medias ya no existe)
        $apiKey = is_int($apiKeyId) || is_string($apiKeyId) ? ApiKey::query()->find($apiKeyId) : null;

        if (! $apiKey) {
            return ApiResponse::error(
                'API Key no encontrada',
                401,
                ['reason' => ['code' => 'API_KEY_NOT_FOUND']],
                'api_key_not_found',
                ErrorCode::ApiKeyInvalid,
            );
        }

        // Sin scopes declarados en la ruta basta con una API Key válida
        if (empty($scopes)) {
            return $next($request);
        }

        // Verificar si la key tiene alguno de los scopes requeridos
        // Si se pasan múltiples scopes, la key necesita tener al menos uno
        // Además, el dueño debe seguir pudiendo concederlo (si perdió el rol o el permiso, la key no vale).
        $hasScope = false;
        $checkedScopes = [];

        foreach ($scopes as $scope) {
            $checkedScopes[] = $scope;
            if ($apiKey->hasScope($scope) && $this->apiKeys->ownerStillGrants($apiKey, $scope)) {
                $hasScope = true;
                break;
            }
        }

        if (! $hasScope) {
            // Registrar intento de acceso denegado por falta de scope
            $user = $apiKey->user;
            SecurityLogger::logPermissionDenied(
                $user instanceof User ? $user : null,
                'api_key_scope_required: '.implode('|', $checkedScopes),
                $request->path(),
                $request
            );

            return ApiResponse::error(
                'La API Key no tiene los scopes necesarios para realizar esta acción',
                403,
                ['reason' => ['code' => 'INSUFFICIENT_SCOPES', 'required_scopes' => $checkedScopes, 'api_key_scopes' => $apiKey->scopes ?? []]],
                'scope_denied',
                ErrorCode::InsufficientScope,
            );
        }

        return $next($request);
    }
}
