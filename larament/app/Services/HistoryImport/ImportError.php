<?php

namespace App\Services\HistoryImport;

final readonly class ImportError
{
    public function __construct(
        public string $sheet,
        public int $row,
        public string $column,
        public string $message,
    ) {}
}
