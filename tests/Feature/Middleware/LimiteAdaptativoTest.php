<?php

use App\Http\Middleware\AdaptiveRateLimitingMiddleware;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['api'])->group(function () {
        Route::get('/mw-test/lectura', fn () => response()->json(['ok' => true]));
        Route::post('/mw-test/escritura', fn () => response()->json(['ok' => true]));
        Route::get('/health-mw', fn () => response()->json(['ok' => true]));
    });
    expect(in_array(AdaptiveRateLimitingMiddleware::class, app('router')->getMiddlewareGroups()['api'], true))->toBeTrue();
    RateLimiter::clear('rate_limit:read:ip:203.0.113.50');
    RateLimiter::clear('rate_limit:write:ip:203.0.113.51');
});

function limiteDesde(string $ip, string $method, string $uri)
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->json($method, $uri);
}

test('dentro del límite la respuesta lleva las cabeceras X-RateLimit con lo que queda', function () {
    config(['rate-limiting.limits.read' => ['max_attempts' => 3, 'decay_minutes' => 1, 'by' => 'ip']]);

    limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '3')
        ->assertHeader('X-RateLimit-Remaining', '2');
});

test('al pasar el límite responde 429 con code rate_limited, request_id y Retry-After', function () {
    config(['rate-limiting.limits.read' => ['max_attempts' => 2, 'decay_minutes' => 1, 'by' => 'ip']]);

    limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')->assertOk();
    limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');

    $res = limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')
        ->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertJsonStructure(['code', 'request_id'])
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-RateLimit-Limit', '2');
    expect((int) $res->headers->get('Retry-After'))->toBeGreaterThan(0);
});

test('el contador es por IP: agotar el de una no bloquea a otra', function () {
    config(['rate-limiting.limits.read' => ['max_attempts' => 1, 'decay_minutes' => 1, 'by' => 'ip']]);
    RateLimiter::clear('rate_limit:read:ip:203.0.113.52');

    limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')->assertOk();
    limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')->assertStatus(429);
    limiteDesde('203.0.113.52', 'GET', '/mw-test/lectura')->assertOk();
});

test('las escrituras usan el tipo write y no gastan el cupo de lectura', function () {
    config([
        'rate-limiting.limits.write' => ['max_attempts' => 1, 'decay_minutes' => 1, 'by' => 'ip'],
        'rate-limiting.limits.read' => ['max_attempts' => 5, 'decay_minutes' => 1, 'by' => 'ip'],
    ]);

    limiteDesde('203.0.113.51', 'POST', '/mw-test/escritura')->assertOk();
    limiteDesde('203.0.113.51', 'POST', '/mw-test/escritura')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    expect(RateLimiter::attempts('rate_limit:read:ip:203.0.113.51'))->toBe(0);
});

test('las rutas exceptuadas no cuentan ni llevan cabeceras de límite', function () {
    config([
        'rate-limiting.except' => ['health-mw'],
        'rate-limiting.limits.read' => ['max_attempts' => 1, 'decay_minutes' => 1, 'by' => 'ip'],
    ]);

    foreach (range(1, 3) as $_) {
        limiteDesde('203.0.113.50', 'GET', '/health-mw')->assertOk()->assertHeaderMissing('X-RateLimit-Limit');
    }
});

test('sin include_headers no se añaden las cabeceras informativas', function () {
    config([
        'rate-limiting.include_headers' => false,
        'rate-limiting.limits.read' => ['max_attempts' => 5, 'decay_minutes' => 1, 'by' => 'ip'],
    ]);

    limiteDesde('203.0.113.50', 'GET', '/mw-test/lectura')->assertOk()->assertHeaderMissing('X-RateLimit-Limit');
});

// BUG conocido (AdaptiveRateLimitingMiddleware::matchesPattern, mismo patrón que IpWhitelistMiddleware).
test('un patrón con comodín como admin/* clasifica la ruta como admin', function () {
    config([
        'rate-limiting.patterns.admin' => ['mw-test/admin/*'],
        'rate-limiting.limits.admin' => ['max_attempts' => 1, 'decay_minutes' => 1, 'by' => 'ip'],
    ]);
    Route::middleware(['api'])->get('/mw-test/admin/cosa', fn () => response()->json(['ok' => true]));

    limiteDesde('203.0.113.50', 'GET', '/mw-test/admin/cosa')->assertOk();
    limiteDesde('203.0.113.50', 'GET', '/mw-test/admin/cosa')->assertStatus(429);
});
