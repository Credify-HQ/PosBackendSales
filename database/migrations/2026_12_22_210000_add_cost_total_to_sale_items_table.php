<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the stock sold on a line cost, saved when the stock leaves. Null when the cost is not
     * known, and on every line sold before this column existed (see `sales:fill-costs`).
     */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('cost_total', 15, 2)->nullable()->after('total');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('cost_total');
        });
    }
};
