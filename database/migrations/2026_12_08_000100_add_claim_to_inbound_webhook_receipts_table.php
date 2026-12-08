<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reclamo exclusivo de los recibos de webhook entrantes (docs/integrations.md §7): `claim_token` identifica al
 * worker que lo tiene y `claimed_at` cuándo empezó (el arrendamiento caduca pasado `lease_seconds`). Ambas
 * nullable y sin default: los recibos existentes quedan sin reclamo, que es como estaban. `status` admite ahora
 * también `processing` (es un string, sin cambio de esquema).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbound_webhook_receipts', function (Blueprint $table) {
            $table->string('claim_token', 36)->nullable();
            $table->timestamp('claimed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inbound_webhook_receipts', function (Blueprint $table) {
            $table->dropColumn(['claim_token', 'claimed_at']);
        });
    }
};
