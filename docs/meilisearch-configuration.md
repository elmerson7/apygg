# Configuración de Meilisearch

## Descripción

Meilisearch es un motor de búsqueda full-text rápido y moderno. Laravel Scout proporciona una abstracción simple para integrar Meilisearch con Laravel.

## Instalación

Las dependencias ya están instaladas:
- `laravel/scout` ^11.11
- `meilisearch/meilisearch-php` ^1.15

## Configuración

### Variables de Entorno

```env
# Driver de búsqueda (meilisearch, algolia, database, null)
SCOUT_DRIVER=meilisearch

# Prefijo para índices (útil para multi-tenant)
SCOUT_PREFIX=

# Usar colas para sincronización (recomendado para producción)
SCOUT_QUEUE=true

# Host de Meilisearch
MEILISEARCH_HOST=http://meilisearch:7700

# Master Key de Meilisearch (valor por defecto: masterKey para desarrollo)
MEILISEARCH_KEY=masterKey

# Prefijo para configuración de índices
MEILISEARCH_INDEX_SETTINGS_PREFIX=
```

### Docker Compose

El servicio Meilisearch está configurado en `docker-compose.yml`:

```yaml
meilisearch:
  image: getmeili/meilisearch:v1.16
  container_name: apygg-meili
  profiles: ["dev", "staging", "prod"]
  environment:
    MEILI_MASTER_KEY: ${MEILISEARCH_KEY:-masterKey}
    MEILI_ENV: ${APP_ENV:-production}
    MEILI_NO_ANALYTICS: ${MEILISEARCH_NO_ANALYTICS:-true}
  ports:
    - "8013:7700"
  volumes:
    - meilidata:/meili_data
```

### Iniciar Servicio

```bash
# Desarrollo
docker compose --profile dev up -d meilisearch

# Producción
docker compose --profile prod up -d meilisearch
```

## Configuración de Scout

### Batch Size

El tamaño de batch está configurado en `config/scout.php`:

```php
'chunk' => [
    'searchable' => 500,    // Registros a indexar por batch
    'unsearchable' => 500,  // Registros a eliminar por batch
],
```

**Recomendaciones:**
- **Desarrollo**: 500 (por defecto)
- **Producción**: 500-1000 (ajustar según recursos del servidor)

### Sincronización

#### Automática

Scout sincroniza automáticamente cuando:
- Se crea un modelo (`created`)
- Se actualiza un modelo (`updated`)
- Se elimina un modelo (`deleted`)

#### Manual

```bash
# Sincronizar todos los modelos
php artisan scout:import "App\Models\User"

# Sincronizar modelo específico
php artisan scout:import "App\Models\User"

# Sincronizar con cola
php artisan scout:import "App\Models\User" --queue

# Flush (eliminar todos los índices)
php artisan scout:flush "App\Models\User"
```

### Colas

Para mejor rendimiento, activa la sincronización mediante colas:

```env
SCOUT_QUEUE=true
```

Esto enviará las operaciones de indexación a la cola de Redis.

## Uso Básico

### Hacer un Modelo Searchable

El modelo `User` ya está configurado como searchable. Ejemplo de implementación:

```php
use App\Traits\Searchable;

class User extends Model
{
    use Searchable;

    /**
     * Get the indexable data array for the model.
     * Sobrescribe el método del trait Searchable para personalizar los campos indexables.
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at?->timestamp,
            'timezone' => $this->timezone,
            'created_at' => $this->created_at->timestamp,
            'updated_at' => $this->updated_at->timestamp,
            'is_admin' => $this->isAdmin(),
            'roles' => $this->roles->pluck('name')->toArray(),
            'role_ids' => $this->roles->pluck('id')->toArray(),
        ];
    }

    /**
     * Campos que deben ser filtrables en Meilisearch.
     */
    public function getFilterableAttributes(): array
    {
        return [
            'email_verified_at',
            'timezone',
            'is_admin',
            'roles',
            'role_ids',
            'created_at',
        ];
    }

    /**
     * Campos que deben ser ordenables en Meilisearch.
     */
    public function getSortableAttributes(): array
    {
        return [
            'name',
            'email',
            'created_at',
            'updated_at',
            'email_verified_at',
        ];
    }
}
```

