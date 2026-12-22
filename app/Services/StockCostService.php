<?php

namespace App\Services;

use App\Models\BranchProduct;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SaleItem;
use App\Support\Quantity;
use Carbon\CarbonInterface;

/**
 * What stock cost, read from the inventory records: the batches it was taken from first, then the
 * last purchase of the product at the branch, then the cost price typed on the product.
 *
 * A cost of 0 means "not entered" everywhere in the app (purchases without a cost store 0), so it
 * is never taken as a real cost.
 */
class StockCostService
{
    /**
     * Save on a sale line what its stock cost, and put the same cost on its stock movement. Call
     * it after the batches are allocated. With no known cost the line is left empty, so reports
     * can point it out and pick up a cost entered later.
     */
    public function recordSale(SaleItem $item, InventoryTransaction $movement): void
    {
        $cost = $this->costOf($movement);
        if ($cost === null) {
            return;
        }

        $item->cost_total = round($cost, 2);
        $item->save();

        $movement->update([
            'unit_cost' => round($cost / abs((float) $movement->quantity), 2),
            'total_cost' => round($cost, 2),
        ]);
    }

    /**
     * Cost of the stock a movement took out, or null when nothing says what it cost.
     */
    public function costOf(InventoryTransaction $movement): ?float
    {
        $quantity = abs((float) $movement->quantity);
        if (! Quantity::isPositive($quantity)) {
            return null;
        }

        $cost = 0.0;
        $costed = 0.0;
        $taken = InventoryTransaction::query()
            ->where('related_transaction_id', $movement->id)
            ->where('type', 'batch_allocation')
            ->get(['quantity', 'unit_cost']);

        // Stock taken from one chosen batch has no allocation rows, only the batch itself
        if ($taken->isEmpty() && $movement->batch_id) {
            $batchCost = (float) ProductBatch::withTrashed()->whereKey($movement->batch_id)->value('unit_cost');
            if ($batchCost > 0) {
                return $quantity * $batchCost;
            }
        }

        foreach ($taken as $allocation) {
            if ((float) $allocation->unit_cost > 0) {
                $units = abs((float) $allocation->quantity);
                $cost += $units * (float) $allocation->unit_cost;
                $costed += $units;
            }
        }

        $rest = Quantity::normalize($quantity - $costed);
        if (! Quantity::isPositive($rest)) {
            return $cost;
        }

        $unitCost = $this->knownUnitCost(
            (int) $movement->product_id,
            (int) $movement->branch_id,
            $movement->created_at,
            (float) $movement->unit_cost
        );

        return $unitCost === null ? null : $cost + $rest * $unitCost;
    }

    /** Average unit cost of the stock a movement took out. */
    public function unitCostOf(InventoryTransaction $movement): ?float
    {
        $cost = $this->costOf($movement);

        return $cost === null ? null : round($cost / abs((float) $movement->quantity), 2);
    }

    /**
     * Best known cost of one unit at a branch: the last purchase up to $at, else $recorded (the
     * cost noted on the movement), else the first purchase after it, else the typed cost price.
     */
    public function knownUnitCost(int $productId, int $branchId, ?CarbonInterface $at = null, float $recorded = 0.0): ?float
    {
        $batches = ProductBatch::withTrashed()
            ->where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->where('unit_cost', '>', 0);

        $candidates = [
            fn () => (clone $batches)->when($at, fn ($q) => $q->where('created_at', '<=', $at))
                ->orderByDesc('created_at')->orderByDesc('id')->value('unit_cost'),
            fn () => $recorded,
            fn () => (clone $batches)->orderBy('created_at')->orderBy('id')->value('unit_cost'),
            fn () => BranchProduct::where('product_id', $productId)->where('branch_id', $branchId)->value('cost_price'),
            fn () => Product::withTrashed()->whereKey($productId)->value('base_cost_price'),
        ];

        foreach ($candidates as $candidate) {
            $cost = (float) $candidate();
            if ($cost > 0) {
                return $cost;
            }
        }

        return null;
    }
}
