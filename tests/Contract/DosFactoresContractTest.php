<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\ActsWithHeaders;

/*
 * Contrato del 2FA TOTP (docs/sessions-and-2fa.md): cada respuesta se valida contra docs/openapi.json
 * con `assertMatchesOpenApi()`. Ver docs/api-contract.md.
 */

uses(RefreshDatabase::class, ActsWithHeaders::class);

beforeEach(function () {
    // El límite adaptativo de `auth/*` no es lo que se prueba aquí.
    config(['rate-limiting.limits.auth.max_attempts' => 1000]);
});

const SECRETO_CONTRATO_2FA = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

function totpContrato(string $secreto, int $ventanas = 0): string
{
    $g = app(Google2FA::class);

    return $g->oathTotp($secreto, $g->getTimestamp() + $ventanas);
}

function usuarioCon2faContrato(): User
{
    $user = User::factory()->create();
    $user->forceFill([
        'app_authentication_secret' => SECRETO_CONTRATO_2FA,
        'app_authentication_recovery_codes' => [Hash::make('recup-0001-aaaa')],
    ])->save();

    return $user;
}

function bearer2faContrato(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}

test('GET /user/2fa cumple el contrato y sin token da 401 con code', function () {
    $user = User::factory()->create();

    $ok = $this->asHeaders(bearer2faContrato($user))->getJson('/user/2fa')->assertOk();
    $this->assertMatchesOpenApi($ok);

    $error = $this->asHeaders([])->getJson('/user/2fa')->assertUnauthorized();
    $this->assertMatchesOpenApi($error);
    expect($error->json('code'))->toBeString();
});

test('POST /user/2fa/setup cumple el contrato y sin token da 401 con code', function () {
    $this->assertMatchesOpenApi(
        $this->asHeaders(bearer2faContrato(User::factory()->create()))->postJson('/user/2fa/setup')->assertOk()
    );

    $error = $this->asHeaders([])->postJson('/user/2fa/setup')->assertUnauthorized();
    $this->assertMatchesOpenApi($error);
    expect($error->json('code'))->toBeString();
});

test('POST /user/2fa/confirm cumple el contrato con código válido y con código inválido', function () {
    $user = User::factory()->create();
    $headers = bearer2faContrato($user);

    $setup = $this->withHeaders($headers)->postJson('/user/2fa/setup')->assertOk();
    $secreto = $setup->json('data.secret');

    $malo = $this->withHeaders($headers)->postJson('/user/2fa/confirm', ['code' => '000000']);
    $this->assertMatchesOpenApi($malo);
    expect($malo->status())->toBe(401)->and($malo->json('code'))->toBeString();

    $this->assertMatchesOpenApi(
        $this->withHeaders($headers)->postJson('/user/2fa/confirm', ['code' => totpContrato($secreto)])->assertOk()
    );
});

test('POST /user/2fa/recovery-codes cumple el contrato y rechaza credenciales malas', function () {
    $user = usuarioCon2faContrato();
    $headers = bearer2faContrato($user);

    $malo = $this->withHeaders($headers)->postJson('/user/2fa/recovery-codes', ['password' => 'mala', 'code' => '000000']);
    $this->assertMatchesOpenApi($malo);
    expect($malo->status())->toBe(401)->and($malo->json('code'))->toBeString();

    $this->assertMatchesOpenApi(
        $this->withHeaders($headers)->postJson('/user/2fa/recovery-codes', ['password' => 'password', 'code' => 'recup-0001-aaaa'])->assertOk()
    );
});

test('DELETE /user/2fa cumple el contrato y exige contraseña y código válidos', function () {
    $user = usuarioCon2faContrato();
    $headers = bearer2faContrato($user);

    $malo = $this->withHeaders($headers)->deleteJson('/user/2fa', ['password' => 'mala', 'code' => '000000']);
    $this->assertMatchesOpenApi($malo);
    expect($malo->status())->toBe(401);

    $this->assertMatchesOpenApi(
        $this->withHeaders($headers)->deleteJson('/user/2fa', ['password' => 'password', 'code' => totpContrato(SECRETO_CONTRATO_2FA)])->assertOk()
    );
});

test('POST /auth/2fa/verify cumple el contrato con código válido y con desafío inventado', function () {
    $user = usuarioCon2faContrato();
    $challenge = $this->postJson('/auth/login', ['login' => $user->email, 'password' => 'password'])->assertOk()->json('data.challenge_token');

    $this->assertMatchesOpenApi(
        $this->postJson('/auth/2fa/verify', ['challenge_token' => $challenge, 'code' => totpContrato(SECRETO_CONTRATO_2FA)])->assertOk()
    );

    $invalido = $this->postJson('/auth/2fa/verify', []);
    $this->assertMatchesOpenApi($invalido);
    expect($invalido->status())->toBe(422);
});

test('POST /auth/2fa/verify con desafío inventado cumple el contrato de error 401', function () {
    $malo = $this->postJson('/auth/2fa/verify', ['challenge_token' => str_repeat('a', 64), 'code' => '123456']);
    $this->assertMatchesOpenApi($malo);
    expect($malo->status())->toBe(401)->and($malo->json('code'))->toBeString();
});

test('POST /user/2fa/setup con 2FA ya activo cumple el contrato de error 422', function () {
    $error = $this->asHeaders(bearer2faContrato(usuarioCon2faContrato()))->postJson('/user/2fa/setup')->assertUnprocessable();
    $this->assertMatchesOpenApi($error);
    expect($error->json('code'))->toBeString();
});
