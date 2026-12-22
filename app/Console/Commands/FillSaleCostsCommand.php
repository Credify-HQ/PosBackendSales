<?php

namespace App\Console\Commands;

use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\InventoryTransaction;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\AnalyticsRollupService;
use App\Services\StockCostService;
use App\Support\SalesProfit;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gives past sales the cost of the stock they took, read from the stock movements saved with
 * them, and products with no cost price the cost of their last purchase. It only fills what is
 * empty: selling prices, payments, stock and costs already entered are never changed.
 */
class FillSaleCostsCommand extends Command
{
    protected $signature = 'sales:fill-costs
                            {--apply : Save the costs. Without it nothing is changed.}
                            {--business= : Only this business id}';

    protected $description = 'Fill in what the stock on past sales cost, so past profit is right (shows a preview unless --apply).';

    public function handle(StockCostService $stockCost, AnalyticsRollupService $rollups): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];

        $businesses = Business::query()
            ->when($this->option('business'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->get(['id', 'name']);

        foreach ($businesses as $business) {
            $before = $this->profit($business->id);
            $filled = 0;

            DB::beginTransaction();
            try {
                Sale::query()
                    ->where('business_id', $business->id)
                    ->where('status', 'completed')
                    ->whereHas('items', fn ($q) => $q->whereNull('cost_total'))
                    ->with('items')
                    // Oldest first, so a sale has its cost before its returns take it back off
                    ->chunkById(200, function (Collection $sales) use ($stockCost, &$filled) {
                        foreach ($sales as $sale) {
                            $filled += $this->fillSale($sale, $stockCost);
                        }
                    });

                $products = $this->fillProductCosts($business->id);
                $after = $this->profit($business->id);
                $apply ? DB::commit() : DB::rollBack();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            if ($before['sales_count'] > 0 || $products > 0) {
                $rows[] = [
                    $business->name,
                    $before['sales_count'],
                    number_format($before['revenue'], 2),
                    number_format($before['profit'], 2),
                    number_format($after['profit'], 2),
                    $filled,
                    $products,
                    $after['items_without_cost'],
                ];
            }

            if ($apply && $filled > 0 && config('analytics.use_rollups')) {
                $first = Sale::where('business_id', $business->id)->where('status', 'completed')->min('sale_date');
                $rollups->rollupDateRange(Carbon::parse($first)->subDay(), now()->addDay(), $business->id);
            }
        }

        $this->table(
            ['Business', 'Sales', 'Revenue', 'Profit now', $apply ? 'Profit after' : 'Profit would be', 'Sale lines given a cost', 'Products given a cost', 'Products still without'],
            $rows
        );

        if ($apply) {
            SalesProfit::bumpCacheVersion();
            $this->info('Saved. Only empty costs were filled in.');
        } else {
            $this->info('Preview only, nothing was changed. Run it again with --apply to save.');
        }

        return self::SUCCESS;
    }

    private function fillSale(Sale $sale, StockCostService $stockCost): int
    {
        $filled = 0;
        $unitCosts = $this->unitCosts($sale, $stockCost);

        foreach ($sale->items->whereNull('cost_total') as $item) {
            $unitCost = (float) $item->quantity < 0
                ? $this->costWhenSold($item)
                : ($unitCosts[$item->product_id] ?? null);
            if ($unitCost === null) {
                continue;
            }

            DB::table('sale_items')->where('id', $item->id)->update([
                'cost_total' => round($unitCost * (float) $item->quantity, 2),
            ]);
            $filled++;
        }

        return $filled;
    }

    /**
     * Average unit cost of each product on the sale. Stock movements carry the sale's number and
     * not the line, so two lines of one product share their average.
     *
     * @return array<int, float>
     */
    private function unitCosts(Sale $sale, StockCostService $stockCost): array
    {
        return InventoryTransaction::query()
            ->where('business_id', $sale->business_id)
            ->where('branch_id', $sale->branch_id)
            ->where('reference_number', $sale->sale_number)
            ->where('type', InventoryTransaction::TYPE_SALE)
            ->get()
            ->groupBy('product_id')
            ->map(function (Collection $movements) use ($stockCost): ?float {
                $costs = $movements->map(fn (InventoryTransaction $movement) => $stockCost->costOf($movement));
                $quantity = abs((float) $movements->sum(fn ($movement) => (float) $movement->quantity));

                return $costs->contains(null) || $quantity <= 0 ? null : $costs->sum() / $quantity;
            })
            ->filter(fn (?float $cost) => $cost !== null)
            ->all();
    }

    /**
     * Branch products with no cost price anywhere take the cost of their last purchase, as new
     * purchases already do.
     */
    private function fillProductCosts(int $businessId): int
    {
        $filled = 0;
        BranchProduct::query()
            ->whereHas('branch', fn ($q) => $q->where('business_id', $businessId))
            ->whereHas('product', fn ($q) => $q->where('base_cost_price', '<=', 0))
            ->where(fn ($q) => $q->whereNull('cost_price')->orWhere('cost_price', '<=', 0))
            ->chunkById(200, function (Collection $branchProducts) use (&$filled) {
                foreach ($branchProducts as $branchProduct) {
                    $cost = ProductBatch::where('product_id', $branchProduct->product_id)
                        ->where('branch_id', $branchProduct->branch_id)
                        ->where('unit_cost', '>', 0)
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->value('unit_cost');
                    if ($cost !== null) {
                        DB::table('branch_products')->where('id', $branchProduct->id)->update(['cost_price' => $cost]);
                        $filled++;
                    }
                }
            });

        return $filled;
    }

    /** A returned item takes off what it cost on the sale it came back from. */
    private function costWhenSold(SaleItem $returned): ?float
    {
        $sold = SaleItem::find(($returned->metadata ?? [])['returned_sale_item_id'] ?? 0);

        return $sold?->cost_total === null || (float) $sold->quantity <= 0
            ? null
            : (float) $sold->cost_total / (float) $sold->quantity;
    }

    /**
     * @return array{sales_count: int, revenue: float, cost: float, profit: float, items_without_cost: int}
     */
    private function profit(int $businessId): array
    {
        return SalesProfit::total(fn ($sales) => $sales->where('sales.business_id', $businessId));
    }
}
