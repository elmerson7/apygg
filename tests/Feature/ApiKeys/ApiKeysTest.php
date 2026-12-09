<?php

use App\Contracts\PasswordServiceInterface;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\CacheService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([RoleSeeder::class, PermissionSeeder::class]);
});

function akUsuario(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::where('name', 'user')->first());
    $user->givePermissionTo('api-keys.manage');

    return $user;
}

function akAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('admin');

    return $user;
}

function akJwt(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}

/** @return array{0: string, 1: ApiKey} */
function akCrear(User $user, array $scopes, ?DateTimeInterface $expira = null): array
{
    $r = app(ApiKeyService::class)->create($user, 'integracion', $scopes, $expira);

    return [$r['key'], $r['api_key']];
}

test('una key con el scope pedido accede a la ruta de ejemplo', function () {
    $user = akUsuario();
    [$key] = akCrear($user, ['profile.read']);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonPath('data.api_key.scopes', ['profile.read']);
});

test('tambien se acepta la key como Bearer', function () {
    [$key] = akCrear(akUsuario(), ['profile.read']);

    $this->getJson('/api-key/whoami', ['Authorization' => 'Bearer '.$key])->assertOk();
});

test('una key sin scopes no tiene acceso a nada', function () {
    [$key] = akCrear(akUsuario(), []);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertForbidden();
});

test('una key con otro scope recibe 403', function () {
    $user = akUsuario();
    $user->givePermissionTo('users.read');
    [$key] = akCrear($user, ['users.read']);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertForbidden();
});

test('el scope comodin da acceso explicito total', function () {
    [$key] = akCrear(akAdmin(), ['*']);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertOk();
});

test('sin key o con una key inventada responde 401', function () {
    $this->getJson('/api-key/whoami')->assertUnauthorized();
    $this->getJson('/api-key/whoami', ['X-API-Key' => 'apygg_live_inventada'])->assertUnauthorized();
});

test('un JWT no sirve como API Key', function () {
    $this->getJson('/api-key/whoami', akJwt(akUsuario()))->assertUnauthorized();
});

test('una key caducada responde 401', function () {
    [$key, $modelo] = akCrear(akUsuario(), ['profile.read']);
    $modelo->update(['expires_at' => now()->subMinute()]);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertUnauthorized();
});

test('una key revocada deja de funcionar en el acto', function () {
    $user = akUsuario();
    [$key, $modelo] = akCrear($user, ['profile.read']);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertOk();
    $this->withHeaders(akJwt($user))->deleteJson("/api-keys/{$modelo->id}")->assertOk();

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertUnauthorized();
});

test('las keys se pueden crear por la API y sin scopes quedan sin acceso', function () {
    $user = akUsuario();

    $key = $this->withHeaders(akJwt($user))->postJson('/api-keys', ['name' => 'Sin scopes'])
        ->assertCreated()->json('data.key');

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertForbidden();
});

test('rotar una key caducada se rechaza', function () {
    $user = akUsuario();
    [, $modelo] = akCrear($user, ['profile.read']);
    $modelo->update(['expires_at' => now()->subDay()]);

    $this->withHeaders(akJwt($user))->postJson("/api-keys/{$modelo->id}/rotate")->assertUnprocessable();
});

test('rotar no alarga la vida de una key que caducaba antes del periodo de gracia', function () {
    $user = akUsuario();
    $caduca = now()->addDays(2)->startOfSecond();
    [, $modelo] = akCrear($user, ['profile.read'], $caduca);

    $this->withHeaders(akJwt($user))->postJson("/api-keys/{$modelo->id}/rotate")->assertCreated();

    expect($modelo->fresh()->expires_at->timestamp)->toBe($caduca->timestamp);
});

test('rotar una key vigente deja la antigua viva solo durante el periodo de gracia', function () {
    $user = akUsuario();
    [$vieja, $modelo] = akCrear($user, ['profile.read']);

    $nueva = $this->withHeaders(akJwt($user))->postJson("/api-keys/{$modelo->id}/rotate")
        ->assertCreated()->json('data.key');

    $this->getJson('/api-key/whoami', ['X-API-Key' => $vieja])->assertOk();
    app('auth')->forgetGuards(); // Octane lo hace entre peticiones; aquí comparten aplicación
    $this->getJson('/api-key/whoami', ['X-API-Key' => $nueva])->assertOk();
    expect($modelo->fresh()->expires_at->between(now()->addDays(6), now()->addDays(8)))->toBeTrue();
});

test('en produccion no se crean ni se aceptan keys de prueba', function () {
    $user = akUsuario();
    $r = app(ApiKeyService::class)->create($user, 'prueba', ['profile.read'], null, 'test');

    $this->getJson('/api-key/whoami', ['X-API-Key' => $r['key']])->assertOk();

    $this->app->detectEnvironment(fn () => 'production');

    $this->getJson('/api-key/whoami', ['X-API-Key' => $r['key']])->assertUnauthorized();
    $this->withHeaders(akJwt($user))->postJson('/api-keys', ['name' => 'Prueba', 'environment' => 'test'])->assertUnprocessable();
});

test('un usuario no puede revocar la key de otro', function () {
    [, $modelo] = akCrear(akUsuario(), ['profile.read']);

    $this->withHeaders(akJwt(akUsuario()))->deleteJson("/api-keys/{$modelo->id}")->assertForbidden();
});

// H2: una key nunca da más que su dueño.

