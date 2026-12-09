<?php

use App\Enums\TenantMembershipStatus;
use App\Http\Controllers\Auth\BroadcastAuthController;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\InteractsWithTenancy;

uses(RefreshDatabase::class, InteractsWithTenancy::class);

/**
 * Ejecuta el callback registrado en routes/channels.php para ese patrón (el mismo que Echo/Reverb
 * invoca tras normalizar `presence-`). Devuelve el payload o false si se deniega.
 *
 * @return array<string, mixed>|bool
 */
function autorizarCanal(User $user, string $patron, mixed ...$parametros): array|bool
{
    $driver = Broadcast::driver();
    require base_path('routes/channels.php');

    $canales = (new ReflectionProperty(Broadcaster::class, 'channels'))->getValue($driver);
    $callback = $canales[$patron] ?? throw new RuntimeException("Canal {$patron} no registrado");

    return $callback($user, ...$parametros) ?: false;
}

test('un miembro activo entra al canal de presencia de su tenant y no se expone su correo', function () {
    $this->enableTenancy();
    $a = $this->makeTenant('acme');
    $user = User::factory()->create();
    $this->addMember($a, $user);

    $payload = autorizarCanal($user, 'tenant.{tenantId}', $a->id);

    expect($payload)->toBe(['id' => $user->id, 'name' => $user->name])
        ->and($payload)->not->toHaveKey('email');
});

test('un usuario de otro tenant no entra al canal de presencia', function () {
    $this->enableTenancy();
    $a = $this->makeTenant('acme');
    $b = $this->makeTenant('beta');
    $deB = User::factory()->create();
    $this->addMember($b, $deB);

    expect(autorizarCanal($deB, 'tenant.{tenantId}', $a->id))->toBeFalse();
});

test('un miembro suspendido no entra al canal de presencia de su tenant', function () {
    $this->enableTenancy();
    $a = $this->makeTenant('acme');
    $user = User::factory()->create();
    $this->addMember($a, $user, TenantMembershipStatus::Suspended);

    expect(autorizarCanal($user, 'tenant.{tenantId}', $a->id))->toBeFalse();
});

test('con multiempresa activo el canal de presencia de plataforma se deniega', function () {
    $this->enableTenancy();

    expect(autorizarCanal(User::factory()->create(), 'online'))->toBeFalse();
});

test('con multiempresa apagado el canal de plataforma admite al usuario sin correo en el payload', function () {
    $user = User::factory()->create();

    expect(autorizarCanal($user, 'online'))->toBe(['id' => $user->id, 'name' => $user->name]);
});

test('no hay canales públicos registrados: los antiguos notifications y test-messages ya no existen', function () {
    $driver = Broadcast::driver();
    require base_path('routes/channels.php');

    $canales = array_keys((new ReflectionProperty(Broadcaster::class, 'channels'))->getValue($driver));

    expect($canales)->not->toContain('notifications')
        ->and($canales)->not->toContain('test-messages')
        ->and($canales)->toContain('user.{userId}', 'private-user.{userId}', 'tenant.{tenantId}');
});

test('la autenticación de canales no devuelve el mensaje de la excepción interna', function () {
    $user = User::factory()->create();

    Broadcast::shouldReceive('auth')->andThrow(new RuntimeException('SQLSTATE[08006] host=10.0.0.5 secreto'));

    $request = Request::create('/broadcasting/auth', 'POST', ['channel_name' => 'private-user.1', 'socket_id' => '123.456']);
    $request->setUserResolver(fn () => $user);

    $res = app(BroadcastAuthController::class)->authenticate($request);

    expect($res->getStatusCode())->toBe(403)
        ->and($res->getContent())->not->toContain('SQLSTATE')->not->toContain('10.0.0.5');
});

test('POST /broadcasting/auth con JWT llega al controller y autoriza solo el canal propio', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'k',
        'broadcasting.connections.reverb.secret' => 's',
        'broadcasting.connections.reverb.app_id' => '1',
    ]);
    app(BroadcastManager::class)->purge('reverb');
    require base_path('routes/channels.php'); // los canales viven en la instancia del driver
    $user = User::factory()->create();
    $otro = User::factory()->create();
    $this->postJson('/broadcasting/auth', ['channel_name' => 'private-private-user.'.$user->id, 'socket_id' => '123.456'])
        ->assertUnauthorized();

    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];

    $this->withHeaders($headers)
        ->postJson('/broadcasting/auth', ['channel_name' => 'private-private-user.'.$user->id, 'socket_id' => '123.456'])
        ->assertOk()->assertJsonStructure(['auth']);

    $this->withHeaders($headers)
        ->postJson('/broadcasting/auth', ['channel_name' => 'private-private-user.'.$otro->id, 'socket_id' => '123.456'])
        ->assertForbidden();
});

test('POST /broadcasting/auth con broadcasting apagado responde 404 sin reportar una excepcion', function () {
    config(['broadcasting.default' => 'null']);
    app(BroadcastManager::class)->purge('null');
    $user = User::factory()->create();
    $reportados = [];
    $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reportados) {
        $reportados[] = $e;
    });

    $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($user)])
        ->postJson('/broadcasting/auth', ['channel_name' => 'private-private-user.'.$user->id, 'socket_id' => '123.456'])
        ->assertNotFound();

    expect($reportados)->toBe([]);
});

test('el canal user.{userId} deja entrar solo al propio usuario y el alias obsoleto private-user sigue igual', function () {
    $user = User::factory()->create();
    $otro = User::factory()->create();

    expect(autorizarCanal($user, 'user.{userId}', $user->id))->toBeTrue()
        ->and(autorizarCanal($user, 'user.{userId}', $otro->id))->toBeFalse()
        ->and(autorizarCanal($user, 'private-user.{userId}', $user->id))->toBeTrue()
        ->and(autorizarCanal($user, 'private-user.{userId}', $otro->id))->toBeFalse();
});

test('POST /broadcasting/auth acepta private-user.N (echo.private("user.N")) solo para el propio canal', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'k',
        'broadcasting.connections.reverb.secret' => 's',
        'broadcasting.connections.reverb.app_id' => '1',
    ]);
    app(BroadcastManager::class)->purge('reverb');
    require base_path('routes/channels.php');
    $user = User::factory()->create();
    $otro = User::factory()->create();
    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];

    $this->withHeaders($headers)
        ->postJson('/broadcasting/auth', ['channel_name' => 'private-user.'.$user->id, 'socket_id' => '123.456'])
        ->assertOk()->assertJsonStructure(['auth']);

    $this->withHeaders($headers)
        ->postJson('/broadcasting/auth', ['channel_name' => 'private-user.'.$otro->id, 'socket_id' => '123.456'])
        ->assertForbidden();
});
