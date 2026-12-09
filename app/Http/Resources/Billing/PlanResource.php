<?php

namespace App\Http\Resources\Billing;

use App\Http\Resources\BaseResource;
use App\Models\Plan;
use App\Models\PlanPrice;
use Illuminate\Http\Request;

/**
 * Plan del catálogo con sus precios (importes enteros en unidad menor + moneda, docs/money.md).
 *
 * @mixin Plan
 */
class PlanResource extends BaseResource
{
    /**
     * @return array{code: string, name: string, description: string|null, trial_days: int, limits: object, prices: array<int, array{currency: string, interval: string, unit_amount_minor: int}>}
     */
    public function toArray(Request $request): array
    {
        /** @var Plan $plan */
        $plan = $this->resource;

        return [
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'trial_days' => $plan->trial_days,
            'limits' => $this->limits($plan),
            'prices' => $plan->prices->map(fn (PlanPrice $price) => [
                'currency' => $price->currency,
                'interval' => $price->interval->value,
                'unit_amount_minor' => $price->unit_amount->amountMinor,
            ])->values()->all(),
        ];
    }

    /**
     * Mapa límite -> valor (`null` = ilimitado). Sin límites sale `{}` y no `[]`.
     *
     * @return object objeto JSON: límite -> int|null
     */
    private function limits(Plan $plan): object
    {
        /** @var array<string, int|null> $limits */
        $limits = config("plans.plans.{$plan->code}.limits", []);

        return (object) $limits;
    }
}
