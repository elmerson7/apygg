<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

test('una respuesta autenticada con token no se guarda en cachés compartidas', function () {
    $user = User::factory()->create();

    $res = $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($user)])->getJson('/user/profile');

    expect($res->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

test('una respuesta anónima no recibe no-store', function () {
    $res = $this->getJson('/health');

    expect($res->headers->get('Cache-Control'))->not->toContain('no-store');
});

test('las respuestas de /auth con tokens en el cuerpo no se guardan en cachés compartidas', function () {
    User::factory()->create(['email' => 'cache@example.com', 'password' => 'Secreto-2026!x']);

    $res = $this->postJson('/auth/login', ['login' => 'cache@example.com', 'password' => 'Secreto-2026!x']);

    $res->assertOk();
    expect($res->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

test('el JWT se acepta por la cabecera Authorization', function () {
    $token = JWTAuth::fromUser(User::factory()->create());

    $this->getJson('/auth/me', ['Authorization' => 'Bearer '.$token])->assertOk();
});

test('el JWT no se acepta por query string', function () {
    $token = JWTAuth::fromUser(User::factory()->create());

    $this->getJson('/auth/me?token='.$token)->assertUnauthorized();
});

test('el JWT no se acepta en el cuerpo de la petición', function () {
    $token = JWTAuth::fromUser(User::factory()->create());

    $this->postJson('/auth/logout', ['token' => $token])->assertUnauthorized();
});
