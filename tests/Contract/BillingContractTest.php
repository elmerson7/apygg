<?php

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActsWithHeaders;
use Tests\Support\AssertsTenantIsolation;
use Tests\Support\InteractsWithBilling;
use Tests\Support\InteractsWithTenancy;

/*
 * Contrato de facturación (docs/billing.md): planes, suscripción, método de pago, facturas y rutas de
 * plataforma, validados contra docs/openapi.json con `assertMatchesOpenApi()`. Ver docs/api-contract.md.
 * Pertenece al módulo `billing` (modules/billing.php).
 */

uses(RefreshDatabase::class, InteractsWithTenancy::class, ActsWithHeaders::class, AssertsTenantIsolation::class, InteractsWithBilling::class);

beforeEach(function () {
    $this->bootBilling();
    $this->owner = $this->isoUser($this->a, 'owner');
    $this->member = $this->isoUser($this->a, 'member');
    $this->platform = User::factory()->create();
    $this->platform->assignRole(Role::where('name', 'admin')->first());
    // Sin periodo de prueba, contratar cobra y genera factura.
    Plan::query()->where('code', 'pro')->update(['trial_days' => 0]);
});

function bcLlamar($test, string $method, string $uri, array $body = [], ?User $as = null)
{
    return $test->isoCall($test->isoHeaders($as ?? $test->owner, $test->a), $method, $uri, $body);
}

test('POST /tenant/billing/subscription cumple el contrato y el error 403 de plan privado', function () {
    $this->assertMatchesOpenApi(
        bcLlamar($this, 'POST', '/tenant/billing/subscription', ['plan' => 'pro', 'interval' => 'month', 'payment_token' => 'tok_visa'])->assertCreated()
    );

    $this->owner = $this->isoUser($this->b, 'owner');
    $privado = $this->isoCall($this->isoHeaders($this->owner, $this->b), 'POST', '/tenant/billing/subscription', ['plan' => 'enterprise', 'interval' => 'month', 'payment_token' => 'tok_visa'])->assertForbidden();
    $this->assertMatchesOpenApi($privado);
    expect($privado->json('code'))->toBe('plan_private');

});

test('POST /tenant/billing/subscription con cuerpo vacío da 422 y un miembro raso 403', function () {
    $invalido = bcLlamar($this, 'POST', '/tenant/billing/subscription', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');

    $sinPermiso = bcLlamar($this, 'POST', '/tenant/billing/subscription', ['plan' => 'free', 'interval' => 'month'], $this->member)->assertForbidden();
    $this->assertMatchesOpenApi($sinPermiso);
    expect($sinPermiso->json('code'))->toBe('forbidden');
});

test('GET /tenant/billing/subscription cumple el contrato y un miembro raso da 403', function () {
    $this->subscribeTo($this->a, $this->owner);

    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', '/tenant/billing/subscription')->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', '/tenant/billing/subscription', [], $this->member)->assertForbidden());
});

test('preview-change, change, cancel y resume cumplen el contrato', function () {
    $this->subscribeTo($this->a, $this->owner);

    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', '/tenant/billing/subscription/preview-change', ['plan' => 'free', 'interval' => 'month'])->assertOk());

    $invalido = bcLlamar($this, 'POST', '/tenant/billing/subscription/preview-change', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);

    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', '/tenant/billing/subscription/change', ['plan' => 'free', 'interval' => 'month'])->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', '/tenant/billing/subscription/cancel')->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', '/tenant/billing/subscription/resume')->assertOk());
});

test('GET y PUT /tenant/billing/payment-method cumplen el contrato, y un token ausente da 422', function () {
    $this->assertMatchesOpenApi(bcLlamar($this, 'PUT', '/tenant/billing/payment-method', ['token' => 'tok_visa'])->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', '/tenant/billing/payment-method')->assertOk());

    $invalido = bcLlamar($this, 'PUT', '/tenant/billing/payment-method', [])->assertUnprocessable();
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->json('code'))->toBe('validation_failed');
});

