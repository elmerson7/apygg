<?php

namespace App\Helpers;

/**
 * Lectura tipada de `config()` (que devuelve `mixed`) para el análisis estático (nivel 9).
 *
 * Los valores de configuración escalares llegan a veces como cadena (`env()` sin cast): estos métodos
 * aplican el mismo cast que antes se escribía a mano (`(int) config(...)`), sin cambiar el comportamiento.
 * No se usa para valores que pueden ser arrays u objetos: ahí se anota `@var` junto a `config()`.
 */
final class Cfg
{
    public static function string(string $key, string $default = ''): string
    {
        /** @var scalar|null $value */
        $value = config($key, $default);

        return (string) $value;
    }

    public static function int(string $key, int $default = 0): int
    {
        /** @var scalar|null $value */
        $value = config($key, $default);

        return (int) $value;
    }

    public static function float(string $key, float|int $default = 0.0): float
    {
        /** @var scalar|null $value */
        $value = config($key, $default);

        return (float) $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        /** @var scalar|null $value */
        $value = config($key, $default);

        return (bool) $value;
    }
}
