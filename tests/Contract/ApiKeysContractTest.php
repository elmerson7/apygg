<?php

use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ActsWithHeaders;

/*
 * Contrato de las API Keys (docs/api-keys.md): respuestas validadas contra docs/openapi.json con
 * `assertMatchesOpenApi()`. Ver docs/api-contract.md.
 */

uses(RefreshDatabase::class, ActsWithHeaders::class);

beforeEach(function () {
    $this->seed([RoleSeeder::class, PermissionSeeder::class]);
});

function usuarioKeysContrato(bool $conPermiso = true): User
{
    $user = User::factory()->create();

    if ($conPermiso) {
        $user->givePermissionTo('api-keys.manage');
    }

    return $user;
}

/** @return array<string, string> */
function bearerKeysContrato(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}

test('POST /api-keys cumple el contrato, y sin permiso o con datos inválidos da 403 y 422', function () {
    $this->assertMatchesOpenApi(
        $crear = $this->asHeaders(bearerKeysContrato(usuarioKeysContrato()))->postJson('/api-keys', ['name' => 'Contrato', 'scopes' => ['profile.read']])->assertCreated()
    );
    expect($crear->json('data.key'))->toBeString();

    $prohibido = $this->asHeaders(bearerKeysContrato(usuarioKeysContrato(false)))->postJson('/api-keys', ['name' => 'Contrato'])->assertForbidden();
    $this->assertMatchesOpenApi($prohibido);
    expect($prohibido->json('code'))->toBe('forbidden');

    $invalido = $this->asHeaders(bearerKeysContrato(usuarioKeysContrato()))->postJson('/api-keys', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');
});

test('GET /api-keys y GET /api-keys/{id} cumplen el contrato, y la clave de otro usuario da 403', function () {
    $user = usuarioKeysContrato();
    $creada = app(ApiKeyService::class)->create($user, 'integracion', ['profile.read'])['api_key'];
    $ajena = app(ApiKeyService::class)->create(usuarioKeysContrato(), 'ajena', ['profile.read'])['api_key'];
    $headers = bearerKeysContrato($user);

    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson('/api-keys')->assertOk());
    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson("/api-keys/{$creada->id}")->assertOk());

    $ajeno = $this->asHeaders($headers)->getJson("/api-keys/{$ajena->id}")->assertForbidden();
    $this->assertMatchesOpenApi($ajeno);
    expect($ajeno->json('code'))->toBe('forbidden');
});

test('POST /api-keys/{id}/rotate cumple el contrato y la clave de otro usuario da 403', function () {
    $user = usuarioKeysContrato();
    $propia = app(ApiKeyService::class)->create($user, 'propia', ['profile.read'])['api_key'];
    $ajena = app(ApiKeyService::class)->create(usuarioKeysContrato(), 'ajena', ['profile.read'])['api_key'];
    $headers = bearerKeysContrato($user);

    $this->assertMatchesOpenApi($this->asHeaders($headers)->postJson("/api-keys/{$propia->id}/rotate")->assertCreated());

    $this->assertMatchesOpenApi($this->asHeaders($headers)->postJson("/api-keys/{$ajena->id}/rotate")->assertForbidden());
});

test('DELETE /api-keys/{id} cumple el contrato y sin token da 401', function () {
    $user = usuarioKeysContrato();
    $key = app(ApiKeyService::class)->create($user, 'borrar', ['profile.read'])['api_key'];

    $sinToken = $this->asHeaders([])->deleteJson("/api-keys/{$key->id}")->assertUnauthorized();
    $this->assertMatchesOpenApi($sinToken);
    expect($sinToken->json('code'))->toBeString();

    $this->assertMatchesOpenApi($this->asHeaders(bearerKeysContrato($user))->deleteJson("/api-keys/{$key->id}")->assertOk());
    expect(ApiKey::query()->find($key->id))->toBeNull();
});

test('GET /api-key/whoami cumple el contrato con una clave válida y con una inventada da 401', function () {
    $user = usuarioKeysContrato();
    $clave = app(ApiKeyService::class)->create($user, 'maquina', ['profile.read'])['key'];

    $this->assertMatchesOpenApi($this->asHeaders([])->getJson('/api-key/whoami', ['X-API-Key' => $clave])->assertOk());

    $invalida = $this->asHeaders([])->getJson('/api-key/whoami', ['X-API-Key' => 'apygg_live_inventada'])->assertUnauthorized();
    $this->assertMatchesOpenApi($invalida);
    expect($invalida->json('code'))->toBeString();
});