test('las facturas (listar, ver y PDF) cumplen el contrato y una inexistente da 404', function () {
    $this->subscribeTo($this->a, $this->owner);
    $id = $this->ctx->run($this->a, fn () => Invoice::query()->value('id'));

    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', '/tenant/billing/invoices')->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', "/tenant/billing/invoices/{$id}")->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', "/tenant/billing/invoices/{$id}/pdf")->assertOk());

    $inexistente = bcLlamar($this, 'GET', '/tenant/billing/invoices/999999')->assertNotFound();
    $this->assertMatchesOpenApi($inexistente);
    expect($inexistente->json('code'))->toBe('not_found');
});

test('POST /tenant/billing/invoices/{id}/pay cumple el contrato con una factura abierta y 404 con una inexistente', function () {
    bcLlamar($this, 'POST', '/tenant/billing/subscription', ['plan' => 'pro', 'interval' => 'month', 'payment_token' => 'tok_declined'])->assertStatus(402);
    bcLlamar($this, 'PUT', '/tenant/billing/payment-method', ['token' => 'tok_visa'])->assertOk();
    $id = $this->ctx->run($this->a, fn () => Invoice::query()->value('id'));

    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', "/tenant/billing/invoices/{$id}/pay")->assertOk());

    $inexistente = bcLlamar($this, 'POST', '/tenant/billing/invoices/999999/pay')->assertNotFound();
    $this->assertMatchesOpenApi($inexistente);
});

test('las rutas de plataforma de facturación cumplen el contrato y al dueño de un tenant le dan 403', function () {
    $this->subscribeTo($this->a, $this->owner);
    $invoiceId = $this->ctx->run($this->a, fn () => Invoice::query()->value('id'));

    $prohibido = bcLlamar($this, 'POST', '/admin/billing/tenants/'.$this->a->id.'/free-period', ['days' => 5, 'reason' => 'x'])->assertForbidden();
    $this->assertMatchesOpenApi($prohibido);
    expect($prohibido->json('code'))->toBe('forbidden');

    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', '/admin/billing/tenants/'.$this->a->id.'/free-period', ['days' => 10, 'reason' => 'Compensación'], $this->platform)->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'POST', '/admin/billing/tenants/'.$this->a->id.'/plan', ['plan' => 'free', 'interval' => 'month', 'reason' => 'Acuerdo'], $this->platform)->assertOk());
    $this->assertMatchesOpenApi(bcLlamar($this, 'GET', '/admin/billing/discrepancies', [], $this->platform)->assertOk());

    $sinMotivo = bcLlamar($this, 'POST', "/admin/billing/invoices/{$invoiceId}/mark-paid", ['reference' => 'TRF-1'], $this->platform)->assertUnprocessable();
    $this->assertMatchesOpenApi($sinMotivo);
});

test('GET /plans cumple el contrato', function () {
    $this->assertMatchesOpenApi($this->asHeaders([])->getJson('/plans')->assertOk());
});

test('GET /plans serializa limits como objeto {} cuando un plan no tiene límites', function () {
    $codigo = (string) Plan::query()->value('code');
    config(["plans.plans.{$codigo}.limits" => []]);

    $response = $this->asHeaders([])->getJson('/plans')->assertOk();

    expect($response->getContent())->toContain('"limits":{}')->not->toContain('"limits":[]');
    $this->assertMatchesOpenApi($response);
});

test('POST /tenant/billing/subscription con un plan inexistente cumple el contrato de error 404', function () {
    $inexistente = bcLlamar($this, 'POST', '/tenant/billing/subscription', ['plan' => 'nope', 'interval' => 'month'])->assertNotFound();
    $this->assertMatchesOpenApi($inexistente);
    expect($inexistente->json('code'))->toBe('plan_not_found');
});
