<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dispositivo push de un usuario (docs/notifications.md). Es de la PERSONA, no de un tenant.
 * El `token` es secreto de entrega: no se expone por la API (`$hidden`) ni se registra completo.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token
 * @property string $token_hash
 * @property string $platform
 * @property string|null $device_id
 * @property string|null $name
 * @property CarbonInterface|null $last_seen_at
 */
class UserDevice extends EloquentModel
{
    public const PLATFORMS = ['ios', 'android', 'web'];

    protected $fillable = ['user_id', 'token', 'platform', 'device_id', 'name', 'last_seen_at'];

    protected $hidden = ['token', 'token_hash'];

    protected $casts = ['last_seen_at' => 'datetime', 'token' => 'encrypted'];

    /**
     * El token va cifrado en reposo (cast `encrypted`), así que no se puede buscar por él: la búsqueda y la
     * unicidad usan `token_hash` (sha256 del token, que es de alta entropía). Ver docs/notifications.md.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    protected static function booted(): void
    {
        static::saving(function (self $device): void {
            if ($device->isDirty('token') || empty($device->token_hash)) {
                $device->token_hash = self::hashToken((string) $device->token);
            }
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
