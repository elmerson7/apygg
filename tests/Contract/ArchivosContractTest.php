<?php

use App\Contracts\SettingsRegistryInterface;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ActsWithHeaders;

/*
 * Contrato de archivos (docs/files.md): respuestas validadas contra docs/openapi.json con
 * `assertMatchesOpenApi()`. Ver docs/api-contract.md.
 */

uses(RefreshDatabase::class, ActsWithHeaders::class);

beforeEach(function () {
    $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    Storage::fake('public');
    Storage::fake('local');
});

function usuarioArchivosContrato(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::where('name', 'user')->first());

    return $user;
}

/** @return array<string, string> */
function bearerArchivosContrato(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}

function pngContrato(): UploadedFile
{
    $ruta = tempnam(sys_get_temp_dir(), 'apygg');
    file_put_contents($ruta, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

    return new UploadedFile($ruta, 'foto.png', null, null, true);
}

test('POST /files cumple el contrato, y sin archivo o sin token da 422 y 401', function () {
    $headers = bearerArchivosContrato(usuarioArchivosContrato());

    $this->assertMatchesOpenApi($this->asHeaders($headers)->postJson('/files', ['file' => pngContrato()])->assertCreated());

    $invalido = $this->asHeaders($headers)->postJson('/files', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');

    $sinToken = $this->asHeaders([])->postJson('/files', ['file' => pngContrato()])->assertUnauthorized();
    $this->assertMatchesOpenApi($sinToken);
    expect($sinToken->json('code'))->toBeString();
});

test('GET /files, GET /files/usage y GET /files/{id} cumplen el contrato', function () {
    $headers = bearerArchivosContrato(usuarioArchivosContrato());
    $id = $this->asHeaders($headers)->postJson('/files', ['file' => pngContrato()])->assertCreated()->json('data.id');

    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson('/files')->assertOk());
    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson('/files/usage')->assertOk());
    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson("/files/{$id}")->assertOk());
});

test('GET /files/{id} de otro usuario da 403 y uno inexistente 404 con el contrato de error', function () {
    $id = $this->asHeaders(bearerArchivosContrato(usuarioArchivosContrato()))->postJson('/files', ['file' => pngContrato()])->assertCreated()->json('data.id');
    $otro = bearerArchivosContrato(usuarioArchivosContrato());

    $ajeno = $this->asHeaders($otro)->getJson("/files/{$id}")->assertForbidden();
    $this->assertMatchesOpenApi($ajeno);
    expect($ajeno->json('code'))->toBe('forbidden');

    $inexistente = $this->asHeaders($otro)->getJson('/files/999999')->assertNotFound();
    $this->assertMatchesOpenApi($inexistente);
    expect($inexistente->json('code'))->toBe('not_found');
});

test('PUT /files/{id} cumple el contrato y el de otro usuario da 403', function () {
    $headers = bearerArchivosContrato(usuarioArchivosContrato());
    $id = $this->asHeaders($headers)->postJson('/files', ['file' => pngContrato()])->assertCreated()->json('data.id');

    $this->assertMatchesOpenApi($this->asHeaders($headers)->putJson("/files/{$id}", ['description' => 'Nueva'])->assertOk());

    $ajeno = $this->asHeaders(bearerArchivosContrato(usuarioArchivosContrato()))->putJson("/files/{$id}", ['description' => 'x'])->assertForbidden();
    $this->assertMatchesOpenApi($ajeno);
});

test('GET /files/{id}/temporary-url de un archivo público cumple el contrato y sin token da 401', function () {
    app(SettingsRegistryInterface::class)->setPlatform('security.allow_public_sharing', true);
    $headers = bearerArchivosContrato(usuarioArchivosContrato());
    $id = $this->asHeaders($headers)->postJson('/files', ['file' => pngContrato(), 'is_public' => true])->assertCreated()->json('data.id');

    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson("/files/{$id}/temporary-url")->assertOk());

    $sinToken = $this->asHeaders([])->getJson("/files/{$id}/temporary-url")->assertUnauthorized();
    $this->assertMatchesOpenApi($sinToken);
    expect($sinToken->json('code'))->toBeString();
});

test('DELETE /files/{id} cumple el contrato y el de otro usuario da 403', function () {
    $headers = bearerArchivosContrato(usuarioArchivosContrato());
    $id = $this->asHeaders($headers)->postJson('/files', ['file' => pngContrato()])->assertCreated()->json('data.id');

    $ajeno = $this->asHeaders(bearerArchivosContrato(usuarioArchivosContrato()))->deleteJson("/files/{$id}")->assertForbidden();
    $this->assertMatchesOpenApi($ajeno);

    $this->assertMatchesOpenApi($this->asHeaders($headers)->deleteJson("/files/{$id}")->assertOk());
});

test('GET /files/{id}/temporary-url de un archivo privado cumple el contrato', function () {
    $headers = bearerArchivosContrato(usuarioArchivosContrato());
    $id = $this->asHeaders($headers)->postJson('/files', ['file' => pngContrato()])->assertCreated()->json('data.id');

    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson("/files/{$id}/temporary-url")->assertOk());
});
