<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tindakan "Lanjutan perawatan" Rp0 (15 Des 2026): kedatangan berikutnya dari tindakan yang sudah ditagih penuh,
 * tarif terkunci Rp0 di semua cabang, tanpa bagi hasil dokter dan tanpa fee asisten.
 * Hanya klinik yang sudah punya master tindakan; tidak menghapus data.
 */
return new class extends Migration
{
    private const CODE = 'LANJUT';

    public function up(): void
    {
        $clinicIds = DB::table('procedures')->distinct()->pluck('clinic_id');

        DB::transaction(function () use ($clinicIds) {
            $now = now();

            foreach ($clinicIds as $clinicId) {
                $values = [
                    'name' => 'Lanjutan perawatan', 'category' => 'Pemeriksaan', 'share_percent' => 0,
                    'assistant_fee_amount' => 0, 'price_locked' => true, 'allow_lower_price' => false,
                    'is_active' => true, 'updated_at' => $now,
                ];

                $id = DB::table('procedures')->where('clinic_id', $clinicId)->where('code', self::CODE)->value('id');
                if ($id) {
                    DB::table('procedures')->where('id', $id)->update($values);
                } else {
                    $id = DB::table('procedures')->insertGetId($values + [
                        'clinic_id' => $clinicId, 'code' => self::CODE, 'created_at' => $now,
                    ]);
                }

                foreach (DB::table('branches')->where('clinic_id', $clinicId)->pluck('id') as $branchId) {
                    $key = ['procedure_id' => $id, 'branch_id' => $branchId];
                    $price = ['price' => 0, 'max_price' => null, 'updated_at' => $now];
                    DB::table('procedure_prices')->where($key)->exists()
                        ? DB::table('procedure_prices')->where($key)->update($price)
                        : DB::table('procedure_prices')->insert($key + $price + ['created_at' => $now]);
                }
            }
        });
    }

    /** Tidak dibalik otomatis (tindakan bisa dinonaktifkan lewat Master data › Tindakan & tarif). */
    public function down(): void {}
};
