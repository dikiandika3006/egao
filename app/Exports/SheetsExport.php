<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Ekspor beberapa lembar sekaligus (mis. laporan kunjungan: ringkasan, bulanan, umur, tindakan, ...). */
class SheetsExport implements Export, WithMultipleSheets
{
    /** @param  array<int,object>  $sheets */
    public function __construct(private array $sheets) {}

    public function sheets(): array
    {
        return $this->sheets;
    }
}
