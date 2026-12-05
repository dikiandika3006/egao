<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    protected $fillable = ['branch_id', 'expense_category_id', 'created_by', 'date', 'amount', 'description', 'proof_path'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /**
     * Baris otomatis dari tombol "Catat ke pengeluaran" menu Gaji (keterangan "[GJI yyyy-mm] …"): diganti tiap
     * posting ulang, jadi tidak boleh diubah/dihapus manual. Baris manual di kategori gaji tetap bebas diubah.
     */
    public function isPayrollAuto(): bool
    {
        return (bool) $this->category?->is_system && str_starts_with((string) $this->description, '[GJI ');
    }
}
