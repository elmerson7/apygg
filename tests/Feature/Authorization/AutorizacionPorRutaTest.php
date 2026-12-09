<?php

use App\Enums\TenantMembershipStatus;
use App\Enums\TenantStatus;
use App\Http\Middleware\AdaptiveRateLimitingMiddleware;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ActsWithHeaders;
use Tests\TestCase;

uses(RefreshDatabase::class, ActsWithHeaders::class);

/*
 * Meta-test de autorización: recorre TODAS las rutas de la API y comprueba que el middleware manda
 * antes que cualquier binding, validación o controller:
 *   (a) toda ruta con `auth:api` responde 401 (envelope con `code` y `request_id`) sin token;
 *   (b) toda ruta con `permission:` / `role:` / `role_or_permission:` responde 403 a un usuario
 *       autenticado sin roles ni permisos.
 * Una ruta nueva queda cubierta sola; si de verdad debe saltarse la regla, se anota abajo con motivo.
 */

/**
 * Excepciones al 403 (b): rutas con permiso que, por diseño, NO devuelven 403 a un usuario sin permisos.
 * Clave `MÉTODO uri` => motivo. Mantenla mínima.
 *
 * @return array<string, string>
 */
function excepcionesDe403(): array
{
    return [];
}

/**
 * Excepciones al 401 (a): rutas con `auth:api` que no llegan a ese middleware.
 *
 * @return array<string, string>
 */
function excepcionesDe401(): array
{
    return [];
}

/**
 * Rutas de la API (grupo `api`): fuera quedan backoffice (Filament), Livewire, Horizon, Telescope,
 * broadcasting, docs de Scramble, storage y salud.
 *
 * @return list<array{method: string, uri: string, middleware: list<string>, wheres: array<string, string>, bound: bool}>
 */
function rutasDeLaApi(): array
{
    $rutas = [];

    foreach (Route::getRoutes() as $route) {
        /** @var LaravelRoute $route */
        $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));

        if (! in_array('api', $middleware, true)) {
            continue;
        }

        $method = collect($route->methods())->first(fn (string $m) => $m !== 'HEAD') ?? 'GET';
        $rutas[] = [
            'method' => $method,
            'uri' => $route->uri(),
            'middleware' => $middleware,
            'wheres' => $route->wheres,
            // Con route-model binding implícito el 404 del modelo puede ir ANTES del middleware de permisos.
            'bound' => $route->signatureParameters(['subClass' => UrlRoutable::class]) !== [],
        ];
    }

    return $rutas;
}

/**
 * Sustituye `{param}` y `{param?}` por un valor ficticio que cumpla el `where` de la ruta (UUID si lo exige).
 *
 * @param  array{uri: string, wheres: array<string, string>}  $ruta
 */
function uriFicticia(array $ruta): string
{
    return (string) preg_replace_callback('/\{(\w+)\??\}/', function (array $m) use ($ruta) {
        $patron = $ruta['wheres'][$m[1]] ?? '';

        return str_contains(strtolower($m[1]), 'uuid') || str_contains($patron, '{8}') ? '00000000-0000-7000-8000-000000000000' : '1';
    }, $ruta['uri']);
}

/** @param  list<string>  $middleware */
function exigeAutenticacion(array $middleware): bool
{
    return in_array('auth:api', $middleware, true);
}

/** @param  list<string>  $middleware */
function exigePermisoORol(array $middleware): bool
{
    foreach ($middleware as $m) {
        if (preg_match('/^(permission|role|role_or_permission):/', $m)) {
            return true;
        }
    }

    return false;
}

/**
 * Enciende lo opcional que apaga rutas con 404 (multiempresa, planes) y quita el límite de peticiones:
 * aquí se mide la autorización, no el rate limit.
 */
function prepararEntornoDeRutas(TestCase $test): void
{
    config(['multi-tenancy.enabled' => true, 'plans.enabled' => true]);
    $test->withoutMiddleware([ThrottleRequests::class, AdaptiveRateLimitingMiddleware::class]);
}

test('toda ruta con auth:api responde 401 con envelope sin token', function () {
    prepararEntornoDeRutas($this);
    $fallos = [];
    $revisadas = 0;

    foreach (rutasDeLaApi() as $ruta) {
        if (! exigeAutenticacion($ruta['middleware']) || isset(excepcionesDe401()["{$ruta['method']} {$ruta['uri']}"])) {
            continue;
        }

        $revisadas++;
        $this->flushHeaders();
        $response = $this->json($ruta['method'], uriFicticia($ruta));

        if ($response->status() !== 401 || ! is_string($response->json('code')) || ! is_string($response->json('request_id'))) {
            $fallos[] = "{$ruta['method']} {$ruta['uri']} => {$response->status()}";
        }
    }

    expect($revisadas)->toBeGreaterThan(100)
        ->and($fallos)->toBe([]);
});

test('toda ruta con permission o role responde 403 a un usuario autenticado sin permisos', function () {
    prepararEntornoDeRutas($this);
    // Miembro activo de una empresa, pero sin roles ni permisos: `tenant` lo deja pasar y manda el permiso.
    $usuario = User::factory()->create();
    $empresa = Tenant::create(['name' => 'Meta', 'slug' => 'meta-autorizacion', 'status' => TenantStatus::Active]);
    $empresa->users()->attach($usuario->getKey(), ['status' => TenantMembershipStatus::Active->value, 'joined_at' => now()]);
    $headers = [
        'Authorization' => 'Bearer '.JWTAuth::fromUser($usuario),
        (string) config('multi-tenancy.resolution.header') => (string) $empresa->getKey(),
    ];
    $excepciones = excepcionesDe403();
    $fallos = [];
    $revisadas = 0;

    foreach (rutasDeLaApi() as $ruta) {
        if (! exigePermisoORol($ruta['middleware']) || isset($excepciones["{$ruta['method']} {$ruta['uri']}"])) {
            continue;
        }

        $revisadas++;
        $this->asHeaders($headers);
        $response = $this->json($ruta['method'], uriFicticia($ruta));

        // 404 solo cuando el binding implícito del modelo (id ficticio) se resuelve antes que el permiso.
        $estadoValido = $response->status() === 403 || ($ruta['bound'] && $response->status() === 404);

        // `forbidden` = lo dijo el permiso; otro código (p. ej. `tenant_forbidden`) sería un 403 por otra causa.
        if (! $estadoValido || ! in_array($response->json('code'), ['forbidden', 'not_found'], true)) {
            $fallos[] = "{$ruta['method']} {$ruta['uri']} => {$response->status()}";
        }
    }

    expect($revisadas)->toBeGreaterThan(80)
        ->and($fallos)->toBe([]);
});
