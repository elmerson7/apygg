<?php

namespace App\Http\Resources\Auth;

use App\Helpers\Cfg;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuthResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{user: array{id: int, name: string, email: string, email_verified_at: string|null}, access_token: string, token_type: string, expires_in: int, refresh_token?: string}
     */
    public function toArray(Request $request): array
    {
        /** @var array{user: User, access_token: string, token_type?: string, expires_in?: int, refresh_token?: string} $payload */
        $payload = $this->resource;
        $user = $payload['user'];

        $data = [
            'user' => [
                /** @var int */
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            ],
            'access_token' => $payload['access_token'],
            'token_type' => $payload['token_type'] ?? 'bearer',
            /** @var int */
            'expires_in' => $payload['expires_in'] ?? Cfg::int('jwt.ttl') * 60,
        ];

        if (isset($payload['refresh_token'])) {
            $data['refresh_token'] = $payload['refresh_token'];
        }

        return $data;
    }
}
