<?php

namespace App\Services;

use App\Contracts\ApiKeyServiceInterface;
use App\Contracts\SecurityServiceInterface;
use App\Models\Blacklist;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SecurityService
 *
 * Servicio centralizado para operaciones de seguridad:
 * encriptación, hashing, validación de IPs, detección de comportamiento sospechoso.
 */
class SecurityService implements SecurityServiceInterface
{
    public function __construct(private readonly ApiKeyServiceInterface $apiKeys) {}

    public function blockIdentity(array $data, ?int $addedBy = null): Blacklist
    {
        $entry = DB::transaction(fn () => Blacklist::create([...$data, 'added_by' => $addedBy]));

        $users = User::query()
            ->where(function ($q) use ($entry) {
                if ($entry->user_id !== null) {
                    $q->orWhere('id', $entry->user_id);
                }
                if ($entry->email !== null) {
                    $q->orWhereRaw('LOWER(email) = ?', [mb_strtolower($entry->email)]);
                }
                if ($entry->identity_document !== null) {
                    $q->orWhere('identity_document', $entry->identity_document);
                }
            })
            ->get();

        foreach ($users as $user) {
            $user->revokeAllTokens();
            $this->apiKeys->revokeAllForUser($user->id);
            Blacklist::forgetBlockCache($user->id);
        }

        return $entry;
    }

    /**
     * Encriptar datos sensibles
     *
     * @param  mixed  $value  Valor a encriptar
     * @return string Valor encriptado
     */
    public function encrypt($value): string
    {
        if (! is_scalar($value)) {
            throw new \InvalidArgumentException('Solo se pueden encriptar valores escalares');
        }

        return Crypt::encryptString((string) $value);
    }

