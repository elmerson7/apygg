<?php

namespace App\Http\Requests\Docs;

use App\Http\Requests\BaseFormRequest;

class SearchDocsRequest extends BaseFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:500'],
            'scope' => ['nullable', 'string', 'max:30'],
            'limit' => ['nullable', 'integer', 'between:1,20'],
        ];
    }
}
