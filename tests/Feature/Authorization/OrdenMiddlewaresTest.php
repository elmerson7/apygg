<?php

use App\Http\Middleware\CheckFeatureFlag;
use App\Http\Middleware\EnsureTenancyEnabled;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

test('la prioridad de middlewares resuelve empresa y feature antes del permiso, y el permiso antes del binding', function () {
    /** @var Illuminate\Foundation\Http\Kernel $kernel */
    $kernel = app(Kernel::class);
    $orden = array_flip($kernel->getMiddlewarePriority());

    expect($orden[EnsureTenancyEnabled::class])->toBeLessThan($orden[ResolveTenant::class])
        ->and($orden[ResolveTenant::class])->toBeLessThan($orden[CheckFeatureFlag::class])
        ->and($orden[CheckFeatureFlag::class])->toBeLessThan($orden[PermissionMiddleware::class]);

    foreach ([PermissionMiddleware::class, RoleMiddleware::class, RoleOrPermissionMiddleware::class] as $spatie) {
        expect($orden[$spatie])->toBeLessThan($orden[SubstituteBindings::class]);
    }
});
