<?php

namespace App\Contracts;

use App\Models\ApiKey;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * ApiKeyServiceInterface
 *
 * Contrato para el servicio de gestión de API Keys.
 */
interface ApiKeyServiceInterface
{
    /**
     * Crear una nueva API Key
     *
     * @param  User  $user  Usuario propietario de la key
     * @param  string  $name  Nombre descriptivo
     * @param  list<string>  $scopes  Scopes permitidos
     * @param  DateTimeInterface|null  $expiresAt  Fecha de expiración
     * @param  string  $environment  Entorno (live o test)
     * @return array<string, mixed> Array con la key completa y el modelo ApiKey
     */
    public function create(User $user, string $name, array $scopes = [], ?DateTimeInterface $expiresAt = null, string $environment = 'live'): array;

    /**
     * Actualizar una API Key
     *
     * @param  string  $keyId  ID de la key
     * @param  array<string, mixed>  $data  Datos a actualizar
     */
    public function update(string $keyId, array $data): ApiKey;

    /**
     * Eliminar (revocar) una API Key
     *
     * @param  string  $keyId  ID de la key
     */
    public function revoke(string $keyId): bool;

    /**
     * Revocar TODAS las API Keys de un usuario, en todos sus tenants (p. ej. al bloquearlo o al restablecer su contraseña).
     *
     * @return int Número de keys revocadas
     */
    public function revokeAllForUser(int $userId, string $reason = 'blacklist'): int;

    /**
     * Rotar una API Key (crear nueva y mantener antigua por período de gracia)
     *
     * @param  string  $keyId  ID de la key a rotar
     * @param  string|null  $newName  Nombre para la nueva key (opcional)
     * @param  list<string>|null  $newScopes  Scopes para la nueva key (opcional)
     * @param  string  $environment  Entorno (live o test)
     * @return array<string, mixed> Array con la nueva key completa y el modelo ApiKey
     */
    public function rotate(string $keyId, ?string $newName = null, ?array $newScopes = null, string $environment = 'live'): array;

    /**
     * Autenticar la petición con su API Key (X-API-Key o Bearer): devuelve el usuario dueño.
     */
    public function authenticate(Request $request): ?User;

    /**
     * Validar una API Key
     *
     * @param  string  $key  Key completa (con prefijo)
     * @return ApiKey|null ApiKey si es válida, null si no
     */
    public function validate(string $key): ?ApiKey;

    /**
     * Buscar una API Key por ID
     *
     * @param  string  $keyId  ID de la key
     */
    public function find(string $keyId): ApiKey;

    /**
     * Listar API Keys de un usuario
     *
     * @param  User  $user  Usuario propietario
     * @param  int  $perPage  Elementos por página
     * @return LengthAwarePaginator<int, ApiKey>
     */
    public function list(User $user, int $perPage = 20): LengthAwarePaginator;

    /**
     * Verificar si una key tiene un scope específico
     *
     * @param  ApiKey  $apiKey  API Key
     * @param  string  $scope  Scope a verificar
     */
    public function hasScope(ApiKey $apiKey, string $scope): bool;

    /**
     * ¿Sigue el dueño de la key pudiendo conceder ese scope? (misma regla que al crearla; se aplica en cada petición)
     */
    public function ownerStillGrants(ApiKey $apiKey, string $scope): bool;
}