### Búsqueda

```php
// Búsqueda simple
$users = User::search('john')->get();

// Búsqueda con paginación
$users = User::search('john')->paginate(20);

// Búsqueda con filtros (usando los atributos configurados)
$users = User::search('admin')
    ->where('is_admin', true)
    ->get();

// Búsqueda por roles
$users = User::search('john')
    ->where('roles', 'admin')
    ->get();

// Búsqueda con múltiples filtros
$users = User::search('test')
    ->where('is_admin', false)
    ->where('email_verified_at', '!=', null)
    ->get();

// Búsqueda con ordenamiento
$users = User::search('john')
    ->orderBy('created_at', 'desc')
    ->get();

// Búsqueda usando métodos helper del trait Searchable
$users = User::searchWithFilters('admin', ['is_admin' => true]);
$users = User::searchWithSort('john', 'created_at', 'desc');
$users = User::searchPaginated('test', 20, 1);
```

## Configuración Avanzada

### Configurar Índices

En `config/scout.php`:

```php
'meilisearch' => [
    'host' => env('MEILISEARCH_HOST', 'http://localhost:7700'),
    'key' => env('MEILISEARCH_KEY') ?: 'masterKey', // Valor por defecto para desarrollo
    'index-settings' => [
        'users' => [
            'filterableAttributes' => [
                'email_verified_at',
                'timezone',
                'is_admin',
                'roles',
                'role_ids',
                'created_at',
            ],
            'sortableAttributes' => [
                'name',
                'email',
                'created_at',
                'updated_at',
                'email_verified_at',
            ],
            'searchableAttributes' => [
                'name',
                'email',
                'roles',
            ],
            'rankingRules' => [
                'words',
                'typo',
                'proximity',
                'attribute',
                'sort',
                'exactness',
            ],
        ],
    ],
],
```

### Filtros y Facetas

Los filtros disponibles para el modelo `User` están configurados en `config/scout.php` y en el método `getFilterableAttributes()` del modelo:

```php
// Búsqueda con filtros disponibles
$users = User::search('admin')
    ->where('is_admin', true)
    ->get();

// Filtrar por roles
$users = User::search('john')
    ->where('roles', 'admin')
    ->get();

// Filtrar por timezone
$users = User::search('test')
    ->where('timezone', 'America/Mexico_City')
    ->get();

// Filtrar por email verificado
$users = User::search('user')
    ->where('email_verified_at', '!=', null)
    ->get();

// Múltiples filtros combinados
$users = User::search('admin')
    ->where('is_admin', true)
    ->where('email_verified_at', '!=', null)
    ->orderBy('created_at', 'desc')
    ->paginate(20);
```

## Comandos Útiles

### Comandos Artisan

```bash
# Sincronizar configuración de índices (filtros, ordenamiento, etc.)
php artisan scout:sync-index-settings

# Importar modelo específico a Meilisearch
php artisan scout:import "App\Models\User"

# Importar con cola (recomendado para grandes volúmenes)
php artisan scout:import "App\Models\User" --queue

# Limpiar todos los registros de un modelo del índice
php artisan scout:flush "App\Models\User"

# Crear un índice manualmente
php artisan scout:index "users"

# Eliminar un índice
php artisan scout:delete-index "users"

# Eliminar todos los índices
php artisan scout:delete-all-indexes
```

### Comandos Makefile (Recomendados)

```bash
# Sincronizar configuración de índices e importar datos del modelo User
make scout

# Otros comandos de Scout, dentro del contenedor (make art ejecuta php artisan)
make art cmd='scout:import "App\Models\User"'
make art cmd='scout:flush "App\Models\User"'
make art cmd='scout:sync-index-settings'
```

