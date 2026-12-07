<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tarif iuran naik mulai Oktober 2026: berpenghuni Rp 200.000.
     * Kosong & tersambung tetap tarif lama sampai diubah lewat menu Tagihan.
     * insertOrIgnore → tidak menimpa tarif yang sudah pernah diatur.
     */
    public function up(): void
    {
        $now = now();

        DB::table('settings')->insertOrIgnore([
            ['key' => 'tarif_berpenghuni', 'value' => '200000', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tarif_kosong',      'value' => '110000', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'tarif_tersambung',  'value' => '135000', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['tarif_berpenghuni', 'tarif_kosong', 'tarif_tersambung'])->delete();
    }
};
