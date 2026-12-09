<?php

namespace App\Rules;

use App\Models\UserProfile;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Teléfono de perfil único entre los usuarios vivos (comparado sin espacios, paréntesis ni guiones).
 *
 * El teléfono del perfil es libre y no está verificado: sin esta regla, quien pone el de otra persona le quita el
 * acceso por SMS (el login por código solo acepta un teléfono que identifique a UNA persona). Los usuarios
 * borrados (soft delete) no cuentan: no pueden entrar, así que su número queda libre.
 *
 * Uso: `'phone' => ['nullable', new UniquePhone($this->user()?->id)]`.
 */
class UniquePhone implements ValidationRule
{
    public function __construct(private readonly int|string|null $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $normalized = preg_replace('/[\s().-]+/', '', trim($value)) ?? $value;

        $taken = UserProfile::query()
            ->whereRaw("regexp_replace(phone, '[\\s().-]+', '', 'g') = ?", [$normalized])
            ->whereHas('user') // excluye usuarios con soft delete
            ->when($this->ignoreUserId !== null, fn ($q) => $q->where('user_id', '!=', $this->ignoreUserId))
            ->exists();

        if ($taken) {
            $fail('El teléfono ya está en uso');
        }
    }
}
