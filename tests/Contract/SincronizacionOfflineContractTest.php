<?php

use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Spatie\Permission\Models\Permission;
use Tests\Support\ActsWithHeaders;
use Tests\Support\InteractsWithTenancy;
use Tests\Support\SyncDemoItem;

/*
 * Contrato del módulo opcional `offline-sync` (docs/offline-sync.md): POST /sync/batch y GET /sync/{resource}
 * validados contra el documento OpenAPI con `assertMatchesOpenApi()`. Ver docs/api-contract.md.
 *
 * Las rutas del módulo solo existen con OFFLINE_SYNC_ENABLED=true; el docs/openapi.json versionado se
 * genera con el módulo apagado y no las describe, así que estos tests se omiten hasta que el documento
 * las incluya. Para ejecutarlos: exporta el documento con el flag encendido y apúntalo con OPENAPI_SPEC
 * (ver tests/Support/OpenApiValidator.php).
 */

uses(RefreshDatabase::class, InteractsWithTenancy::class, ActsWithHeaders::class);

/** ¿El documento de contrato describe las rutas del módulo? */
function contratoDescribeSync(): bool
{
    $spec = json_decode((string) file_get_contents((string) (getenv('OPENAPI_SPEC') ?: base_path('docs/openapi.json'))), true);

    return isset($spec['paths']['/sync/batch']);
}

beforeEach(function () {
    if (! contratoDescribeSync()) {
        $this->markTestSkipped('docs/openapi.json no describe /sync (módulo offline-sync apagado al exportarlo).');
    }

    $this->seed([RoleSeeder::class, PermissionSeeder::class]);
    $this->enableTenancy();

    Schema::create('sync_demo_items', function (Blueprint $table) {
        $table->uuid('id')->primary();
        $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
        $table->string('title');
        $table->jsonb('meta')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    config([
        'offline-sync.enabled' => true,
        'offline-sync.resources' => ['items' => [
            'model' => SyncDemoItem::class,
            'permissions' => ['viewAny' => 'syncdemo.read', 'create' => 'syncdemo.write', 'update' => 'syncdemo.write', 'delete' => 'syncdemo.delete'],
            'create_rules' => ['title' => 'required|string|max:100'],
        ]],
    ]);

    // Las rutas del módulo solo se registran con el flag encendido: se recargan.
    app('router')->setRoutes(new RouteCollection);
    Route::middleware('api')->group(base_path('routes/api.php'));
    app('router')->getRoutes()->refreshNameLookups();

    $this->a = $this->makeTenant('acme');

    foreach (['syncdemo.read', 'syncdemo.write', 'syncdemo.delete'] as $p) {
        Permission::query()->firstOrCreate(['name' => $p, 'guard_name' => 'api'], ['display_name' => $p, 'resource' => 'syncdemo', 'action' => explode('.', $p)[1]]);
    }

    $this->ana = User::factory()->create();
    $this->ana->assignRole(Role::where('name', 'user')->first());
    $this->ana->givePermissionTo(['syncdemo.read', 'syncdemo.write', 'syncdemo.delete']);
    $this->addMember($this->a, $this->ana);
});

function syncContratoHeaders(User $user, $tenant): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user), 'X-Tenant' => (string) $tenant->id];
}

/** @return array<string, mixed> */
function syncContratoOp(string $op, array $extra = []): array
{
    return ['idempotency_key' => 'k-'.Str::random(12), 'resource' => 'items', 'op' => $op, ...$extra];
}

test('POST /sync/batch cumple el contrato con operaciones de crear, actualizar y borrar', function () {
    $id = (string) Str::uuid7();
    $headers = syncContratoHeaders($this->ana, $this->a);

    $crear = $this->asHeaders($headers)->postJson('/sync/batch', ['operations' => [syncContratoOp('create', ['id' => $id, 'data' => ['title' => 'Primera']])]])->assertOk();
    $this->assertMatchesOpenApi($crear);
    expect($crear->json('data.succeeded'))->toBe(1);

    $this->assertMatchesOpenApi(
        $this->asHeaders($headers)->postJson('/sync/batch', ['operations' => [syncContratoOp('update', ['id' => $id, 'data' => ['title' => 'Cambio']])]])->assertOk()
    );
    $this->assertMatchesOpenApi(
        $this->asHeaders($headers)->postJson('/sync/batch', ['operations' => [syncContratoOp('delete', ['id' => $id])]])->assertOk()
    );
});

test('POST /sync/batch cumple el contrato de error con lote inválido (422) y sin token (401)', function () {
    $invalido = $this->asHeaders(syncContratoHeaders($this->ana, $this->a))->postJson('/sync/batch', ['operations' => [['resource' => 'items', 'op' => 'create']]])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');

    $sinToken = $this->asHeaders([])->postJson('/sync/batch', ['operations' => []])->assertUnauthorized();
    $this->assertMatchesOpenApi($sinToken);
    expect($sinToken->json('code'))->toBeString();
});

test('GET /sync/{resource} cumple el contrato y un recurso desconocido da 404', function () {
    $headers = syncContratoHeaders($this->ana, $this->a);
    $this->asHeaders($headers)->postJson('/sync/batch', ['operations' => [syncContratoOp('create', ['data' => ['title' => 'Algo']])]])->assertOk();

    $this->assertMatchesOpenApi($this->asHeaders($headers)->getJson('/sync/items')->assertOk());

    $desconocido = $this->asHeaders($headers)->getJson('/sync/inexistente')->assertNotFound();
    $this->assertMatchesOpenApi($desconocido);
    expect($desconocido->json('code'))->toBeString();
});

test('GET /sync/{resource} sin permiso de lectura cumple el contrato de error 403', function () {
    $sinPermiso = User::factory()->create();
    $this->addMember($this->a, $sinPermiso);

    $res = $this->asHeaders(syncContratoHeaders($sinPermiso, $this->a))->getJson('/sync/items')->assertForbidden();
    $this->assertMatchesOpenApi($res);
    expect($res->json('code'))->toBe('forbidden')->and($res->json('request_id'))->toBeString();
});
