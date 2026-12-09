<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\Support\ActsWithHeaders;

uses(RefreshDatabase::class, ActsWithHeaders::class);

beforeEach(function () {
    Route::middleware(['api', 'auth.optional'])->get('/mw-test/quien', function (Request $request) {
        $user = $request->attributes->get('auth_user');

        return response()->json(['user_id' => $user?->getAuthIdentifier()]);
    });
});

test('con un token válido deja al usuario en el atributo auth_user', function () {
    $user = User::factory()->create();

    $this->asHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($user)])
        ->getJson('/mw-test/quien')->assertOk()->assertJsonPath('user_id', $user->id);
});

test('sin token continúa como anónimo y no responde 401', function () {
    $this->asHeaders([])->getJson('/mw-test/quien')->assertOk()->assertJsonPath('user_id', null);
});

test('con un token inválido continúa como anónimo y no responde 401', function () {
    $this->asHeaders(['Authorization' => 'Bearer esto.no.es-un-jwt'])
        ->getJson('/mw-test/quien')->assertOk()->assertJsonPath('user_id', null);
});

test('una petición anónima posterior no hereda al usuario de la anterior', function () {
    $user = User::factory()->create();

    $this->asHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($user)])
        ->getJson('/mw-test/quien')->assertJsonPath('user_id', $user->id);

    // Sin limpiar el guard (singleton), aquí volvería el usuario anterior.
    $this->flushHeaders()->getJson('/mw-test/quien')->assertJsonPath('user_id', null);
});

test('un token inválido tras una petición con un usuario válido no hereda al usuario cacheado en el guard', function () {
    $user = User::factory()->create();

    $this->asHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($user)])
        ->getJson('/mw-test/quien')->assertJsonPath('user_id', $user->id);

    // Sin limpiar el guard (singleton), el usuario cacheado sobreviviría al token inválido.
    $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer esto.no.es-un-jwt'])
        ->getJson('/mw-test/quien')->assertJsonPath('user_id', null);
});
