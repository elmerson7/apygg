<?php

use App\Models\User;
use App\Notifications\TenantInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ActsWithHeaders;
use Tests\Support\AssertsTenantIsolation;
use Tests\Support\InteractsWithTenancy;

/*
 * Contrato de multiempresa (docs/multi-tenancy.md, docs/tenant-onboarding.md): alta, miembros, invitaciones,
 * ajustes, auditoría y exportación, validados contra docs/openapi.json con `assertMatchesOpenApi()`.
 * Ver docs/api-contract.md. Pertenece al módulo `tenancy` (modules/tenancy.php).
 */

uses(RefreshDatabase::class, InteractsWithTenancy::class, ActsWithHeaders::class, AssertsTenantIsolation::class);

beforeEach(function () {
    $this->bootIsolation();
    config([
        'multi-tenancy.onboarding.signup.enabled' => true,
        'queue.default' => 'sync',
        'rate-limiting.limits.auth.max_attempts' => 1000,
    ]);
    $this->owner = $this->isoUser($this->a, 'owner');
    $this->raso = $this->isoUser($this->a, 'member');
});

/** Llamada del dueño de A (o del actor dado) y su contrato. */
function tcLlamar($test, string $method, string $uri, array $body = [], ?User $as = null)
{
    return $test->isoCall($test->isoHeaders($as ?? $test->owner, $test->a), $method, $uri, $body);
}

test('POST /tenants cumple el contrato, y sin token o con datos inválidos da 401 y 422', function () {
    $nuevo = User::factory()->create();
    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($nuevo)];

    $this->assertMatchesOpenApi(
        $this->isoCall($headers, 'POST', '/tenants', ['name' => 'Mi Empresa', 'slug' => 'mi-empresa'])->assertCreated()
    );

    $invalido = $this->isoCall($headers, 'POST', '/tenants', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');

    $sinToken = $this->isoCall([], 'POST', '/tenants', ['name' => 'X', 'slug' => 'xx-corp'])->assertUnauthorized();
    $this->assertMatchesOpenApi($sinToken);
    expect($sinToken->json('code'))->toBeString();
});

test('GET /tenants/mine cumple el contrato', function () {
    $this->assertMatchesOpenApi(
        $this->isoCall($this->isoHeaders($this->owner, $this->a), 'GET', '/tenants/mine')->assertOk()
    );
});

test('GET /tenant/members cumple el contrato, y un miembro raso o sin token da 403 y 401', function () {
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/members')->assertOk());

    $sinPermiso = tcLlamar($this, 'PATCH', '/tenant/members/'.$this->owner->id, ['role' => 'member'], $this->raso)->assertForbidden();
    $this->assertMatchesOpenApi($sinPermiso);
    expect($sinPermiso->json('code'))->toBe('forbidden');

    $sinToken = $this->isoCall(['X-Tenant' => 'acme'], 'GET', '/tenant/members')->assertUnauthorized();
    $this->assertMatchesOpenApi($sinToken);
});

test('PATCH, suspend, reactivate y DELETE de miembros cumplen el contrato, y un rol inválido da 422', function () {
    $this->assertMatchesOpenApi(tcLlamar($this, 'PATCH', '/tenant/members/'.$this->raso->id, ['role' => 'admin'])->assertOk());

    $invalido = tcLlamar($this, 'PATCH', '/tenant/members/'.$this->raso->id, ['role' => 'inexistente'])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');

    $this->assertMatchesOpenApi(tcLlamar($this, 'POST', '/tenant/members/'.$this->raso->id.'/suspend')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'POST', '/tenant/members/'.$this->raso->id.'/reactivate')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'DELETE', '/tenant/members/'.$this->raso->id)->assertOk());
});

test('las invitaciones (crear, listar, reenviar, cancelar y aceptar) cumplen el contrato', function () {
    Notification::fake();

    $this->assertMatchesOpenApi($crear = tcLlamar($this, 'POST', '/tenant/invitations', ['email' => 'nuevo@example.com'])->assertCreated());
    $id = $crear->json('data.id');

    $invalido = tcLlamar($this, 'POST', '/tenant/invitations', ['email' => 'no-es-email'])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);

    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/invitations')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'POST', "/tenant/invitations/{$id}/resend")->assertOk());

    $token = null;
    Notification::assertSentTo(new AnonymousNotifiable, TenantInvitationNotification::class, function ($n) use (&$token) {
        preg_match('/token=([^&]+)/', $n->acceptUrl(), $m);
        $token = urldecode($m[1]);

        return true;
    });

    $invitado = User::factory()->create(['email' => 'nuevo@example.com']);
    $headersInvitado = ['Authorization' => 'Bearer '.JWTAuth::fromUser($invitado)];

    $invalidoAccept = $this->isoCall($headersInvitado, 'POST', '/tenant/invitations/accept', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalidoAccept);

    $this->assertMatchesOpenApi($this->isoCall($headersInvitado, 'POST', '/tenant/invitations/accept', ['token' => $token])->assertOk());

    $this->assertMatchesOpenApi($otra = tcLlamar($this, 'POST', '/tenant/invitations', ['email' => 'otro@example.com'])->assertCreated());
    $this->assertMatchesOpenApi(tcLlamar($this, 'DELETE', '/tenant/invitations/'.$otra->json('data.id'))->assertOk());
});

test('GET y PUT /tenant/locale cumplen el contrato, y un idioma inválido da 422', function () {
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/locale')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'PUT', '/tenant/locale', ['locale' => 'en', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->assertOk());

    $invalido = tcLlamar($this, 'PUT', '/tenant/locale', ['currency' => 'NO-ES-MONEDA'])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
});

test('los ajustes del tenant (listar, fijar, borrar, features y límites) cumplen el contrato', function () {
    $this->assertMatchesOpenApi(tcLlamar($this, 'PUT', '/tenant/settings/general.theme', ['value' => 'dark'])->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/settings')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/features')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/limits')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'DELETE', '/tenant/settings/general.theme')->assertOk());

    $sinPermiso = tcLlamar($this, 'PUT', '/tenant/settings/general.theme', ['value' => 'dark'], $this->raso)->assertForbidden();
    $this->assertMatchesOpenApi($sinPermiso);
    expect($sinPermiso->json('code'))->toBe('forbidden');
});

test('GET /tenant/audit cumple el contrato y un miembro raso da 403', function () {
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/audit')->assertOk());

    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/audit', [], $this->raso)->assertForbidden());
});

test('POST /tenant/exports/members con un formato inválido cumple el contrato de error 422', function () {
    $invalido = tcLlamar($this, 'POST', '/tenant/exports/members', ['format' => 'exe'])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');

    $sinPermiso = tcLlamar($this, 'GET', '/tenant/exports', [], $this->raso)->assertForbidden();
    $this->assertMatchesOpenApi($sinPermiso);
});

test('la exportación de miembros (crear, listar y consultar) cumple el contrato', function () {
    $this->assertMatchesOpenApi($crear = tcLlamar($this, 'POST', '/tenant/exports/members', ['format' => 'csv'])->assertStatus(202));
    $id = $crear->json('data.id');

    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', '/tenant/exports')->assertOk());
    $this->assertMatchesOpenApi(tcLlamar($this, 'GET', "/tenant/exports/{$id}")->assertOk());
});

test('POST /tenant/invitations/accept con token inexistente cumple el contrato de error 404', function () {
    $invitado = User::factory()->create();
    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($invitado)];

    $falso = $this->isoCall($headers, 'POST', '/tenant/invitations/accept', ['token' => str_repeat('a', 64)])->assertNotFound();
    $this->assertMatchesOpenApi($falso);
});