    /**
     * Desencriptar datos
     *
     * @param  string  $encryptedValue  Valor encriptado
     * @return mixed Valor desencriptado
     */
    public function decrypt(string $encryptedValue)
    {
        try {
            return Crypt::decryptString($encryptedValue);
        } catch (\Exception $e) {
            Log::warning('Failed to decrypt value', [
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Hash de contraseña usando bcrypt
     *
     * @param  string  $password  Contraseña en texto plano
     * @param  int  $rounds  Número de rounds (default: 10)
     * @return string Hash de contraseña
     */
    public function hashPassword(string $password, int $rounds = 10): string
    {
        return Hash::make($password, ['rounds' => $rounds]);
    }

    /**
     * Verificar contraseña
     *
     * @param  string  $password  Contraseña en texto plano
     * @param  string  $hash  Hash almacenado
     */
    public function verifyPassword(string $password, string $hash): bool
    {
        return Hash::check($password, $hash);
    }

    /**
     * Verificar si IP está en whitelist
     *
     * @param  string  $ip  IP a verificar
     * @param  list<string>|null  $whitelist  Lista de IPs permitidas (null = usar config)
     */
    public function isIpWhitelisted(string $ip, ?array $whitelist = null): bool
    {
        /** @var list<string> $configured */
        $configured = config('security.ip_whitelist', []);
        $whitelist = $whitelist ?? $configured;

        if (empty($whitelist)) {
            return true; // Si no hay whitelist, todas las IPs están permitidas
        }

        foreach ($whitelist as $allowedIp) {
            // Soporte para rangos CIDR
            if (str_contains($allowedIp, '/')) {
                if ($this->ipInRange($ip, $allowedIp)) {
                    return true;
                }
            } elseif ($ip === $allowedIp) {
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
     * Detectar comportamiento sospechoso
     *
     * @param  string  $ip  IP del usuario
     * @param  string  $action  Acción realizada
     * @param  array<string, mixed>  $context  Contexto adicional
     * @return array<string, mixed> ['is_suspicious' => bool, 'reasons' => array]
     */
    public function detectSuspiciousBehavior(string $ip, string $action, array $context = []): array
    {
        $reasons = [];
        $isSuspicious = false;

        // Verificar rate limiting por IP
        $rateLimitKey = "security:rate_limit:{$ip}:{$action}";
        /** @var int $attempts */
        $attempts = cache()->get($rateLimitKey, 0);
        /** @var int $maxAttempts */
        $maxAttempts = config('security.max_attempts_per_action', 10);
        /** @var int $timeWindow */
        $timeWindow = config('security.rate_limit_window', 300); // 5 minutos

        if ($attempts >= $maxAttempts) {
            $reasons[] = "Rate limit exceeded: {$attempts} attempts in {$timeWindow} seconds";
            $isSuspicious = true;
        } else {
            cache()->put($rateLimitKey, $attempts + 1, $timeWindow);
        }

        // Verificar patrones sospechosos
        if ($this->hasSuspiciousPatterns($action, $context)) {
            $reasons[] = 'Suspicious patterns detected';
            $isSuspicious = true;
        }

        // Verificar IP en blacklist
        if ($this->isIpBlacklisted($ip)) {
            $reasons[] = 'IP is blacklisted';
            $isSuspicious = true;
        }

        // Verificar múltiples acciones fallidas
        $failedActionsKey = "security:failed_actions:{$ip}";
        /** @var list<array{action: string, timestamp: string}> $failedActions */
        $failedActions = cache()->get($failedActionsKey, []);
        /** @var int $maxFailedActions */
        $maxFailedActions = config('security.max_failed_actions', 5);

        if (count($failedActions) >= $maxFailedActions) {
            $reasons[] = 'Multiple failed actions detected';
            $isSuspicious = true;
        }

        return [
            'is_suspicious' => $isSuspicious,
            'reasons' => $reasons,
            'risk_score' => $this->calculateRiskScore($reasons),
        ];
    }

    /**
     * Detectar patrones sospechosos
     *
     * @param  array<string, mixed>  $context
     */
    protected function hasSuspiciousPatterns(string $action, array $context): bool
    {
        // Detectar intentos de SQL injection
        $suspiciousPatterns = [
            '/\b(union|select|insert|update|delete|drop|exec|script)\b/i',
            '/[<>"\']/',
            '/javascript:/i',
            '/on\w+\s*=/i',
        ];

        $dataToCheck = (string) json_encode($context);

        foreach ($suspiciousPatterns as $pattern) {
            if (preg_match($pattern, $dataToCheck)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verificar si IP está en blacklist
     */
    protected function isIpBlacklisted(string $ip): bool
    {
        /** @var list<string> $blacklist */
        $blacklist = config('security.ip_blacklist', []);

        return in_array($ip, $blacklist);
    }

    /**
     * Calcular score de riesgo
     *
     * @param  list<string>  $reasons
     */
    protected function calculateRiskScore(array $reasons): int
    {
        $score = 0;

        foreach ($reasons as $reason) {
            if (str_contains($reason, 'blacklisted')) {
                $score += 50;
            } elseif (str_contains($reason, 'Rate limit')) {
                $score += 30;
            } elseif (str_contains($reason, 'patterns')) {
                $score += 40;
            } elseif (str_contains($reason, 'failed')) {
                $score += 20;
            }
        }

        return min($score, 100); // Máximo 100
    }

    /**
     * Generar token seguro
     *
     * @param  int  $length  Longitud del token
     * @return string Token generado
     */
    public function generateSecureToken(int $length = 64): string
    {
        return Str::random($length);
    }

    /**
     * Generar token para reset de contraseña
     *
     * @return string Token único
     */
    public function generatePasswordResetToken(): string
    {
        /** @var string $appKey */
        $appKey = config('app.key');

        return hash_hmac('sha256', Str::random(40), $appKey);
    }

    /**
     * Validar token de reset de contraseña
     *
     * @param  string  $token  Token a validar
     * @param  string  $storedToken  Token almacenado
     */
    public function validatePasswordResetToken(string $token, string $storedToken): bool
    {
        return hash_equals($storedToken, $token);
    }

    /**
     * Sanitizar entrada HTML
     *
     * @param  string  $input  Entrada a sanitizar
     * @return string Entrada sanitizada
     */
    public function sanitizeHtml(string $input): string
    {
        // Remover tags HTML peligrosos
        $allowedTags = '<p><br><strong><em><u><a><ul><ol><li>';
        $sanitized = strip_tags($input, $allowedTags);

        // Escapar atributos peligrosos
        $sanitized = (string) preg_replace('/on\w+\s*=\s*["\'][^"\']*["\']/i', '', $sanitized);
        $sanitized = (string) preg_replace('/javascript:/i', '', $sanitized);

        return $sanitized;
    }

    /**
     * Validar CSRF token
     *
     * @param  string  $token  Token a validar
     */
    public function validateCsrfToken(string $token): bool
    {
        $sessionToken = session()->token();

        return hash_equals($sessionToken, $token);
    }

    /**
     * Registrar acción fallida
     */
    public function recordFailedAction(string $ip, string $action): void
    {
        $key = "security:failed_actions:{$ip}";
        /** @var list<array{action: string, timestamp: string}> $failedActions */
        $failedActions = cache()->get($key, []);

        $failedActions[] = [
            'action' => $action,
            'timestamp' => now()->toIso8601String(),
        ];

        // Mantener solo las últimas 10 acciones
        $failedActions = array_slice($failedActions, -10);

        cache()->put($key, $failedActions, 3600); // 1 hora
    }
}
