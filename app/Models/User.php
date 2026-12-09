<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Contracts\LocaleResolverInterface;
use App\Helpers\Cfg;
use App\Http\Middleware\ResolveTenant;
use App\Models\Logs\ActivityLog;
use App\Support\Tenancy\PermissionTeams;
use App\Traits\HasApiTokens;
use App\Traits\LogsActivity;
use App\Traits\Searchable;
use App\Traits\SoftDeletesWithUser;
use Carbon\Carbon;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;
use Spatie\Permission\Traits\HasRoles;

/**
 * User Model
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $username
 * @property string $password
 * @property string|null $timezone
 * @property string|null $locale
 * @property string|null $identity_document
 * @property array<string, mixed>|null $preferences
 * @property int $token_version
 * @property string|null $deleted_by
 * @property Carbon|null $email_verified_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, Role> $roles
 * @property-read Collection<int, Permission> $permissions
 */
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasLocalePreference, JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable, SoftDeletes, SoftDeletesWithUser;

    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery; // 2FA del núcleo (TwoFactorService)
    use Searchable; // module:search

    /** Memo de `isPlatformAdmin()` (solo con equipos de Spatie); se invalida al soltar la relación `roles`. */
    private ?bool $platformAdminMemo = null;

    /**
     * Guard de Spatie: los roles y permisos de usuario viven en el guard de la API (JWT),
     * sea cual sea el guard por defecto del worker.
     *
     * @var string
     */
    protected $guard_name = 'api';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = true;

    /**
     * The "type" of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'int';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'name',
        'email',
        'username',
        'password',
        'timezone',
        'locale',
        'identity_document',
        'deleted_by',
        'preferences',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'deleted_by' => 'integer',
        'preferences' => 'array',
    ];

    /**
     * Tenants a los que pertenece (cualquier estado de membresía). Una persona puede estar en varios.
     *
     * @return BelongsToMany<Tenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_user')
            ->withPivot(['status', 'role', 'invited_by', 'joined_at'])
            ->withTimestamps();
    }

    public function isActiveMemberOf(Tenant|int $tenant): bool
    {
        return $this->tenants()
            ->whereKey($tenant instanceof Tenant ? $tenant->getKey() : $tenant)
            ->wherePivot('status', 'active')
            ->exists();
    }

    /**
     * ¿Puede entrar a ese tenant? Miembro ACTIVO, o soporte de plataforma (`tenants.access-any`,
     * evaluado en el equipo de la plataforma si hay equipos de Spatie).
     */
    public function canEnterTenant(Tenant $tenant): bool
    {
        return $this->isActiveMemberOf($tenant)
            || PermissionTeams::inPlatform($this, fn () => $this->checkPermissionTo(ResolveTenant::PLATFORM_PERMISSION, 'api'));
    }

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims()
    {
        // `tv`: versión de tokens; ver revokeAllTokens().
        return ['tv' => (int) ($this->token_version ?? 0)];
    }

    /**
     * Invalida todas las sesiones (access y refresh) emitidas hasta ahora.
     *
     * Incremento atómico en SQL: dos revocaciones concurrentes no se pisan.
     */
    public function revokeAllTokens(): void
    {
        $this->increment('token_version');

        // Las sesiones listadas también se cierran (la versión ya invalida sus tokens).
        UserSession::query()
            ->where('user_id', $this->getKey())
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => 'tokens_revoked']);
    }

    /**
     * Obtener el timezone del usuario o el timezone por defecto de la aplicación
     *
     * @return string Timezone del usuario o timezone por defecto
     */
    public function getTimezone(): string
    {
        return app(LocaleResolverInterface::class)->timezoneFor($this);
    }

    /**
     * Idioma del destinatario para correos y notificaciones (también en cola): el suyo, el del
     * tenant activo o el de la instalación; nunca el de quien dispara el job.
     */
    public function preferredLocale(): string
    {
        return app(LocaleResolverInterface::class)->localeFor($this);
    }

    /**
     * Atajo de hasRole('admin'). El rol admin es además super admin: ver el Gate en
     * AuthServiceProvider y docs/permissions.md.
     */
    public function isAdmin(): bool
    {
        // Con equipos de Spatie (multiempresa) es admin del tenant activo O admin de la plataforma.
        return $this->hasRole('admin') || (PermissionTeams::enabled() && $this->isPlatformAdmin());
    }

    public function unsetRelation($relation)
    {
        if ($relation === 'roles') {
            $this->platformAdminMemo = null;
        }

        return parent::unsetRelation($relation);
    }

    /**
     * ¿Es admin de la PLATAFORMA (rol admin asignado en el equipo 0)? Sin equipos de Spatie
     * coincide con `hasRole('admin')`. Ver docs/permissions.md §Teams.
     */
    public function isPlatformAdmin(): bool
    {
        if (! PermissionTeams::enabled()) {
            return $this->hasRole('admin');
        }

        return $this->platformAdminMemo ??= PermissionTeams::inPlatform($this, fn () => $this->hasRole('admin'));
    }

    /**
     * Acceso al back-office (Filament). Módulo opcional: ver docs/backoffice.md.
     *
     * Filament autentica por el guard `web` (sesión), pero los roles y permisos de este modelo
     * son del guard `api`: `$guard_name = 'api'` hace que Spatie los resuelva siempre contra
     * `api`, sea cual sea el guard de la petición. Por eso `can()` sirve desde la sesión web
     * (y respeta al super admin). Se exige además que la cuenta esté activa y no bloqueada.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() !== 'backoffice') {
            return false;
        }

        if ($this->trashed() || Blacklist::isBlocked($this->email, $this->identity_document, $this->id)) {
            return false;
        }

        return $this->can(Cfg::string('backoffice.permission', 'backoffice.access'));
    }

    /**
     * Relación con API Keys
     * Alias para apiKeys() del trait HasApiTokens
     *
     * @return HasMany<ApiKey, $this>
     */
    public function apiTokens(): HasMany
    {
        return $this->apiKeys();
    }

    /**
     * Relación con ActivityLogs
     * Obtiene todos los logs de actividad relacionados con este usuario
     *
     * @return HasMany<ActivityLog, $this>
     */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class, 'user_id');
    }

    /**
     * Destino del canal `sms` de Notifications (teléfono del perfil, formato E.164).
     */
    public function routeNotificationForSms(): ?string
    {
        return $this->profile?->phone;
    }

    /**
     * Dispositivos push del usuario (docs/notifications.md).
     *
     * @return HasMany<UserDevice, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    /**
     * @return HasOne<UserProfile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class, 'user_id');
    }

    /**
     * Scope para filtrar usuarios activos (no eliminados)
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive($query)
    {
        return $query->whereNull('deleted_at');
    }

    /**
     * Scope para filtrar usuarios inactivos (eliminados)
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeInactive($query)
    {
        return $query->withoutGlobalScope(SoftDeletingScope::class)->whereNotNull($this->getQualifiedDeletedAtColumn());
    }

    /**
     * Scope para filtrar por email
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeByEmail($query, string $email)
    {
        return $query->where('email', $email);
    }

    // module:search:start
    /**
     * Get the indexable data array for the model.
     * Sobrescribe el método del trait Searchable para personalizar los campos indexables.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        // Con el motor `database` de Scout (respaldo si Meilisearch no responde), las
        // claves de este array son las COLUMNAS donde busca: solo columnas de texto.
        if (config('scout.driver') === 'database') {
            return [
                'name' => $this->name,
                'email' => $this->email,
                'username' => $this->username,
            ];
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'username' => $this->username,
            'identity_document' => $this->identity_document,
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
     * Sobrescribe el método del trait Searchable.
     *
     * @return array<string>
     */
    public function getFilterableAttributes(): array
    {
        return [
            'id',
            'name',
            'email',
            'identity_document',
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
     * Sobrescribe el método del trait Searchable.
     *
     * @return array<string>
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
    // module:search:end
}