> No existen los targets `make scout-import`, `make scout-flush`, `make scout-reset` ni `make scout-sync`:
> el único target es `make scout`.

### Verificación Directa con Meilisearch

```bash
# Verificar estado de Meilisearch
curl http://localhost:8013/health

# Ver índices (requiere autenticación)
curl -H "Authorization: Bearer masterKey" http://localhost:8013/indexes

# Ver configuración de un índice
curl -H "Authorization: Bearer masterKey" http://localhost:8013/indexes/users/settings
```

## Troubleshooting

### Meilisearch no responde

1. Verificar que el servicio esté corriendo:
   ```bash
   docker compose ps meilisearch
   ```

2. Verificar conectividad:
   ```bash
   curl http://localhost:8013/health
   ```

3. Verificar logs:
   ```bash
   docker compose logs meilisearch
   ```

### Índices no se sincronizan

1. Verificar configuración:
   ```bash
   php artisan config:clear
   php artisan config:cache
   ```

2. Verificar que el modelo use el trait `Searchable`

3. Verificar que `toSearchableArray()` esté implementado

4. Sincronizar manualmente:
   ```bash
   # Sincronizar configuración primero
   make scout
   # O directamente:
   php artisan scout:sync-index-settings
   
   # Luego importar datos
   make scout
   # O directamente (dentro del contenedor):
   make art cmd='scout:import "App\Models\User"'
   ```

### Errores de autenticación

1. Verificar `MEILISEARCH_KEY` en `.env` o `env/dev.env`
   - Si está vacía, se usará el valor por defecto `masterKey` (configurado en `config/scout.php`)
   - Para desarrollo, `masterKey` es suficiente
   - Para producción, generar una key segura con: `make meilisearch-key`

2. Verificar que coincida con `MEILI_MASTER_KEY` en docker-compose.yml
   - El valor por defecto es `masterKey` si `MEILISEARCH_KEY` no está definida

3. Reiniciar servicios:
   ```bash
   docker compose restart meilisearch app
   # O con Makefile:
   make restart service=meilisearch
   make restart service=app
   ```

4. Limpiar caché de configuración:
   ```bash
   php artisan config:clear
   ```

## Búsqueda Híbrida: Meilisearch + SQL ILIKE

### El problema de base

Meilisearch (y Scout) hacen **búsqueda por prefijo de palabra** (`prefix`). Cuando buscas "7890", Meilisearch busca documentos donde un atributo searchable **empiece** con "7890":

```
"789012345" → ✅ MATCH (empieza con 7890)
"234567890" → ❌ NO MATCH (termina con 7890, no empieza)
"345678901" → ❌ NO MATCH (7890 está en medio)
```

SQL `ILIKE '%7890%'` hace **búsqueda por substring** — encuentra el término en cualquier posición:

```
"789012345" → ✅ MATCH
"234567890" → ✅ MATCH
"345678901" → ✅ MATCH
```

Ventaja de Meilisearch vs SQL ILIKE: **Typo tolerance**. "elmersonx" con 1 typo encuentra "elmerson". En SQL ILIKE, `%elmersonx%` NO contiene `%elmerson%`, así que no lo encuentra.

### Solución Híbrida en UserService::list()

`UserService::list()` usa **ambos motores** combinados:

| Motor | Campos | Ventaja |
|---|---|---|
| Meilisearch (Scout) | `name`, `email`, `username` | Typo tolerance, ranking por relevancia |
| SQL ILIKE | `identity_document` | Substring `%term%` para números de documento |

