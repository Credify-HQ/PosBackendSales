<?php

namespace Database\Seeders;

use App\Models\Business;
use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    /**
     * Give every business without payment methods the default ones.
     *
     * A business that already has any payment method, active or not, is left as it is,
     * so this is safe to run more than once.
     *
     * Usage:
     *   php artisan db:seed --class=PaymentMethodSeeder
     */
    public function run(): void
    {
        foreach (Business::query()->orderBy('id')->get() as $business) {
            $added = PaymentMethod::ensureDefaultsForBusiness($business->id);

            $this->command?->info($added
                ? "{$business->name}: added Cash, Credit/Debit Card, Bank Transfer and Mobile Money."
                : "{$business->name}: already has payment methods, left as is.");
        }
    }
}
