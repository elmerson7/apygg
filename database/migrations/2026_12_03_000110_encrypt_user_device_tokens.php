<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cifra en reposo `user_devices.token` (revisión de seguridad de diciembre): pasa a `text` cifrado y la búsqueda y
 * la unicidad se mueven a `token_hash` (sha256 del token), porque un valor cifrado no se puede comparar.
 * Reescribe filas: con muchas, ejecútala en ventana de mantenimiento. Idempotente. Despliega migración y código
 * juntos (docs/upgrading.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->string('token_hash', 64)->nullable();
        });

        DB::statement('ALTER TABLE user_devices DROP CONSTRAINT IF EXISTS user_devices_token_unique');
        DB::statement('ALTER TABLE user_devices ALTER COLUMN token TYPE text');

        DB::table('user_devices')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $plain = $this->isEncrypted($row->token) ? Crypt::decryptString($row->token) : $row->token;
                DB::table('user_devices')->where('id', $row->id)->update([
                    'token_hash' => hash('sha256', $plain),
                    'token' => $this->isEncrypted($row->token) ? $row->token : Crypt::encryptString($plain),
                ]);
            }
        });

        // Todas las filas ya tienen hash (rellenado arriba, en esta misma migración): ahora sí es obligatoria y única.
        // migration-lint: ignore not-null-no-default -- backfill completo justo antes
        DB::statement('ALTER TABLE user_devices ALTER COLUMN token_hash SET NOT NULL');
        Schema::table('user_devices', function (Blueprint $table) {
            $table->unique('token_hash');
        });
    }

    public function down(): void
    {
        DB::table('user_devices')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                if ($this->isEncrypted($row->token)) {
                    DB::table('user_devices')->where('id', $row->id)->update(['token' => Crypt::decryptString($row->token)]);
                }
            }
        });

        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropColumn('token_hash');
        });
        DB::statement('ALTER TABLE user_devices ALTER COLUMN token TYPE varchar(512)');
        DB::statement('ALTER TABLE user_devices ADD CONSTRAINT user_devices_token_unique UNIQUE (token)');
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
