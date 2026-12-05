<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Cifra en reposo `webhooks.secret` y `old_secret` (revisión de seguridad de diciembre): pasan a `text` y se
 * guardan con el cast `encrypted` (APP_KEY). Reescribe filas: con muchas, ejecútala en ventana de mantenimiento.
 * Es idempotente (una fila ya cifrada se deja igual). Despliega migración y código juntos (docs/upgrading.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE webhooks ALTER COLUMN secret TYPE text, ALTER COLUMN old_secret TYPE text');

        DB::table('webhooks')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $update = [];
                foreach (['secret', 'old_secret'] as $column) {
                    if ($row->{$column} !== null && $row->{$column} !== '' && ! $this->isEncrypted($row->{$column})) {
                        $update[$column] = Crypt::encryptString($row->{$column});
                    }
                }
                if ($update !== []) {
                    DB::table('webhooks')->where('id', $row->id)->update($update);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('webhooks')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $update = [];
                foreach (['secret', 'old_secret'] as $column) {
                    if ($row->{$column} !== null && $this->isEncrypted($row->{$column})) {
                        $update[$column] = Crypt::decryptString($row->{$column});
                    }
                }
                if ($update !== []) {
                    DB::table('webhooks')->where('id', $row->id)->update($update);
                }
            }
        });
        DB::statement('ALTER TABLE webhooks ALTER COLUMN secret TYPE varchar(255), ALTER COLUMN old_secret TYPE varchar(255)');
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
