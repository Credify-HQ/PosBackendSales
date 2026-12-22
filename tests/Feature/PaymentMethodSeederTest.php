<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\PaymentMethod;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentMethodSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_adds_default_methods_once_to_a_business_without_any(): void
    {
        $business = Business::factory()->create();

        $this->seed(PaymentMethodSeeder::class);
        $this->seed(PaymentMethodSeeder::class);

        $methods = PaymentMethod::forBusiness($business->id)->active()->ordered()->get();

        $this->assertSame(['Cash', 'Credit/Debit Card', 'Bank Transfer', 'Mobile Money'], $methods->pluck('name')->all());
        $this->assertSame(['cash', 'card', 'bank_transfer', 'mobile_money'], $methods->pluck('type')->all());
    }

    public function test_leaves_a_business_with_its_own_methods_unchanged(): void
    {
        $business = Business::factory()->create();
        PaymentMethod::create([
            'business_id' => $business->id,
            'name' => 'Bank transfer',
            'type' => 'bank_transfer',
            'is_active' => false,
            'sort_order' => 5,
        ]);

        $this->seed(PaymentMethodSeeder::class);

        $methods = PaymentMethod::forBusiness($business->id)->get();

        $this->assertCount(1, $methods);
        $this->assertSame('Bank transfer', $methods->first()->name);
        $this->assertFalse($methods->first()->is_active);
    }
}
