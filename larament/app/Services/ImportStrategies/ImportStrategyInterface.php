<?php

namespace App\Services\ImportStrategies;

use Illuminate\Http\UploadedFile;

interface ImportStrategyInterface
{
    /**
     * Unique identifier key for this strategy.
     */
    public function getKey(): string;

    /**
     * User-facing label in Arabic.
     */
    public function getLabel(): string;

    /**
     * User-facing description of what this import strategy handles.
     */
    public function getDescription(): string;

    /**
     * Check whether this strategy can handle the given file automatically.
     */
    public function supports(UploadedFile|string $file): bool;

    /**
     * Analyze file structure and return metadata for UI preview.
     *
     * @return array<string, mixed>
     */
    public function analyzeStructure(UploadedFile|string $file): array;

    /**
     * Execute the import process.
     *
     * @return array<string, mixed>
     */
    public function import(UploadedFile|string $file): array;
}
