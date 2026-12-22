<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A category can need the production date, the expiry date, both or neither.
     * Categories that needed both keep needing both.
     */
    public function up(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            $table->boolean('requires_production_date')->default(false)->after('requires_batch_dates');
            $table->boolean('requires_expiry_date')->default(false)->after('requires_production_date');
        });

        DB::table('product_categories')->where('requires_batch_dates', true)->update([
            'requires_production_date' => true,
            'requires_expiry_date' => true,
        ]);

        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropColumn('requires_batch_dates');
        });
    }

    /**
     * Going back, a category that needed only one date needs both, since that is all it could store
     */
    public function down(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            $table->boolean('requires_batch_dates')->default(false)->after('group_id');
        });

        DB::table('product_categories')
            ->where('requires_production_date', true)
            ->orWhere('requires_expiry_date', true)
            ->update(['requires_batch_dates' => true]);

        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropColumn(['requires_production_date', 'requires_expiry_date']);
        });
    }
};
