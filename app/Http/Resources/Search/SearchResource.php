<?php

namespace App\Http\Resources\Search;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * SearchResource
 *
 * Resource para transformar resultados de búsqueda global.
 * Agrupa resultados por tipo de modelo y transforma cada resultado.
 */
class SearchResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array{query?: string, total_results?: int, results?: array<string, mixed>, meta?: array<string, mixed>} $payload */
        $payload = $this->resource;

        return [
            'query' => $payload['query'] ?? '',
            'total_results' => $payload['total_results'] ?? 0,
            'results' => $payload['results'] ?? [],
            'meta' => $payload['meta'] ?? [],
        ];
    }

    /**
     * Crear resource desde resultados de búsqueda
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $results
     */
    public static function fromSearchResults(
        string $query,
        array $results,
        array $meta = []
    ): self {
        $totalResults = 0;
        foreach ($results as $modelResults) {
            /** @var array{total?: int} $modelResults */
            $totalResults += $modelResults['total'] ?? 0;
        }

        return new self([
            'query' => $query,
            'total_results' => $totalResults,
            'results' => $results,
            'meta' => array_merge([
                'timestamp' => now()->toIso8601String(),
            ], $meta),
        ]);
    }
}
