<?php

namespace App\Services;

use App\Contracts\SecurityServiceInterface;
use App\Contracts\SettingsServiceInterface;
use App\Exceptions\BusinessLogicException;
use App\Exceptions\SettingException;
use App\Models\Settings;
use App\Support\Settings\SettingDefinition;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * SettingsService
 *
 * Servicio para gestión de Settings:
 * - CRUD completo de Settings
 * - Validación de tipos
 * - Encriptación/desencriptación de valores
 * - Gestión de cache
 * - Logging de auditoría
 */
class SettingsService implements SettingsServiceInterface
{
    public function __construct(private readonly SecurityServiceInterface $security) {}

    /**
     * Cache TTL para settings (en segundos)
     */
    protected const CACHE_TTL = 3600; // 1 hora

    /**
     * Cache key prefix
     */
    protected const CACHE_PREFIX = 'setting:';

    /**
     * Crear un nuevo setting
     *
     * @param  array<string, mixed>  $data  Datos del setting
     * @return Settings Setting creado
     *
     * @throws BusinessLogicException Si el tipo o valor no son válidos
     */
    public function create(array $data): Settings
    {
        $data = $this->applyDefinition($data['key'] ?? null, $data);

        // Validar tipo si se proporciona
        if (isset($data['type']) && isset($data['value'])) {
            $this->validateType($data['value'], $this->asString($data['type']));
        }

        // Encriptar valor si is_encrypted es true
        if (isset($data['is_encrypted']) && $data['is_encrypted'] === true && isset($data['value'])) {
            $data['value'] = $this->encryptValue($this->asString($data['value']));
        }

        // Crear setting
        $setting = Settings::create($data);

        // Limpiar cache
        $this->clearCache($setting->key);

        // Registrar en ActivityLog
        LogService::logActivity('created', Settings::class, $setting->id, [
            'key' => $setting->key,
            'type' => $setting->type,
            'group' => $setting->group,
        ]);

        return $setting;
    }

    /**
     * Actualizar un setting existente
     *
     * @param  string  $id  ID del setting
     * @param  array<string, mixed>  $data  Datos a actualizar
     * @return Settings Setting actualizado
     *
     * @throws ModelNotFoundException Si el setting no existe
     * @throws BusinessLogicException Si el tipo o valor no son válidos
     */
    public function update(string $id, array $data): Settings
    {
        $setting = Settings::findOrFail($id);

        $data = $this->applyDefinition($data['key'] ?? $setting->key, $data);

        // Guardar valores anteriores para auditoría
        $oldValues = $setting->only(['key', 'value', 'type', 'group', 'is_public', 'is_encrypted']);

        // Validar tipo si se proporciona
        if (isset($data['type']) && isset($data['value'])) {
            $this->validateType($data['value'], $this->asString($data['type']));
        }

        // Manejar encriptación
        $wasEncrypted = $setting->is_encrypted;
        $willBeEncrypted = $data['is_encrypted'] ?? $wasEncrypted;

        if (isset($data['value'])) {
            // Si el nuevo valor debe estar encriptado, encriptarlo
            if ($willBeEncrypted) {
                // Verificar si el valor ya está encriptado (no intentar encriptar dos veces)
                try {
                    $this->decryptValue($this->asString($data['value']));
                    // Si se puede desencriptar, significa que ya está encriptado, no hacer nada
                } catch (\Exception $e) {
                    // Si no se puede desencriptar, significa que es un valor nuevo sin encriptar, encriptarlo
                    $data['value'] = $this->encryptValue($this->asString($data['value']));
                }
            }
            // Si el nuevo valor NO debe estar encriptado, asegurarse de que no lo esté
            // (el valor ya viene sin encriptar del request)
        } elseif ($wasEncrypted !== $willBeEncrypted) {
            // Si no se proporciona nuevo valor pero cambia el estado de encriptación
            if ($willBeEncrypted) {
                // Cambia de no encriptado a encriptado: encriptar el valor actual
                $data['value'] = $this->encryptValue($this->asString($setting->getDecryptedValue()));
            } else {
                // Cambia de encriptado a no encriptado: desencriptar el valor actual
                $data['value'] = $this->decryptValue((string) $setting->value);
            }
        }

        // Actualizar
        $setting->update($data);

        // Limpiar cache
        $this->clearCache($setting->key);

        // Registrar en ActivityLog
        LogService::logActivity('updated', Settings::class, $setting->id, [
            'before' => $oldValues,
            'after' => $setting->only(['key', 'value', 'type', 'group', 'is_public', 'is_encrypted']),
        ]);

        return $setting->fresh() ?? $setting;
    }

