<?php

namespace App\Support\Security;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * Validación de arranque en producción: rechaza una configuración insegura de fábrica
 * (APP_DEBUG, claves por defecto, Sentry al 100 %). Ver docs/deploy.md («Validación de arranque»).
 *
 * Sin estado: recibe la config y devuelve los problemas (apto para Octane y para tests).
 */
final class ProductionConfigGuard
{
    /** Valores que nunca deben llegar a producción (compose.env.example, .env.example, Meilisearch). El slug del proyecto (`app.slug`) también cuenta como débil. */
    private const WEAK_VALUES = ['', 'secret', 'password', 'changeme', 'masterkey', 'redissecure2024!'];

    /** Comandos de construcción que corren sin el entorno real del servidor. */
    private const BUILD_COMMANDS = [
        'package:discover', 'config:cache', 'config:clear', 'route:cache', 'route:clear', 'view:cache',
        'view:clear', 'event:cache', 'optimize', 'optimize:clear', 'key:generate', 'vendor:publish',
        'storage:link', 'about', 'list', 'help', '--version', '-V', 'clear-compiled', 'filament:upgrade',
    ];

    /** Comando de consola que no es `artisan` (PHPStan, Pest...): herramienta de desarrollo o CI, no un proceso servido. */
    public const EXTERNAL_TOOL = 'external-tool';

    /**
     * @return list<string>
     */
    public static function problems(Repository $config): array
    {
        $problems = [];

        if ((bool) $config->get('app.debug')) {
            $problems[] = 'APP_DEBUG=true: expone trazas y configuración (pon APP_DEBUG=false)';
        }

        if (str_starts_with(self::string($config, 'jwt.algo', 'HS256'), 'HS') && self::isWeak($config, self::string($config, 'jwt.secret'), 32)) {
            $problems[] = 'JWT_SECRET vacío, por defecto o con menos de 32 caracteres';
        }

        $dbConnection = self::string($config, 'database.default');
        $dbPassword = self::string($config, "database.connections.{$dbConnection}.password", '');
        if ($dbConnection !== 'sqlite' && self::isWeak($config, $dbPassword)) {
            $problems[] = 'DB_PASSWORD vacía o por defecto';
        }

        $redisPassword = $config->get('database.redis.default.password');
        if (is_string($redisPassword) && $redisPassword !== '' && self::isWeak($config, $redisPassword)) {
            $problems[] = 'REDIS_PASSWORD por defecto (la de compose.env.example)';
        }

        if ($config->get('scout.driver') === 'meilisearch'
            && self::isWeak($config, self::string($config, 'scout.meilisearch.key'))) {
            $problems[] = 'MEILISEARCH_KEY vacía o por defecto (masterKey)';
        }

        // Reverb solo cuenta si está configurado (secreto no vacío): el de .env.example firma los canales privados.
        foreach ((array) $config->get('reverb.apps.apps', []) as $app) {
            /** @var scalar|null $appSecret */
            $appSecret = is_array($app) ? ($app['secret'] ?? '') : '';
            $secret = (string) $appSecret;
            if ($secret !== '' && self::isWeak($config, $secret, 16)) {
                $problems[] = 'REVERB_APP_SECRET por defecto (el de .env.example) o con menos de 16 caracteres';
                break;
            }
        }

        if (self::string($config, 'sentry.dsn') !== '') {
            foreach (['traces_sample_rate' => 'SENTRY_TRACES_SAMPLE_RATE', 'profiles_sample_rate' => 'SENTRY_PROFILES_SAMPLE_RATE'] as $key => $env) {
                /** @var scalar|null $rate */
                $rate = $config->get("sentry.{$key}");
                if ($rate !== null && (float) $rate >= 1.0) {
                    $problems[] = "{$env}=1.0 (100 %): baja la tasa (p. ej. 0.05) o déjala sin definir";
                }
            }
        }

        return $problems;
    }

    /**
     * Lanza si la config es insegura. Solo actúa en producción y si `app.production_guard` está activo.
     *
     * @throws RuntimeException
     */
    public static function assertSafe(Repository $config, string $environment, ?string $consoleCommand = null): void
    {
        if ($environment !== 'production' || ! $config->get('app.production_guard', true)) {
            return;
        }

        if ($consoleCommand !== null && ($consoleCommand === self::EXTERNAL_TOOL || in_array($consoleCommand, self::BUILD_COMMANDS, true))) {
            return;
        }

        $problems = self::problems($config);
        if ($problems !== []) {
            throw new RuntimeException(
                "Configuración insegura para producción:\n - ".implode("\n - ", $problems)
                ."\n(desactivar solo con PRODUCTION_GUARD=false; ver docs/deploy.md)"
            );
        }
    }

    /** Valor de config escalar (o null) leído como string. */
    private static function string(Repository $config, string $key, string $default = ''): string
    {
        /** @var scalar|null $value */
        $value = $config->get($key, $default);

        return (string) $value;
    }

    private static function isWeak(Repository $config, string $value, int $minLength = 1): bool
    {
        $slug = strtolower(self::string($config, 'app.slug', ''));
        // `<slug>-secret-seguro` es el REVERB_APP_SECRET de .env.example (make init lo renombra con el slug).
        $weak = [...self::WEAK_VALUES, $slug, $slug.'-secret-seguro'];

        return in_array(strtolower($value), $weak, true) || strlen($value) < $minLength;
    }
}
