<?php

namespace App\Services\ShiftTransfer;

/**
 * What a split or a move does, worked out by running the real operation
 * inside a transaction that is then rolled back, so the preview and the
 * execution cannot disagree.
 *
 * Each side is the figures of one shift (see {@see ShiftFigures}); «source» is
 * the original shift and «target» the new shift (split) or the receiving
 * shift (move). «before.target» is null for a split.
 */
final readonly class TransferPreview
{
    /**
     * @param  array{source: array<string, mixed>, target: array<string, mixed>|null}  $before
     * @param  array{source: array<string, mixed>, target: array<string, mixed>}  $after
     * @param  list<string>  $warnings
     * @param  list<array{order_id: int, from: int, to: int}>  $renumbered
     * @param  array<string, int>  $moved  rows moved, by table
     * @param  array<string, mixed>  $stock  what happened to the stock day: status (split, moved, skipped, none), the dates, the re-dated movements and documents per side
     */
    public function __construct(
        public string $kind,
        public array $before,
        public array $after,
        public array $warnings,
        public array $renumbered,
        public array $moved,
        public array $stock = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'before' => $this->before,
            'after' => $this->after,
            'warnings' => $this->warnings,
            'renumbered' => $this->renumbered,
            'moved' => $this->moved,
            'stock' => $this->stock,
        ];
    }
}
