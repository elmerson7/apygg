<?php

namespace App\Services;

use App\Contracts\PermissionServiceInterface;
use App\Exceptions\BusinessLogicException;
use App\Models\Permission;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * PermissionService
 *
 * Servicio para gestión de permisos del sistema RBAC:
 * - CRUD completo de permisos
 * - Validaciones
 * - Búsqueda y filtrado
 */
class PermissionService implements PermissionServiceInterface
{
    /**
     * Cache TTL para permisos (en segundos)
     */
    protected const CACHE_TTL = 3600; // 1 hora

    /**
     * Cache key prefix
     */
    protected const CACHE_PREFIX = 'permission:';

    /**
     * Crear un nuevo permiso
     *
     * @param  array<string, mixed>  $data  Datos del permiso ['name', 'display_name', 'resource', 'action', 'description']
     *
     * @throws BusinessLogicException Si el nombre ya existe o los datos son inválidos
     */
    public function create(array $data): Permission
    {
        // Validar datos requeridos
        $this->validatePermissionData($data);
        $name = $data['name'];
        if (! is_string($name)) {
            throw BusinessLogicException::ruleViolation('El nombre del permiso es requerido');
        }

        // Validar que el nombre sea único
        if (Permission::where('name', $name)->exists()) {
            throw BusinessLogicException::ruleViolation("El permiso '{$name}' ya existe");
        }

        // Validar formato de nombre (debe ser resource.action)
        if (! $this->validateNameFormat($name)) {
            throw BusinessLogicException::ruleViolation(
                "El nombre del permiso debe seguir el formato 'recurso.accion' (ej: 'users.create')"
            );
        }

        /** @var Permission $permission */
        $permission = Permission::create([
            'name' => $name,
            'display_name' => $data['display_name'] ?? $name,
            'resource' => $data['resource'] ?? $this->extractResource($name),
            'action' => $data['action'] ?? $this->extractAction($name),
            'description' => $data['description'] ?? null,
        ]);

        // Limpiar cache
        $this->clearCache();

        // Log de auditoría
        LogService::info('Permiso creado', [
            'permission_id' => $permission->id,
            'permission_name' => $permission->name,
        ], 'activity');

        return $permission;
    }

    /**
     * Actualizar un permiso existente
     *
     * @param  string  $permissionId  ID del permiso
     * @param  array<string, mixed>  $data  Datos a actualizar
     *
     * @throws ModelNotFoundException Si el permiso no existe
     * @throws BusinessLogicException Si los datos son inválidos
     */
    public function update(int|string $permissionId, array $data): Permission
    {
        $permission = $this->find($permissionId);

        // Validar formato de nombre si se está cambiando
        if (isset($data['name']) && $data['name'] !== $permission->name) {
            $name = $data['name'];
            if (! is_string($name)) {
                throw BusinessLogicException::ruleViolation('El nombre del permiso debe ser texto');
            }

            // Validar que el nombre sea único
            if (Permission::where('name', $name)->where('id', '!=', $permissionId)->exists()) {
                throw BusinessLogicException::ruleViolation("El permiso '{$name}' ya existe");
            }

            // Validar formato
            if (! $this->validateNameFormat($name)) {
                throw BusinessLogicException::ruleViolation(
                    "El nombre del permiso debe seguir el formato 'recurso.accion' (ej: 'users.create')"
                );
            }
        }

        $permission->update($data);

        // Limpiar cache
        $this->clearCache($permissionId);

        // Log de auditoría
        LogService::info('Permiso actualizado', [
            'permission_id' => $permissionId,
            'permission_name' => $permission->name,
            'changes' => $data,
        ], 'activity');

        return $permission->fresh() ?? $permission;
    }