```php
if ($meilisearchAvailable) {
    // 1. Meilisearch: typo tolerance para name, email, username
    $matchedIds = User::search($searchTerm)->get()->pluck('id');

    // 2. SQL ILIKE: substring para identity_document
    $docIds = User::where('identity_document', 'ILIKE', '%'.$searchTerm.'%')->pluck('id');

    // 3. Unir ambos resultados (IDs únicos)
    $allIds = $matchedIds->merge($docIds)->unique()->values();

    $query->whereIn('id', $allIds);
}
```

### Ejemplos de comportamiento

| Búsqueda | Encuentra | Motor |
|---|---|---|
| `elmer` | "Elmer Merino" por email `elmer@apygg.com` | Meilisearch (typo tolerance) |
| `elmersonx` | "Elmer Merino" por username `elmerson` (1 typo) | Meilisearch (typo tolerance) |
| `7890` | Usuario con `identity_document = 234567890` | SQL ILIKE (substring) |
| `xyz` | Ninguno | Ambos devuelven vacío |

### Fallback sin Meilisearch

Si Meilisearch no está disponible (driver no configurado o servicio caído), cae a SQL ILIKE puro en todos los campos:

```php
$query->where(fn ($q) => $q
    ->where('name', 'ILIKE', '%'.$search.'%')
    ->orWhere('username', 'ILIKE', '%'.$search.'%')
    ->orWhere('email', 'ILIKE', '%'.$search.'%')
    ->orWhere('identity_document', 'ILIKE', '%'.$search.'%')
    ->orWhereHas('roles', fn ($r) => $r->where('name', 'ILIKE', '%'.$search.'%'))
);
```

**Sin typo tolerance**: "elmersonx" NO encontrará "elmerson" en este modo.

### Para nuevos Services con list()

Usar el mismo patrón híbrido si Meilisearch está disponible, o SQL ILIKE puro si no:

```php
public function list(array $filters = []): LengthAwarePaginator
{
    $search = $filters['search'] ?? null;
    // ... resto de filtros ...

    $query = Model::with($relations);

    if ($search) {
        $meilisearchAvailable = config('scout.driver') === 'meilisearch'
            && $this->meilisearchIsAvailable();

        if ($meilisearchAvailable) {
            $searchIds = Model::search($search)->get()->pluck('id');
            $docIds = Model::where('identity_document', 'ILIKE', '%'.$search.'%')
                ->pluck('id');
            $allIds = $searchIds->merge($docIds)->unique()->values();
            $query->whereIn('id', $allIds);
        } else {
            $query->where(fn ($q) => $q
                ->where('name', 'ILIKE', '%'.$search.'%')
                // ...
            );
        }
    }

    return $query->orderBy($sort, $order)->paginate($perPage, ['*'], 'page', $page);
}
```

Incluir el método helper en el Service:

```php
private function meilisearchIsAvailable(): bool
{
    try {
        $host = config('scout.meilisearch.host');
        $ch = curl_init($host.'/health');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
        curl_exec($ch);
        return curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
    } catch (\Exception $e) {
        return false;
    }
}
```

## Mejores Prácticas

1. **Usar colas en producción**: `SCOUT_QUEUE=true` en `.env`
2. **Configurar batch size apropiado**: 500-1000 según recursos (ya configurado en `config/scout.php`)
3. **Indexar solo campos necesarios**: Optimizar `toSearchableArray()` (ya implementado en `User`)
4. **Usar filtros**: Mejorar rendimiento y relevancia (filtros configurados en `config/scout.php`)
5. **Sincronizar índices después de cambios**: `make scout` o `php artisan scout:sync-index-settings`
6. **Monitorear uso**: Revisar logs y métricas de Meilisearch
7. **Usar comandos del Makefile**: Más convenientes que los comandos artisan directos
8. **Generar key segura para producción**: `make meilisearch-key` y actualizar en `.env`

## Referencias

- [Laravel Scout Documentation](https://laravel.com/docs/scout)
- [Meilisearch Documentation](https://www.meilisearch.com/docs)
- [Meilisearch PHP Client](https://github.com/meilisearch/meilisearch-php)
