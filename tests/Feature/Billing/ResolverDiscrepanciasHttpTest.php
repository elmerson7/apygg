<?php

use App\Models\PaymentDiscrepancy;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActsWithHeaders;
use Tests\Support\AssertsTenantIsolation;
use Tests\Support\InteractsWithBilling;
use Tests\Support\InteractsWithTenancy;

uses(RefreshDatabase::class, InteractsWithTenancy::class, ActsWithHeaders::class, AssertsTenantIsolation::class, InteractsWithBilling::class);

beforeEach(function () {
    $this->bootBilling();
    $this->owner = $this->isoUser($this->a, 'owner');
    $this->platform = User::factory()->create();
    $this->platform->assignRole(Role::where('name', 'admin')->first());
    $this->discrepancia = $this->ctx->run($this->a, fn () => PaymentDiscrepancy::query()->create([
        'kind' => 'succeeded_without_local',
        'gateway' => 'stripe',
        'reference' => 'pi_http_1',
        'amount_minor' => 2900,
        'currency' => 'USD',
        'status' => PaymentDiscrepancy::STATUS_OPEN,
        'detected_at' => now(),
    ]));
    $this->uri = '/admin/billing/discrepancies/'.$this->discrepancia->id.'/resolve';
});

function rdEstado($test): array
{
    $d = $test->ctx->run($test->a, fn () => PaymentDiscrepancy::query()->whereKey($test->discrepancia->id)->sole());

    return [$d->status, $d->resolved_by, $d->resolution_note];
}

test('la plataforma resuelve una discrepancia abierta con nota y queda registrado quién y por qué', function () {
    $res = $this->isoCall($this->isoHeaders($this->platform, $this->a), 'POST', $this->uri, ['note' => 'Reembolsado a mano en Stripe']);

    $res->assertOk()->assertJsonPath('success', true);
    expect(rdEstado($this))->toBe([PaymentDiscrepancy::STATUS_RESOLVED, $this->platform->id, 'Reembolsado a mano en Stripe']);
});

test('un dueño de tenant sin billing.manage recibe 403 y la discrepancia sigue abierta', function () {
    $this->isoCall($this->isoHeaders($this->owner, $this->a), 'POST', $this->uri, ['note' => 'x'])
        ->assertForbidden();

    expect(rdEstado($this)[0])->toBe(PaymentDiscrepancy::STATUS_OPEN);
});

test('sin token responde 401 y la discrepancia sigue abierta', function () {
    $this->asHeaders(['Idempotency-Key' => 'rd-sin-token'])->postJson($this->uri, ['note' => 'x'])
        ->assertUnauthorized();

    expect(rdEstado($this)[0])->toBe(PaymentDiscrepancy::STATUS_OPEN);
});

test('sin nota o con una nota de más de 500 caracteres responde 422 y no se resuelve', function () {
    $headers = $this->isoHeaders($this->platform, $this->a);

    $this->isoCall($headers, 'POST', $this->uri, [])->assertStatus(422)->assertJsonValidationErrors('note');
    $this->isoCall($headers, 'POST', $this->uri, ['note' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('note');
    $this->isoCall($headers, 'POST', $this->uri, ['note' => ['no es texto']])->assertStatus(422);

    expect(rdEstado($this)[0])->toBe(PaymentDiscrepancy::STATUS_OPEN);
});

test('una discrepancia inexistente responde 4xx del envelope y no 500', function () {
    $res = $this->isoCall($this->isoHeaders($this->platform, $this->a), 'POST', '/admin/billing/discrepancies/999999/resolve', ['note' => 'x']);

    expect($res->status())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
    $res->assertJsonStructure(['code', 'request_id']);
});

test('resolver dos veces conserva la primera resolución (idempotente)', function () {
    $headers = $this->isoHeaders($this->platform, $this->a);
    $this->isoCall($headers, 'POST', $this->uri, ['note' => 'primera'])->assertOk();
    $this->isoCall($headers, 'POST', $this->uri, ['note' => 'segunda'])->assertOk();

    expect(rdEstado($this)[2])->toBe('primera');
});
