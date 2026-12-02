<?php

namespace App\Http\Controllers;

use App\Models\Receipt;
use App\Support\BranchContext;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Kwitansi A5 (FR-CTK-01 … 03). Hanya untuk cabang yang boleh diakses pengguna.
 */
class ReceiptPdfController extends Controller
{
    public function __invoke(Receipt $receipt, BranchContext $context)
    {
        abort_unless($context->options()->contains('id', $receipt->branch_id), 403);
        abort_if($context->id() && $context->id() !== $receipt->branch_id, 403);

        if (! $receipt->printed_at) {
            $receipt->update(['printed_at' => now()]);
        }

        return static::render($receipt, auth()->user()?->name);
    }

    /**
     * Link sementara untuk pasien (dikirim lewat WA). Keabsahan dicek middleware "signed" (bertanda tangan & belum kedaluwarsa);
     * kwitansi yang dibatalkan tidak bisa dibuka.
     */
    public function shared(Receipt $receipt)
    {
        abort_if($receipt->voided_at, 410, 'Kwitansi ini sudah dibatalkan.');

        $receipt->load('invoice.payments.receiver');

        return static::render($receipt, $receipt->invoice?->payments->last()?->receiver?->name);
    }

    private static function render(Receipt $receipt, ?string $printedBy)
    {
        $receipt->load(['branch.clinic', 'invoice.items', 'invoice.payments', 'invoice.visit.patient', 'invoice.visit.doctor', 'invoice.patient']);

        return Pdf::loadView('pdf.receipt', ['receipt' => $receipt, 'printedBy' => $printedBy])
            ->setPaper('a5', 'portrait')
            ->stream($receipt->fileName());
    }
}
