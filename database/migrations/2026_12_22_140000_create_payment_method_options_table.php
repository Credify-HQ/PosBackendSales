<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A payment method can have options, such as the card machines or the bank accounts a
     * business takes money with. A payment remembers which one was used, if any.
     */
    public function up(): void
    {
        Schema::create('payment_method_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_method_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('payment_method_option_id')
                ->nullable()
                ->after('payment_method_id')
                ->constrained('payment_method_options')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_method_option_id');
        });

        Schema::dropIfExists('payment_method_options');
    }
};
