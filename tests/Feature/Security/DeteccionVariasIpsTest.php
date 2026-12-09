<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

test('varias denegaciones desde la misma IP cuentan una sola IP para el usuario', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    foreach (range(1, 5) as $i) {
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/users')->assertForbidden();
    }

    $ips = Cache::get("security:user_ips:{$user->id}", []);

    expect($ips)->toHaveCount(1)->and($ips[0]['ip'])->toBe('127.0.0.1');
});

test('denegaciones desde IPs distintas se acumulan para el usuario', function () {
    $user = User::factory()->create();
    $token = JWTAuth::fromUser($user);

    foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/users')->assertForbidden();
    }

    expect(Cache::get("security:user_ips:{$user->id}", []))->toHaveCount(2);
});
