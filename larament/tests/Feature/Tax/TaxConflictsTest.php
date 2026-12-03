<?php

use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Services\Tax\TaxRuleResolver;

beforeEach(function () {
    $this->catA = Category::factory()->create(['name' => 'معجنات']);
    $this->catB = Category::factory()->create(['name' => 'مشروبات']);
    $this->childA = Category::factory()->create(['name' => 'كرواسون', 'parent_id' => $this->catA->id]);
    $this->dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $this->takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();
    $this->resolver = app(TaxRuleResolver::class);
});

it('reports a conflict when two active rules share a category and order type', function () {
    $conflicts = $this->resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id, $this->catB->id], 'order_types' => [$this->dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id, $this->takeaway->id]],
    ]);

    expect($conflicts)->toBe([
        ['category' => 'معجنات', 'order_type' => $this->dineIn->label],
    ]);
});

it('reports a conflict when two active rules both target all categories for the same order type', function () {
    $conflicts = $this->resolver->conflicts([
        ['is_active' => true, 'all_categories' => true, 'categories' => [], 'order_types' => [$this->takeaway->id]],
        ['is_active' => true, 'all_categories' => true, 'categories' => [], 'order_types' => [$this->takeaway->id]],
    ]);

    expect($conflicts)->toBe([
        ['category' => 'كل الفئات', 'order_type' => $this->takeaway->label],
    ]);
});

it('allows parent and child categories on the same order type without conflict', function () {
    $conflicts = $this->resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->childA->id], 'order_types' => [$this->dineIn->id]],
    ]);

    expect($conflicts)->toBe([]);
});

it('allows the same category across different order types and alongside an all-categories rule', function () {
    $conflicts = $this->resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->takeaway->id]],
        ['is_active' => true, 'all_categories' => true, 'categories' => [], 'order_types' => [$this->dineIn->id]],
    ]);

    expect($conflicts)->toBe([]);
});

it('ignores inactive rules when checking for conflicts', function () {
    $conflicts = $this->resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id]],
        ['is_active' => false, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id]],
    ]);

    expect($conflicts)->toBe([]);
});

it('normalizes order type codes and deduplicates repeated conflict pairs', function () {
    $conflicts = $this->resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => ['dine_in']],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$this->catA->id], 'order_types' => [$this->dineIn->id]],
    ]);

    expect($conflicts)->toBe([
        ['category' => 'معجنات', 'order_type' => $this->dineIn->label],
    ]);
});
