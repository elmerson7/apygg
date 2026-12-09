<?php

namespace App\Http\Requests\Files;

use App\Helpers\Cfg;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rules\File;

/**
 * StoreFileRequest
 *
 * Form Request para validación de upload de archivos.
 */
class StoreFileRequest extends BaseFormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Cualquier usuario autenticado puede subir archivos
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxSize = Cfg::int('files.max_sizes.default', 10 * 1024 * 1024); // 10MB por defecto
        $rawCategory = $this->input('category', 'default');
        // Una categoría que no es texto la rechaza la regla `string` más abajo.
        $category = is_string($rawCategory) ? $rawCategory : 'default';

        // Obtener límite según categoría
        /** @var array<string, int> $maxSizes */
        $maxSizes = config('files.max_sizes');
        if ($category !== 'default' && isset($maxSizes[$category])) {
            $maxSize = $maxSizes[$category];
        }

        // Obtener tipos MIME permitidos según categoría
        $allowedMimes = $this->getAllowedMimesForCategory($category);

        /** @var array<string, mixed> $storagePaths */
        $storagePaths = config('files.storage_paths', []);

        return [
            'file' => [
                'required',
                'file',
                File::types($allowedMimes)
                    ->max($maxSize / 1024), // Laravel File rule espera KB
            ],
            'category' => [
                'sometimes',
                'string',
                'in:'.implode(',', array_keys($storagePaths)),
            ],
            'description' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
            ],
            'is_public' => [
                'sometimes',
                'boolean',
            ],
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'file.required' => 'El archivo es requerido.',
            'file.file' => 'El campo debe ser un archivo válido.',
            'file.max' => 'El archivo excede el tamaño máximo permitido.',
            'category.in' => 'La categoría seleccionada no es válida.',
            'description.max' => 'La descripción no puede exceder 1000 caracteres.',
        ];
    }

    /**
     * Obtener tipos MIME permitidos según categoría
     *
     * @return list<string>
     */
    protected function getAllowedMimesForCategory(string $category): array
    {
        // Si la categoría tiene tipos específicos, usarlos
        /** @var array<string, mixed> $allowedMimes */
        $allowedMimes = config('files.allowed_mimes');
        if ($category !== 'default' && isset($allowedMimes[$category])) {
            return array_values(array_filter((array) config("files.allowed_mimes.{$category}"), is_string(...)));
        }

        // Si no, determinar por tipo de archivo común
        // Por defecto, permitir imágenes y documentos comunes
        return array_values(array_filter(array_merge(
            (array) config('files.allowed_mimes.image', []),
            (array) config('files.allowed_mimes.document', [])
        ), is_string(...)));
    }
}