    /**
     * Eliminar un permiso
     *
     * @param  string  $permissionId  ID del permiso
     *
     * @throws ModelNotFoundException Si el permiso no existe
     * @throws \Exception Si el permiso está asignado a roles
     */
    public function delete(int|string $permissionId): bool
    {
        $permission = $this->find($permissionId);

        // Verificar si está asignado a roles
        if ($permission->roles()->count() > 0) {
            throw BusinessLogicException::ruleViolation(
                "No se puede eliminar el permiso '{$permission->name}' porque está asignado a roles"
            );
        }

        $permissionName = $permission->name;
        $deleted = $permission->delete();

        // Limpiar cache
        $this->clearCache($permissionId);

        // Log de auditoría
        LogService::info('Permiso eliminado', [
            'permission_id' => $permissionId,
            'permission_name' => $permissionName,
        ], 'activity');

        return (bool) $deleted;
    }

    /**
     * Buscar un permiso por ID
     *
     * @param  string  $permissionId  ID del permiso
     *
     * @throws ModelNotFoundException Si el permiso no existe
     */
    public function find(int|string $permissionId): Permission
    {
        $cacheKey = self::CACHE_PREFIX.$permissionId;

        /** @var Permission $permission */
        $permission = CacheService::remember($cacheKey, self::CACHE_TTL, function () use ($permissionId) {
            return Permission::with('roles')->findOrFail($permissionId);
        });

        return $permission;
    }

    /**
     * Buscar un permiso por nombre
     *
     * @param  string  $name  Nombre del permiso
     */
    public function findByName(string $name): ?Permission
    {
        $cacheKey = self::CACHE_PREFIX.'name:'.$name;

        /** @var Permission|null $permission */
        $permission = CacheService::remember($cacheKey, self::CACHE_TTL, function () use ($name) {
            return Permission::where('name', $name)->first();
        });

        return $permission;
    }

    /**
     * Listar todos los permisos con paginación
     *
     * @param  array<string, mixed>  $filters  Filtros ['search', 'resource', 'action', 'per_page']
     * @return LengthAwarePaginator<int, Permission>
     */
    public function list(array $filters = []): LengthAwarePaginator
    {
        $rawPerPage = $filters['per_page'] ?? 20;
        $perPage = min(max(1, is_scalar($rawPerPage) ? (int) $rawPerPage : 20), 500);
        $search = $filters['search'] ?? null;
        $resource = $filters['resource'] ?? null;
        $action = $filters['action'] ?? null;

        $query = Permission::with('roles');

        // Aplicar búsqueda si existe
        if ($search && is_scalar($search)) {
            $term = (string) $search;
            // Búsqueda usando where en lugar de search (compatible con Spatie)
            $query->where(function ($q) use ($term) {
                $q->where('name', 'ilike', "%{$term}%")
                    ->orWhere('display_name', 'ilike', "%{$term}%")
                    ->orWhere('description', 'ilike', "%{$term}%");
            });
        }

        // Aplicar filtro por recurso
        if ($resource && is_scalar($resource)) {
            $query->forResource((string) $resource);
        }

        // Aplicar filtro por acción
        if ($action && is_scalar($action)) {
            $query->forAction((string) $action);
        }

        return $query->orderBy('resource')->orderBy('action')->paginate($perPage);
    }

    /**
     * Obtener todos los permisos sin paginación
     */
    public function all(): Collection
    {
        $cacheKey = self::CACHE_PREFIX.'all';

        /** @var Collection<int, Permission> $permissions */
        $permissions = CacheService::remember($cacheKey, self::CACHE_TTL, function () {
            return Permission::with('roles')->orderBy('resource')->orderBy('action')->get();
        });

        return $permissions;
    }

    /**
     * Obtener permisos por recurso
     *
     * @param  string  $resource  Nombre del recurso
     */
    public function getByResource(string $resource): Collection
    {
        $cacheKey = self::CACHE_PREFIX.'resource:'.$resource;

        /** @var Collection<int, Permission> $permissions */
        $permissions = CacheService::remember($cacheKey, self::CACHE_TTL, function () use ($resource) {
            return Permission::forResource($resource)->orderBy('action')->get();
        });

        return $permissions;
    }

