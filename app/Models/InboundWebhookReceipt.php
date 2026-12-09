<?php

namespace App\Models;

use App\Helpers\Cfg;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Recibo de un webhook entrante (docs/integrations.md §7): lo que el proveedor envió, ya verificado.
 *
 * NO usa `BelongsToTenant` a propósito: se crea en una ruta pública antes de saber el tenant, y
 * `tenant_id` es opcional (webhooks de plataforma). El job que lo procesa restaura el tenant del
 * recibo antes de llamar al handler. La unicidad (provider, delivery_id) da la idempotencia.
 *
 * @property int $id
 * @property string $provider
 * @property string $delivery_id
 * @property int|null $tenant_id
 * @property array<string, mixed> $payload
 * @property array<string, string>|null $headers
 * @property string $status
 * @property int $attempts
 * @property string|null $claim_token
 * @property CarbonInterface|null $claimed_at
 * @property CarbonInterface|null $processed_at
 * @property string|null $error
 */
class InboundWebhookReceipt extends EloquentModel
{
    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'inbound_webhook_receipts';

    protected $fillable = ['provider', 'delivery_id', 'tenant_id', 'payload', 'headers', 'status', 'attempts', 'processed_at', 'error', 'claim_token', 'claimed_at'];

    protected $casts = [
        'payload' => 'array',
        'headers' => 'array',
        'attempts' => 'integer',
        'tenant_id' => 'integer',
        'processed_at' => 'datetime',
        'claimed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Inserta el recibo de forma atómica: la restricción única (provider, delivery_id) decide quién
     * gana. null = ya existía (duplicado). Nunca `exists()` + `create()`.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function recordOnce(array $attributes): ?self
    {
        try {
            return DB::transaction(fn () => self::create($attributes + ['status' => self::STATUS_RECEIVED]));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Duración del arrendamiento: nunca menor que `queue.job_timeout` + 30 s, para que un reclamo vigente no caduque
     * mientras el job aún puede estar ejecutándose.
     */
    public static function leaseSeconds(): int
    {
        return max(Cfg::int('integrations.inbound_webhooks.lease_seconds', 180), Cfg::int('queue.job_timeout', 60) + 30);
    }

    /** Segundos que faltan para que caduque el reclamo vigente (0 si no hay reclamo `processing` vigente). */
    public function leaseRemaining(): int
    {
        if ($this->status !== self::STATUS_PROCESSING || $this->claimed_at === null) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds($this->claimed_at->copy()->addSeconds(self::leaseSeconds()), false)));
    }

    /**
     * Reclamo EXCLUSIVO y atómico (un solo UPDATE condicional): pasa el recibo a `processing`, guarda un token
     * propio y `claimed_at`, y suma 1 a `attempts`. Solo gana un worker: puede reclamar un recibo
     * `received`/`failed` o uno `processing` cuyo arrendamiento caducó (worker caído). false = otro worker lo tiene
     * vigente o ya está `processed`: quien lo ve no debe ejecutar el handler.
     */
    public function claimAttempt(): bool
    {
        $token = (string) Str::uuid();
        $lease = self::leaseSeconds();

        $updated = self::query()
            ->whereKey($this->getKey())
            ->where(function ($q) use ($lease) {
                $q->whereIn('status', [self::STATUS_RECEIVED, self::STATUS_FAILED])
                    ->orWhere(fn ($q) => $q->where('status', self::STATUS_PROCESSING)->where('claimed_at', '<', now()->subSeconds($lease)));
            })
            ->update([
                'status' => self::STATUS_PROCESSING,
                'claim_token' => $token,
                'claimed_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($updated > 0) {
            $this->refresh();
        }

        return $updated > 0;
    }

    /** Cierra con éxito SOLO si el reclamo sigue siendo el propio. false = otro worker lo tomó (arrendamiento caducado). */
    public function markProcessed(): bool
    {
        return $this->closeOwnClaim(['status' => self::STATUS_PROCESSED, 'processed_at' => now(), 'error' => null]);
    }

    /** Cierra con fallo SOLO si el reclamo sigue siendo el propio: nunca pisa un `processed` de otro worker. */
    public function markFailed(string $error): bool
    {
        return $this->closeOwnClaim(['status' => self::STATUS_FAILED, 'error' => mb_substr($error, 0, 1000)]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function closeOwnClaim(array $values): bool
    {
        if ($this->claim_token === null) {
            return false;
        }

        $updated = self::query()
            ->whereKey($this->getKey())
            ->where('status', self::STATUS_PROCESSING)
            ->where('claim_token', $this->claim_token)
            ->update($values + ['claim_token' => null, 'claimed_at' => null, 'updated_at' => now()]);

        if ($updated > 0) {
            $this->refresh();
        }

        return $updated > 0;
    }
}
