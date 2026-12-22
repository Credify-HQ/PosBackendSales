<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the stock on hand is worth. A unit is valued at the average cost of the batches still in
 * stock, else at the cost price typed on the product (branch, then base).
 *
 * The constants work on a branch_products query that joins products and went through
 * withBatchCosts().
 */
final class StockValue
{
    public const UNIT_COST = 'COALESCE(batch_costs.unit_cost, NULLIF(branch_products.cost_price, 0), products.base_cost_price, 0)';

    public const UNIT_PRICE = 'COALESCE(branch_products.selling_price, products.base_selling_price, 0)';

    public static function withBatchCosts(Builder $branchProducts): Builder
    {
        $batchCosts = DB::table('product_batches')
            ->whereNull('deleted_at')
            ->where('current_quantity', '>', 0)
            ->where('unit_cost', '>', 0)
            ->groupBy('branch_id', 'product_id')
            ->selectRaw('branch_id, product_id, SUM(current_quantity * unit_cost * 1.0) / SUM(current_quantity) as unit_cost');

        return $branchProducts->leftJoinSub($batchCosts, 'batch_costs', function ($join) {
            $join->on('batch_costs.branch_id', '=', 'branch_products.branch_id')
                ->on('batch_costs.product_id', '=', 'branch_products.product_id');
        });
    }
}
