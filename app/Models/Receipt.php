<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Receipt extends Model
{
    protected $fillable = ['invoice_id', 'branch_id', 'number', 'code', 'amount', 'is_final', 'printed_at', 'voided_at', 'void_reason'];

    protected function casts(): array
    {
        return [
            'printed_at' => 'datetime',
            'voided_at' => 'datetime',
            'is_final' => 'boolean',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** Pembayaran (bisa beberapa alat bayar) yang diterima dengan kwitansi ini. */
    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** Nominal yang dibayar dengan kwitansi ini; kwitansi lama (amount kosong) = total tagihan. */
    public function paidAmount(): int
    {
        return (int) ($this->amount ?? $this->invoice?->total ?? 0);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Nama file PDF kwitansi, mis. "Kwitansi-KW-BTU-0012.pdf". */
    public function fileName(): string
    {
        return 'Kwitansi-'.str_replace('/', '-', $this->code).'.pdf';
    }

    /** Lama link kwitansi untuk pasien berlaku. */
    public const SHARE_DAYS = 7;

    /** Link sementara (bertanda tangan) untuk membuka PDF kwitansi tanpa login. */
    public function sharedUrl(): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'kwitansi.bagikan', now()->addDays(self::SHARE_DAYS), ['receipt' => $this]
        );
    }

    /**
     * Link wa.me ke nomor pasien yang tercatat berisi pesan + link sementara kwitansi.
     * Nomor 08xx → 628xx. Tanpa nomor valid → wa.me tanpa tujuan (kontak dipilih sendiri).
     */
    public function whatsappUrl(): string
    {
        $invoice = $this->invoice;
        $digits = preg_replace('/\D/', '', (string) $invoice?->payerPatient()?->phone);
        $number = strlen($digits) < 9 ? '' : (str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits);

        $name = trim(preg_replace('/\s+/', ' ', (string) $invoice?->payerName())) ?: 'Bapak/Ibu';
        $total = $invoice && ! \App\Support\Format::masked() ? ' sebesar '.\App\Support\Format::rupiah($this->paidAmount()) : '';

        $text = "Halo, {$name}!\n\n"
            .'Berikut kwitansi pembayaran Anda di Egao Dental Care '.$this->branch?->shortName()
            ." dengan nomor {$this->code}{$total}.\n\n"
            ."Unduh kwitansi (berlaku ".self::SHARE_DAYS." hari):\n".$this->sharedUrl()."\n\n"
            .'Terima kasih, semoga sehat selalu.';

        return 'https://wa.me/'.$number.'?text='.rawurlencode($text);
    }

    public function hasPatientWhatsapp(): bool
    {
        return strlen(preg_replace('/\D/', '', (string) $this->invoice?->payerPatient()?->phone)) >= 9;
    }
}