test('sin api-keys.manage no se crea ni se rota una key por la API', function () {
    $user = User::factory()->create();
    $user->assignRole('user');
    [, $modelo] = akCrear($user, ['profile.read']);

    $this->withHeaders(akJwt($user))->postJson('/api-keys', ['name' => 'Nueva'])->assertForbidden();
    $this->withHeaders(akJwt($user))->postJson("/api-keys/{$modelo->id}/rotate")->assertForbidden();
});

test('un usuario no crea una key con un scope que no tiene como permiso', function (string $scope) {
    $user = akUsuario();

    $this->withHeaders(akJwt($user))
        ->postJson('/api-keys', ['name' => 'Escalada', 'scopes' => [$scope]])
        ->assertUnprocessable()
        ->assertJsonPath('business_code', 'API_KEY_SCOPE_NOT_ALLOWED');

    expect(ApiKey::query()->where('user_id', $user->id)->count())->toBe(0);
})->with(['*', 'users.delete', 'users.read']);

test('un usuario crea una key con un scope que sí tiene y con los scopes de datos propios', function () {
    $user = akUsuario();
    $user->givePermissionTo('users.read');

    $this->withHeaders(akJwt($user))
        ->postJson('/api-keys', ['name' => 'Lectura', 'scopes' => ['users.read', 'profile.read']])
        ->assertCreated();
});

test('rotar una key no conserva scopes que el dueño ya no tiene', function () {
    $user = akUsuario();
    $user->givePermissionTo('users.read');
    [, $modelo] = akCrear($user, ['users.read']);
    $user->revokePermissionTo('users.read');

    $this->withHeaders(akJwt($user))
        ->postJson("/api-keys/{$modelo->id}/rotate")
        ->assertUnprocessable()
        ->assertJsonPath('business_code', 'API_KEY_SCOPE_NOT_ALLOWED');
});

test('un admin sí crea una key con el comodín', function () {
    $this->withHeaders(akJwt(akAdmin()))
        ->postJson('/api-keys', ['name' => 'Total', 'scopes' => ['*']])
        ->assertCreated();
});

test('una key pierde el acceso cuando su dueño pierde el permiso del scope', function () {
    Route::middleware(['auth:api-key', 'api-key-scope:users.read'])->get('/_test/ak-users', fn () => response()->noContent());
    $user = akUsuario();
    $user->givePermissionTo('users.read');
    [$key] = akCrear($user, ['users.read']);

    $this->getJson('/_test/ak-users', ['X-API-Key' => $key])->assertStatus(204);

    $user->revokePermissionTo('users.read');
    app('auth')->forgetGuards();

    $this->getJson('/_test/ak-users', ['X-API-Key' => $key])
        ->assertForbidden()
        ->assertJsonPath('code', 'insufficient_scope');
});

test('una key con comodín de un ex admin deja de valer', function () {
    $admin = akAdmin();
    [$key] = akCrear($admin, ['*']);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertOk();

    $admin->removeRole('admin');
    app('auth')->forgetGuards();

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertForbidden();
});

test('una key con un scope de datos propios sigue valiendo aunque el dueño no tenga rol', function () {
    $user = User::factory()->create();
    [$key] = akCrear($user, ['profile.read']);

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertOk();
});

test('restablecer la contraseña revoca las API keys del usuario', function () {
    $user = akUsuario();
    [$key] = akCrear($user, ['profile.read']);
    $token = app(PasswordServiceInterface::class)->generateResetToken($user);

    expect(app(PasswordServiceInterface::class)->resetPassword($user->email, $token, 'Nueva-Clave-123!'))->toBeTrue();

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertUnauthorized();
    expect(ApiKey::query()->where('user_id', $user->id)->count())->toBe(0);
});

test('un reset con token inválido no toca las API keys', function () {
    $user = akUsuario();
    [$key] = akCrear($user, ['profile.read']);

    expect(app(PasswordServiceInterface::class)->resetPassword($user->email, 'token-falso', 'Nueva-Clave-123!'))->toBeFalse();

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertOk();
});

test('el cambio normal de contraseña no revoca las API keys', function () {
    $user = akUsuario();
    $user->forceFill(['password' => Hash::make('Clave-Actual-123!')])->save();
    [$key] = akCrear($user, ['profile.read']);

    expect(app(PasswordServiceInterface::class)->changePassword($user, 'Clave-Actual-123!', 'Otra-Clave-456!'))->toBeTrue();

    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertOk();
});

test('revocar todas las keys no limpia la cache hasta confirmar la transaccion', function () {
    $user = akUsuario();
    $key = app(ApiKeyService::class)->create($user, 'una', ['profile.read'])['key'];
    $apiKey = ApiKey::where('user_id', $user->id)->firstOrFail();
    $cacheKey = 'api_key:'.$apiKey->key;
    CacheService::set($cacheKey, 'valida', 60);

    try {
        DB::transaction(function () use ($user) {
            app(ApiKeyService::class)->revokeAllForUser($user->id, 'prueba');

            throw new RuntimeException('se deshace');
        });
    } catch (RuntimeException) {
    }

    expect(CacheService::has($cacheKey))->toBeTrue()->and(ApiKey::where('user_id', $user->id)->count())->toBe(1);

    DB::transaction(fn () => app(ApiKeyService::class)->revokeAllForUser($user->id, 'prueba'));

    expect(CacheService::has($cacheKey))->toBeFalse();
    $this->getJson('/api-key/whoami', ['X-API-Key' => $key])->assertUnauthorized();
});
