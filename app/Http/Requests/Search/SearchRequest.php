<?php

namespace App\Http\Requests\Search;

use App\Http\Requests\BaseFormRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * SearchRequest
 *
 * Form Request para validación de búsqueda global.
 * Valida parámetros de búsqueda, modelos y filtros.
 */
class SearchRequest extends BaseFormRequest
{
    /**
     * Modelos disponibles para búsqueda
     *
     * @var array<string, class-string<Model>>
     */
    protected array $availableModels = [
        'users' => User::class,
    ];

    /**
     * Permiso requerido para buscar en cada modelo. Un modelo sin entrada aquí
     * no se puede buscar: añadirlo exige decidir antes quién lo ve.
     *
     * @var array<string, string>
     */
    protected array $requiredPermissions = [
        'users' => 'users.read',
    ];

    /**
     * Filtros permitidos por modelo (lista blanca). Nunca campos personales
     * (identity_document, email) ni de privilegios (is_admin, roles, role_ids):
     * servirían de oráculo para averiguar datos de otras personas.
     *
     * @var array<string, list<string>>
     */
    protected array $allowedFilters = [
        'users' => ['email_verified_at', 'timezone', 'created_at'],
    ];

    /**
     * Quien busca debe tener el permiso de lectura de cada modelo consultado.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        foreach (array_keys($this->getModelsToSearch()) as $modelKey) {
            $permission = $this->requiredPermissions[$modelKey] ?? null;

            if ($permission === null || ! $user->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:255'],
            'models' => ['sometimes', 'nullable', 'array'],
            'models.*' => [
                'required',
                'string',
                Rule::in(array_keys($this->availableModels)),
            ],
            'filters' => ['sometimes', 'nullable', 'array'],
            'filters.*' => [
                'sometimes',
                'array',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $modelKey = substr($attribute, strlen('filters.'));
                    $allowed = $this->allowedFilters[$modelKey] ?? [];

                    foreach (array_keys((array) $value) as $field) {
                        if (! in_array($field, $allowed, true)) {
                            $fail("El filtro '{$field}' no está permitido para {$modelKey}");
                        }
                    }
                },
            ],
            // Valores simples y sin comillas ni barras: el filtro de Meilisearch no las escapa
            'filters.*.*' => ['nullable', 'string', 'max:100', 'not_regex:/["\\\\]/'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, mixed>
     */
    protected function getCustomMessages(): array
    {
        return [
            'q.required' => 'El término de búsqueda es requerido',
            'q.string' => 'El término de búsqueda debe ser texto',
            'q.min' => 'El término de búsqueda debe tener al menos 2 caracteres',
            'q.max' => 'El término de búsqueda no puede exceder 255 caracteres',
            'models.array' => 'Los modelos deben ser un array',
            'models.*.required' => 'Cada modelo es requerido',
            'models.*.string' => 'Cada modelo debe ser texto',
            'models.*.in' => 'Uno o más modelos no son válidos',
            'filters.array' => 'Los filtros deben ser un array',
            'per_page.integer' => 'El número de resultados por página debe ser un número',
            'per_page.min' => 'El número de resultados por página debe ser al menos 1',
            'per_page.max' => 'El número de resultados por página no puede exceder 100',
            'page.integer' => 'El número de página debe ser un número',
            'page.min' => 'El número de página debe ser al menos 1',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, mixed>
     */
    protected function getCustomAttributes(): array
    {
        return [
            'q' => 'término de búsqueda',
            'models' => 'modelos',
            'models.*' => 'modelo',
            'filters' => 'filtros',
            'per_page' => 'resultados por página',
            'page' => 'página',
        ];
    }

    /**
     * Obtener modelos disponibles
     *
     * @return array<string, mixed>
     */
    public function getAvailableModels(): array
    {
        return $this->availableModels;
    }

    /**
     * Obtener modelos a buscar (o todos si no se especifican)
     *
     * @return array<string, class-string<Model>>
     */
    public function getModelsToSearch(): array
    {
        $requestedModels = $this->input('models', []);

        if (empty($requestedModels) || ! is_array($requestedModels)) {
            return $this->availableModels;
        }

        $models = [];
        foreach ($requestedModels as $modelKey) {
            if (is_string($modelKey) && isset($this->availableModels[$modelKey])) {
                $models[$modelKey] = $this->availableModels[$modelKey];
            }
        }

        return $models;
    }
}
