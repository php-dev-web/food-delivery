<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Encryption\DecryptException;

return new class extends Migration
{
    private const SECRET_COLUMNS = [
        'tenants' => ['iiko_api_key'],
        'tenant_subscriptions' => ['auto_renew_payment_method_id'],
        'billing_payments' => ['provider_payment_method_id'],
    ];

    public function up(): void
    {
        $this->transformSecrets(encrypt: true);
    }

    public function down(): void
    {
        $this->transformSecrets(encrypt: false);
    }

    private function transformSecrets(bool $encrypt): void
    {
        foreach (self::SECRET_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::table($table)
                    ->whereNotNull($column)
                    ->orderBy('id')
                    ->chunkById(100, function ($rows) use ($table, $column, $encrypt): void {
                        foreach ($rows as $row) {
                            $value = (string) $row->{$column};
                            if ($value === '') {
                                continue;
                            }

                            if ($encrypt) {
                                try {
                                    Crypt::decryptString($value);
                                    continue;
                                } catch (DecryptException) {
                                    if ($this->looksLikeLaravelCiphertext($value)) {
                                        throw new RuntimeException("Could not decrypt {$table}.{$column}; verify APP_KEY before migrating.");
                                    }
                                }

                                DB::table($table)->where('id', $row->id)->update([$column => Crypt::encryptString($value)]);

                                continue;
                            }

                            try {
                                $plainText = Crypt::decryptString($value);
                            } catch (DecryptException) {
                                if ($this->looksLikeLaravelCiphertext($value)) {
                                    throw new RuntimeException("Could not decrypt {$table}.{$column}; verify APP_KEY before rolling back.");
                                }

                                continue;
                            }

                            DB::table($table)->where('id', $row->id)->update([$column => $plainText]);
                        }
                    });
            }
        }
    }

    private function looksLikeLaravelCiphertext(string $value): bool
    {
        $decoded = base64_decode($value, true);
        if (!is_string($decoded)) {
            return false;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload)
            && is_string($payload['iv'] ?? null)
            && is_string($payload['value'] ?? null)
            && is_string($payload['mac'] ?? null);
    }
};
