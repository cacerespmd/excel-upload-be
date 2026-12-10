<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;

class ExcelDataImport implements ToCollection
{
    public array $data = [];

    public function collection(Collection $collection): void
    {
        $this->data = $collection->toArray();
    }
}
