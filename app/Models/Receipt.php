<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Receipt extends Model
{
    protected $fillable = ['invoice_id', 'branch_id', 'number', 'code', 'printed_at', 'voided_at', 'void_reason'];

    protected function casts(): array
    {
        return [
            'printed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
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

    /**
     * Link wa.me ke nomor pasien yang tercatat berisi pesan kwitansi (file PDF dilampirkan manual oleh admin).
     * Nomor 08xx → 628xx. Tanpa nomor valid → wa.me tanpa tujuan (kontak dipilih sendiri).
     */
    public function whatsappUrl(): string
    {
        $invoice = $this->invoice;
        $patient = $invoice?->payerPatient();
        $digits = preg_replace('/\D/', '', (string) $patient?->phone);
        $number = strlen($digits) < 9 ? '' : (str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits);

        $total = $invoice && ! \App\Support\Format::masked() ? ' sebesar '.\App\Support\Format::rupiah($invoice->total) : '';
        $text = 'Halo '.($invoice?->payerName() ?? 'Bapak/Ibu').', terima kasih telah berkunjung ke Egao Dental Care '
            .$this->branch?->shortName().". Berikut kwitansi pembayaran {$this->code}{$total}. Semoga lekas sehat.";

        return 'https://wa.me/'.$number.'?text='.rawurlencode($text);
    }

    public function hasPatientWhatsapp(): bool
    {
        return strlen(preg_replace('/\D/', '', (string) $this->invoice?->payerPatient()?->phone)) >= 9;
    }
}
