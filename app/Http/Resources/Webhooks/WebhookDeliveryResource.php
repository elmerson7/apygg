<?php

namespace App\Http\Resources\Webhooks;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * WebhookDeliveryResource
 *
 * Resource para transformar modelos WebhookDelivery en respuestas API.
 *
 * @mixin WebhookDelivery
 */
class WebhookDeliveryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WebhookDelivery $delivery */
        $delivery = $this->resource;

        return [
            'id' => $delivery->id,
            'event_type' => $delivery->event_type,
            'status' => $delivery->status,
            'response_code' => $delivery->response_code,
            'response_body' => $delivery->response_body,
            'error_message' => $delivery->error_message,
            'attempts' => $delivery->attempts,
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'failed_at' => $delivery->failed_at?->toIso8601String(),
            'created_at' => $delivery->created_at->toIso8601String(),
            'updated_at' => $delivery->updated_at->toIso8601String(),

            // Payload (puede ser grande, incluir solo si se solicita)
            'payload' => $this->when(! empty($request->get('include_payload', false)), $delivery->payload),

            // Relaciones opcionales
            'webhook' => $this->whenLoaded('webhook', function () use ($delivery) {
                /** @var Webhook $webhook whenLoaded no ejecuta el cierre si la relación es null */
                $webhook = $delivery->webhook;

                return [
                    'id' => $webhook->id,
                    'name' => $webhook->name,
                    'url' => $webhook->url,
                ];
            }),
        ];
    }
}
