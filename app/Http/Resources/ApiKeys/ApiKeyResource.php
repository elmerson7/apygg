<?php

namespace App\Http\Resources\ApiKeys;

use App\Http\Resources\BaseResource;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * ApiKeyResource
 *
 * Resource para transformación de datos de API Key.
 * NUNCA incluye el campo 'key' (hash) en respuestas normales.
 * Solo se incluye la key completa en la respuesta de creación.
 *
 * @mixin ApiKey
 */
class ApiKeyResource extends BaseResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ApiKey $apiKey */
        $apiKey = $this->resource;

        return array_merge($this->getBaseFields(), [
            'name' => $apiKey->name,
            'scopes' => $apiKey->scopes ?? [],
            'last_used_at' => $this->formatDate($apiKey->last_used_at),
            'expires_at' => $this->formatDate($apiKey->expires_at),
            'is_active' => $apiKey->isActive(),
            'is_expired' => $apiKey->isExpired(),

            // Relación con usuario (solo si se carga)
            'user' => $this->whenLoaded('user', function () use ($apiKey) {
                /** @var User $user whenLoaded no ejecuta el cierre si la relación es null */
                $user = $apiKey->user;

                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ];
            }),

            // Timestamps
            'created_at' => $this->formatDate($apiKey->created_at),
            'updated_at' => $this->formatDate($apiKey->updated_at),
        ]);
    }
}
