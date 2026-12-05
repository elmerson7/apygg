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
