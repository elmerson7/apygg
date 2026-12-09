<?php

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use App\Helpers\ApiResponse;
use App\Support\ApiPath;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * AdaptiveRateLimitingMiddleware
 *
 * Middleware para aplicar rate limiting adaptativo según el tipo de endpoint.
 * Detecta automáticamente si es auth, lectura, escritura o admin y aplica el límite correspondiente.
 */
class AdaptiveRateLimitingMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Verificar si la ruta está en excepciones
        if ($this->isExcepted($request)) {
            return $next($request);
        }

        // Determinar tipo de endpoint
        $endpointType = $this->getEndpointType($request);

        // Obtener configuración del límite
        /** @var array{by: string, max_attempts: int, decay_minutes: int}|null $limitConfig */
        $limitConfig = config("rate-limiting.limits.{$endpointType}");

        if (! $limitConfig) {
            // Si no hay configuración, usar límite por defecto
            /** @var array{by: string, max_attempts: int, decay_minutes: int} $limitConfig */
            $limitConfig = config('rate-limiting.limits.read');
        }

        // Determinar identificador (IP o usuario)
        $identifier = $this->getIdentifier($request, $limitConfig['by']);

        // Generar key para el rate limiter
        $key = $this->generateKey($endpointType, $identifier);

        // Verificar límite
        $maxAttempts = $limitConfig['max_attempts'];
        $decayMinutes = $limitConfig['decay_minutes'];

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);

            return $this->buildRateLimitResponse($maxAttempts, $seconds);
        }

        // Incrementar contador
        RateLimiter::hit($key, $decayMinutes * 60);

        // Procesar request
        $response = $next($request);

        // Agregar headers informativos si está habilitado
        if (config('rate-limiting.include_headers', true)) {
            /** @var int $attempts */
            $attempts = RateLimiter::attempts($key);
            $remaining = max(0, $maxAttempts - $attempts);
            $resetAt = now()->addSeconds($decayMinutes * 60)->timestamp;

            $response->headers->set('X-RateLimit-Limit', $maxAttempts);
            $response->headers->set('X-RateLimit-Remaining', $remaining);
            $response->headers->set('X-RateLimit-Reset', $resetAt);
        }

        return $response;
    }

    /**
     * Determinar tipo de endpoint según la ruta y método HTTP
     */
    protected function getEndpointType(Request $request): string
    {
        $path = ApiPath::path($request);
        $method = $request->method();

        // Verificar patrones específicos primero
        /** @var array<string, list<string>> $patterns */
        $patterns = config('rate-limiting.patterns', []);

        foreach ($patterns as $type => $typePatterns) {
            foreach ($typePatterns as $pattern) {
                if ($this->matchesPattern($path, $pattern)) {
                    return $type;
                }
            }
        }

        // Detectar por método HTTP si no hay patrón específico
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'])) {
            // Endpoints de escritura que no sean auth
            if (! $this->isAuthEndpoint($path)) {
                return 'write';
            }
        } elseif ($method === 'GET') {
            return 'read';
        }

        // Por defecto, tratar como lectura
        return 'read';
    }

    /**
     * Verificar si la ruta coincide con un patrón
     */
    protected function matchesPattern(string $path, string $pattern): bool
    {
        // Convertir patrón wildcard a regex
        $pattern = str_replace('\\*', '.*', preg_quote($pattern, '/'));

        return (bool) preg_match("/^{$pattern}$/", $path);
    }

    /**
     * Verificar si es un endpoint de autenticación
     */
    protected function isAuthEndpoint(string $path): bool
    {
        /** @var list<string> $authPatterns */
        $authPatterns = config('rate-limiting.patterns.auth', []);

        foreach ($authPatterns as $pattern) {
            if ($this->matchesPattern($path, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Obtener identificador para el rate limiting (IP o usuario)
     *
     * @param  string  $by  'ip' o 'user'
     */
    protected function getIdentifier(Request $request, string $by): string
    {
        // Este middleware corre antes de `auth:api`, y el guard por defecto es
        // `web`: hay que consultar el guard `api` explícitamente. La IP sale de
        // `$request->ip()`, que solo hace caso a X-Forwarded-For si el peer está
        // en TRUSTED_PROXIES.
        if ($by === 'user') {
            $userId = auth('api')->id();

            if ($userId !== null) {
                return 'user:'.$userId;
            }
        }

        return 'ip:'.$request->ip();
    }

    /**
     * Generar key única para el rate limiter
     */
    protected function generateKey(string $endpointType, string $identifier): string
    {
        return "rate_limit:{$endpointType}:{$identifier}";
    }

    /**
     * Verificar si la ruta está en excepciones
     */
    protected function isExcepted(Request $request): bool
    {
        /** @var list<string> $exceptions */
        $exceptions = config('rate-limiting.except', []);

        foreach ($exceptions as $exception) {
            if ($this->matchesPattern(ApiPath::path($request), $exception)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Construir respuesta de rate limit excedido
     */
    protected function buildRateLimitResponse(int $maxAttempts, int $seconds): Response
    {
        $message = config('rate-limiting.error_message', 'Demasiadas peticiones. Por favor, intenta de nuevo más tarde.');

        $response = ApiResponse::error(
            is_string($message) ? $message : 'Demasiadas peticiones. Por favor, intenta de nuevo más tarde.',
            429,
            ['reason' => ['limit' => $maxAttempts, 'retry_after' => $seconds]],
            'rate_limit_exceeded',
            ErrorCode::RateLimited,
        );

        // Agregar headers informativos
        $response->headers->set('X-RateLimit-Limit', (string) $maxAttempts);
        $response->headers->set('X-RateLimit-Remaining', '0');
        $response->headers->set('Retry-After', (string) $seconds);
        $response->headers->set('X-RateLimit-Reset', (string) now()->addSeconds($seconds)->timestamp);

        return $response;
    }
}
