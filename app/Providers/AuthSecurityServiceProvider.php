<?php

namespace App\Providers;

use App\Auth\ApiJwtGuard;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use PHPOpenSourceSaver\JWTAuth\Http\Parser\AuthHeaders;
use PHPOpenSourceSaver\JWTAuth\Http\Parser\Parser;

/**
 * Guard JWT propio y política de contraseñas por defecto.
 */
class AuthSecurityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // El paquete acepta el JWT de la cabecera, de `?token=` y del cuerpo; las dos últimas filtran
        // credenciales en logs, historial y `Referer`. Solo se admite `Authorization: Bearer`.
        // (El `refresh_token` de /auth/refresh es un campo propio, no pasa por este parser.)
        $this->app->extend('tymon.jwt.parser', function (Parser $parser, $app) {
            $parser = new Parser($app['request'], [new AuthHeaders]);
            $app->refresh('request', $parser, 'setRequest');

            return $parser;
        });
    }

    public function boot(): void
    {
        // Sustituye el driver 'jwt' del paquete (que se registra antes que los
        // providers de la app) por uno que rechaza refresh tokens y sesiones
        // revocadas.
        $this->app->make('auth')->extend('jwt', function ($app, $name, array $config) {
            $guard = new ApiJwtGuard(
                $app['tymon.jwt'],
                $app['auth']->createUserProvider($config['provider']),
                $app['request'],
                $app['events']
            );

            /** @var int|null $ttl */
            $ttl = Arr::get($config, 'ttl', $app['config']->get('jwt.ttl'));
            $guard->setTTL($ttl);

            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });

        // Misma política en registro, cambio y reset de contraseña.
        Password::defaults(fn () => Password::min(8)->mixedCase()->numbers());
    }
}
