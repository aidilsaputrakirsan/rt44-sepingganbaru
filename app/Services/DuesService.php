<?php

namespace App\Services;

use App\Models\House;
use App\Models\Setting;

class DuesService
{
    /**
     * Tarif default (Pasal 5) bila belum pernah diatur di tabel settings.
     * Tarif aktif disimpan di settings dan diubah lewat menu Tagihan → Atur Nominal Massal.
     */
    public const DEFAULT_TARIF = [
        'berpenghuni' => 160000,
        'kosong'      => 110000,
        'tersambung'  => 135000, // per rumah, 2 rumah tersambung 1 meteran
    ];

    private static ?array $cache = null;

    /** Tarif aktif: ['berpenghuni' => int, 'kosong' => int, 'tersambung' => int] */
    public static function tarif(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $stored = Setting::whereIn('key', array_map(fn ($k) => "tarif_{$k}", array_keys(self::DEFAULT_TARIF)))
            ->pluck('value', 'key');

        $tarif = [];
        foreach (self::DEFAULT_TARIF as $kategori => $default) {
            $value = $stored->get("tarif_{$kategori}");
            $tarif[$kategori] = $value !== null ? (int) $value : $default;
        }

        return self::$cache = $tarif;
    }

    /** Simpan tarif baru (hanya kategori yang diisi). */
    public static function simpanTarif(array $tarif): void
    {
        foreach ($tarif as $kategori => $nominal) {
            if ($nominal === null || !array_key_exists($kategori, self::DEFAULT_TARIF)) {
                continue;
            }
            Setting::updateOrCreate(['key' => "tarif_{$kategori}"], ['value' => (string) (int) $nominal]);
        }
        self::$cache = null;
    }

    /**
     * Kategori tarif rumah menurut Pasal 5:
     * - 2 rumah tersambung, 1 meteran → 'tersambung'
     * - kosong → 'kosong'
     * - selain itu (termasuk tersambung 2 meteran) → 'berpenghuni'
     */
    public static function kategori(House $house): string
    {
        if ($house->is_connected && $house->owner_id) {
            $connectedHouses = House::where('owner_id', $house->owner_id)
                ->where('is_connected', true)
                ->get();

            if ($connectedHouses->count() >= 2 && $connectedHouses->sum('meteran_count') == 1) {
                return 'tersambung';
            }
        }

        return $house->status_huni === 'kosong' ? 'kosong' : 'berpenghuni';
    }

    /** Nominal tagihan bulanan sebuah rumah berdasarkan tarif aktif. */
    public static function calculate(House $house): int
    {
        return self::tarif()[self::kategori($house)];
    }
}