    /**
     * Eliminar un setting (soft delete)
     *
     * @param  string  $id  ID del setting
     * @return bool True si se eliminó correctamente
     *
     * @throws ModelNotFoundException Si el setting no existe
     */
    public function delete(string $id): bool
    {
        $setting = Settings::findOrFail($id);
        $key = $setting->key;

        // Eliminar
        $deleted = $setting->delete();

        // Limpiar cache
        $this->clearCache($key);

        // Registrar en ActivityLog
        LogService::logActivity('deleted', Settings::class, $setting->id, [
            'key' => $key,
            'type' => $setting->type,
            'group' => $setting->group,
        ]);

        return (bool) $deleted;
    }

    /**
     * Buscar setting por ID
     *
     * @param  string  $id  ID del setting
     * @return Settings Setting encontrado
     *
     * @throws ModelNotFoundException Si el setting no existe
     */
    public function find(string $id): Settings
    {
        return Settings::findOrFail($id);
    }

    /**
     * Buscar setting por key con cache
     *
     * @param  string  $key  Key del setting
     * @return Settings|null Setting encontrado o null
     */
    public function findByKey(string $key): ?Settings
    {
        $cacheKey = self::CACHE_PREFIX.$key;

        // Los settings son de PLATAFORMA: su caché no lleva prefijo de tenant (si no, una escritura
        // de plataforma no invalidaría la copia de cada tenant).
        /** @var Settings|null $setting */
        $setting = app(TenantContext::class)->withoutTenant(
            fn () => CacheService::remember($cacheKey, self::CACHE_TTL, fn () => Settings::byKey($key)->first())
        );

        return $setting;
    }

    /**
     * Obtener setting por key con valor por defecto
     *
     * @param  string  $key  Key del setting
     * @param  mixed  $default  Valor por defecto si no existe
     * @return mixed Valor del setting o valor por defecto
     */
    public function getByKey(string $key, $default = null)
    {
        $setting = $this->findByKey($key);

        if (! $setting) {
            return $default;
        }

        return $setting->getTypedValue();
    }

    /**
     * Obtener todos los settings de un grupo
     *
     * @param  string  $group  Grupo a buscar
     * @return Collection<int, Settings> Colección de settings
     */
    public function getByGroup(string $group): Collection
    {
        return Settings::byGroup($group)->get();
    }

    /**
     * Obtener solo settings públicos
     *
     * @return Collection<int, Settings> Colección de settings públicos
     */
    public function getPublic(): Collection
    {
        return Settings::public()->get();
    }