    /**
     * Obtener permisos por acción
     *
     * @param  string  $action  Nombre de la acción
     */
    public function getByAction(string $action): Collection
    {
        $cacheKey = self::CACHE_PREFIX.'action:'.$action;

        /** @var Collection<int, Permission> $permissions */
        $permissions = CacheService::remember($cacheKey, self::CACHE_TTL, function () use ($action) {
            return Permission::forAction($action)->orderBy('resource')->get();
        });

        return $permissions;
    }

    /**
     * Obtener permisos por recurso y acción
     *
     * @param  string  $resource  Nombre del recurso
     * @param  string  $action  Nombre de la acción
     */
    public function getByResourceAndAction(string $resource, string $action): Collection
    {
        $cacheKey = self::CACHE_PREFIX.'resource:'.$resource.':action:'.$action;

        /** @var Collection<int, Permission> $permissions */
        $permissions = CacheService::remember($cacheKey, self::CACHE_TTL, function () use ($resource, $action) {
            return Permission::forResourceAndAction($resource, $action)->get();
        });

        return $permissions;
    }

    /**
     * Validar datos del permiso
     *
     * @param  array<string, mixed>  $data  Datos a validar
     *
     * @throws BusinessLogicException Si los datos son inválidos
     */
    public function validatePermissionData(array $data): void
    {
        if (empty($data['name'])) {
            throw BusinessLogicException::ruleViolation('El nombre del permiso es requerido');
        }
    }

    /**
     * Validar formato del nombre del permiso (debe ser resource.action)
     *
     * @param  string  $name  Nombre del permiso
     */
    public function validateNameFormat(string $name): bool
    {
        // Formato esperado: recurso.accion (ej: users.create, posts.update)
        return (bool) preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_-]*$/', $name);
    }

    /**
     * Validar que el nombre del permiso sea único
     *
     * @param  string  $name  Nombre del permiso
     * @param  string|null  $excludeId  ID a excluir de la validación (para updates)
     */
    public function validateNameUnique(string $name, ?string $excludeId = null): bool
    {
        $query = Permission::where('name', $name);

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return ! $query->exists();
    }

    /**
     * Validar recurso y acción
     *
     * @param  string  $resource  Nombre del recurso
     * @param  string  $action  Nombre de la acción
     */
    public function validateResourceAction(string $resource, string $action): bool
    {
        // Validar que el recurso y acción sean válidos (solo letras, números y guiones bajos)
        $resourceValid = (bool) preg_match('/^[a-z][a-z0-9_]*$/', $resource);
        $actionValid = (bool) preg_match('/^[a-z][a-z0-9_]*$/', $action);

        return $resourceValid && $actionValid;
    }

    /**
     * Extraer el recurso del nombre del permiso
     *
     * @param  string  $name  Nombre del permiso (formato: resource.action)
     */
    protected function extractResource(string $name): string
    {
        $parts = explode('.', $name);

        return $parts[0];
    }

    /**
     * Extraer la acción del nombre del permiso
     *
     * @param  string  $name  Nombre del permiso (formato: resource.action)
     */
    protected function extractAction(string $name): string
    {
        $parts = explode('.', $name);

        return $parts[1] ?? '';
    }

    /**
     * Limpiar cache de permisos
     *
     * @param  int|string|null  $permissionId  ID específico del permiso o null para limpiar todo
     */
    protected function clearCache(int|string|null $permissionId = null): void
    {
        if ($permissionId) {
            CacheService::forget(self::CACHE_PREFIX.$permissionId);
            $permission = Permission::find($permissionId);
            if ($permission) {
                CacheService::forget(self::CACHE_PREFIX.'name:'.$permission->name);
                if ($permission->resource) {
                    CacheService::forget(self::CACHE_PREFIX.'resource:'.$permission->resource);
                }
                if ($permission->action) {
                    CacheService::forget(self::CACHE_PREFIX.'action:'.$permission->action);
                }
            }
        }

        // Limpiar cache de lista completa
        CacheService::forget(self::CACHE_PREFIX.'all');
    }
}
