<?php

namespace App\Traits;

use App\Helpers\Cfg;
use Illuminate\Validation\Rule;

/**
 * Reglas del documento de identidad de un usuario: opcional, único si viene y, solo si el
 * proyecto lo configura (`users.identity_document.regex`), con formato propio. Sin formato de país
 * por defecto.
 */
trait ValidatesIdentityDocument
{
    /**
     * @return list<mixed>
     */
    protected function identityDocumentRules(int|string|null $ignoreUserId = null): array
    {
        $rules = ['sometimes', 'nullable', 'string', 'max:'.Cfg::int('users.identity_document.max', 50)];

        $regex = Cfg::string('users.identity_document.regex', '');

        if ($regex !== '') {
            $rules[] = 'regex:'.$regex;
        }

        $rules[] = $ignoreUserId === null
            ? Rule::unique('users', 'identity_document')
            : Rule::unique('users', 'identity_document')->ignore($ignoreUserId);

        return $rules;
    }
}