    /**
     * Listar settings con filtros y paginación
     *
     * @param  array<string, mixed>  $filters  Filtros a aplicar
     * @return LengthAwarePaginator<int, Settings> Resultados paginados
     */
    public function list(array $filters = []): LengthAwarePaginator
    {
        $query = Settings::query();

        // Filtrar por grupo
        if (! empty($filters['group']) && is_scalar($filters['group'])) {
            $query->byGroup((string) $filters['group']);
        }

        // Filtrar por is_public
        if (isset($filters['is_public'])) {
            $query->where('is_public', filter_var($filters['is_public'], FILTER_VALIDATE_BOOLEAN));
        }

        // Buscar por término
        if (isset($filters['search']) && ! empty($filters['search']) && is_scalar($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        // Ordenamiento
        $sortField = $filters['sort'] ?? 'created_at';
        $sortDirection = $filters['direction'] ?? 'desc';
        $allowedSortFields = ['key', 'group', 'created_at', 'updated_at'];

        if (is_string($sortField) && in_array($sortField, $allowedSortFields)) {
            $query->orderBy($sortField, $sortDirection === 'asc' ? 'asc' : 'desc');
        }

        // Paginación
        $perPage = $filters['per_page'] ?? 20;
        $perPage = min(max(1, is_scalar($perPage) ? (int) $perPage : 20), 100);

        return $query->paginate($perPage);
    }

    /**
     * Encriptar valor
     *
     * @param  string  $value  Valor a encriptar
     * @return string Valor encriptado
     */
    public function encryptValue(string $value): string
    {
        return $this->security->encrypt($value);
    }

    /**
     * Desencriptar valor
     *
     * @param  string  $encryptedValue  Valor encriptado
     * @return string Valor desencriptado
     *
     * @throws \Exception Si no se puede desencriptar
     */
    public function decryptValue(string $encryptedValue): string
    {
        /** @var string $value El contrato lo declara `mixed`, pero la implementación devuelve siempre texto. */
        $value = $this->security->decrypt($encryptedValue);

        return $value;
    }

    /**
     * Un valor de entrada que debe ser texto (los escalares se convierten como lo haría PHP al
     * pasarlos a un parámetro `string`; un array u objeto no es un valor válido).
     */
    private function asString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        throw BusinessLogicException::ruleViolation('El valor del setting debe ser un texto o un escalar');
    }

    /**
     * Validar que el valor coincida con el tipo especificado
     *
     * @param  mixed  $value  Valor a validar
     * @param  string  $type  Tipo esperado
     * @return bool True si es válido
     *
     * @throws BusinessLogicException Si el tipo o valor no son válidos
     */
    public function validateType(mixed $value, string $type): bool
    {
        $isValid = match ($type) {
            'string' => is_string($value),
            'integer' => is_numeric($value),
            'boolean' => is_bool($value) || in_array(strtolower(is_scalar($value) ? (string) $value : ''), ['true', 'false', '1', '0', 'yes', 'no']),
            'json' => is_string($value) && json_decode($value) !== null && json_last_error() === JSON_ERROR_NONE,
            'array' => is_array($value) || (is_string($value) && json_decode($value) !== null && is_array(json_decode($value, true))),
            default => false,
        };

        if (! $isValid) {
            throw BusinessLogicException::ruleViolation("El valor no coincide con el tipo '{$type}' especificado");
        }

        return true;
    }

    /**
     * Limpiar cache de un setting específico
     *
     * @param  string  $key  Key del setting a limpiar
     */
    public function clearCache(string $key): void
    {
        app(TenantContext::class)->withoutTenant(fn () => CacheService::forget(self::CACHE_PREFIX.$key));
    }

    /**
     * Si la key está declarada en `config/settings.php`, el valor se valida y normaliza con su
     * definición (tipo, rango, enum) y se fuerza el tipo de almacenamiento: una sola fuente de verdad
     * para el CRUD genérico y para el registro tipado (docs/settings-and-flags.md).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws SettingException
     */
    private function applyDefinition(mixed $key, array $data): array
    {
        $definition = is_string($key) ? SettingDefinition::find($key) : null;

        if ($definition === null) {
            return $data;
        }

        if (! $definition->platform) {
            throw SettingException::notEditable($definition->key, 'plataforma');
        }

        if (array_key_exists('value', $data) && $data['value'] !== null) {
            $data['value'] = $definition->encode($definition->normalize($definition->fromStorageInput($data['value'])));
        }

        $data['type'] = $definition->storageType();
        $data['is_encrypted'] = false;

        return $data;
    }
}
