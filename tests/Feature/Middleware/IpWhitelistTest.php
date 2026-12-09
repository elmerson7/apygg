<?php

use App\Enums\ErrorCode;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['api', 'ip.whitelist'])->group(function () {
        Route::get('/mw-test/critico', fn () => response()->json(['ok' => true]));
        Route::get('/mw-test/libre', fn () => response()->json(['ok' => true]));
    });
});

function ipDesde(string $ip, string $uri = '/mw-test/critico')
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->getJson($uri);
}

test('una IP dentro de la whitelist del endpoint crítico pasa', function () {
    config(['security.critical_endpoints' => ['mw-test/critico'], 'security.ip_whitelist' => ['203.0.113.5']]);

    ipDesde('203.0.113.5')->assertOk()->assertJsonPath('ok', true);
});

test('una IP fuera de la whitelist recibe 403 con code ip_not_allowed y request_id', function () {
    config(['security.critical_endpoints' => ['mw-test/critico'], 'security.ip_whitelist' => ['203.0.113.5']]);

    ipDesde('198.51.100.9')
        ->assertForbidden()
        ->assertJsonPath('code', ErrorCode::IpNotAllowed->value)
        ->assertJsonStructure(['code', 'request_id']);
});

test('un rango CIDR de la whitelist específica del endpoint permite a sus IP y deniega al resto', function () {
    config([
        'security.critical_endpoints' => ['mw-test/critico'],
        'security.endpoint_whitelists' => ['mw-test/critico' => ['10.1.2.0/24']],
    ]);

    ipDesde('10.1.2.77')->assertOk();
    ipDesde('10.1.3.77')->assertForbidden()->assertJsonPath('code', 'ip_not_allowed');
});

test('una ruta que no es crítica no exige whitelist', function () {
    config(['security.critical_endpoints' => ['mw-test/critico'], 'security.ip_whitelist' => ['203.0.113.5']]);

    ipDesde('198.51.100.9', '/mw-test/libre')->assertOk();
});

test('sin endpoints críticos configurados no se exige whitelist', function () {
    config(['security.critical_endpoints' => [], 'security.ip_whitelist' => ['203.0.113.5']]);

    ipDesde('198.51.100.9')->assertOk();
});

test('una IP de la blacklist global se bloquea aunque la ruta no sea crítica, por IP exacta o por CIDR', function () {
    config(['security.critical_endpoints' => [], 'security.ip_blacklist' => ['198.51.100.9', '192.0.2.0/28']]);

    ipDesde('198.51.100.9', '/mw-test/libre')->assertForbidden()->assertJsonPath('code', 'ip_not_allowed')->assertJsonStructure(['request_id']);
    ipDesde('192.0.2.5', '/mw-test/libre')->assertForbidden();
    ipDesde('192.0.2.200', '/mw-test/libre')->assertOk();
});

test('el mensaje de bloqueo sale de la configuración', function () {
    config(['security.critical_endpoints' => ['mw-test/critico'], 'security.ip_whitelist' => ['203.0.113.5'], 'security.blocked_message' => 'No pasas.']);

    ipDesde('198.51.100.9')->assertForbidden()->assertJsonPath('message', 'No pasas.');
});

// BUG conocido (app/Http/Middleware/IpWhitelistMiddleware.php matchesPattern): `preg_quote` escapa el `*`
// y el `str_replace('*', '.*')` posterior produce `\.*`, así que `admin/*` no casa con `admin/logs`.
test('un patrón con comodín en critical_endpoints protege las rutas que cubre', function () {
    config(['security.critical_endpoints' => ['mw-test/*'], 'security.ip_whitelist' => ['203.0.113.5']]);

    ipDesde('198.51.100.9')->assertForbidden();
});
