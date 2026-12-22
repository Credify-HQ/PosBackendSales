<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Business;
use App\Models\Customer;
use App\Models\DeviceRegistration;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\SalesShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Options of a payment method, such as the card machines under Card. */
class PaymentMethodOptionsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private Product $product;

    private SalesShift $shift;

    private PaymentMethod $cash;

    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['create sales', 'manage sales', 'view sales', 'view all shifts', 'view user shift', 'sync data'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'api']);
        }

        $owner = User::factory()->create();
        $this->business = Business::factory()->create(['owner_id' => $owner->id]);
        $owner->businesses()->attach($this->business->id, ['is_active' => true]);
        setPermissionsTeamId($this->business->id);
        $owner->givePermissionTo('sync data');
        $this->branch = Branch::factory()->create(['business_id' => $this->business->id]);
        $this->product = Product::factory()->create(['business_id' => $this->business->id]);
        BranchProduct::create([
            'branch_id' => $this->branch->id,
            'product_id' => $this->product->id,
            'stock_quantity' => 100,
            'cost_price' => 500,
            'selling_price' => 1000,
        ]);
        $this->shift = SalesShift::create([
            'shift_number' => 'SHIFT-A',
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
            'user_id' => $owner->id,
            'start_time' => now(),
            'opening_balance' => 0,
            'status' => 'open',
        ]);
        $this->cash = PaymentMethod::factory()->cash()->create(['business_id' => $this->business->id]);
        $this->card = PaymentMethod::factory()->create(['business_id' => $this->business->id, 'name' => 'Card', 'type' => 'card']);
        $this->card->syncOptions([['name' => 'Moniepoint'], ['name' => 'OPay']]);

        Sanctum::actingAs($owner);
        $this->withHeaders(['X-Business-Id' => $this->business->id]);
    }

    private function optionId(string $name): int
    {
        return $this->card->options()->where('name', $name)->firstOrFail()->id;
    }

    /** @param  array<int, array<string, mixed>>  $payments */
    private function sell(array $payments, array $overrides = []): TestResponse
    {
        return $this->postJson('/api/sales', array_merge([
            'branch_id' => $this->branch->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 1000]],
            'payments' => $payments,
        ], $overrides));
    }

    public function test_options_are_managed_with_their_method(): void
    {
        $method = $this->postJson('/api/payment-methods', [
            'name' => 'Transfer',
            'type' => 'bank_transfer',
            'options' => [['name' => 'GTBank'], ['name' => 'Kuda']],
        ])->assertCreated()->json('payment_method');
        $this->assertSame(['GTBank', 'Kuda'], array_column($method['options'], 'name'));

        // Renamed, reordered, one switched off, one added and one left out
        $updated = $this->putJson("/api/payment-methods/{$method['id']}", [
            'options' => [
                ['name' => 'Access'],
                ['id' => $method['options'][0]['id'], 'name' => 'GTB', 'is_active' => false],
            ],
        ])->assertOk()->json('payment_method.options');
        $this->assertSame(['Access', 'GTB'], array_column($updated, 'name'));
        $this->assertSame([true, false], array_column($updated, 'is_active'));
        $this->assertSame($method['options'][0]['id'], $updated[1]['id']);

        // An app that does not know about options leaves them alone
        $this->putJson("/api/payment-methods/{$method['id']}", ['name' => 'Bank'])->assertOk()
            ->assertJsonCount(2, 'payment_method.options');

        $listed = collect($this->getJson('/api/payment-methods')->assertOk()->json())->keyBy('name');
        $this->assertCount(2, $listed['Bank']['options']);
        $this->assertSame([], $listed['Cash']['options']);
    }

    public function test_two_options_cannot_share_a_name(): void
    {
        $this->putJson("/api/payment-methods/{$this->card->id}", [
            'options' => [['name' => 'OPay'], ['name' => 'opay']],
        ])->assertUnprocessable();
    }

    public function test_an_option_of_another_method_is_not_taken_over(): void
    {
        $transfer = PaymentMethod::factory()->create(['business_id' => $this->business->id, 'type' => 'bank_transfer']);

        $this->putJson("/api/payment-methods/{$transfer->id}", [
            'options' => [['id' => $this->optionId('OPay'), 'name' => 'Mine now']],
        ])->assertOk();

        $this->assertSame(['Moniepoint', 'OPay'], $this->card->options()->pluck('name')->all());
    }

    public function test_split_sale_keeps_the_option_of_each_payment(): void
    {
        $payments = $this->sell([
            ['payment_method_id' => $this->cash->id, 'amount' => 200],
            ['payment_method_id' => $this->card->id, 'payment_method_option_id' => $this->optionId('Moniepoint'), 'amount' => 500],
            ['payment_method_id' => $this->card->id, 'payment_method_option_id' => $this->optionId('OPay'), 'amount' => 300],
        ])->assertCreated()->json('sale.payments');

        $this->assertNull($payments[0]['payment_method_option']);
        $this->assertSame('Moniepoint', $payments[1]['payment_method_option']['name']);
        $this->assertSame('OPay', $payments[2]['payment_method_option']['name']);
    }

    public function test_option_must_belong_to_the_method(): void
    {
        $this->sell([
            ['payment_method_id' => $this->cash->id, 'payment_method_option_id' => $this->optionId('OPay'), 'amount' => 1000],
        ])->assertUnprocessable()->assertJsonValidationErrors('payments.0.payment_method_option_id');
    }

    public function test_deposit_payments_and_money_given_back_keep_the_option(): void
    {
        $customer = Customer::create(['business_id' => $this->business->id, 'customer_code' => 'C-1', 'name' => 'Ada']);
        $opay = $this->optionId('OPay');
        $card = ['payment_method_id' => $this->card->id, 'payment_method_option_id' => $opay];
        $deposit = fn () => $this->sell([[...$card, 'amount' => 100]], ['sale_type' => 'deposit', 'customer_id' => $customer->id])
            ->assertCreated()->json('sale.id');

        $finished = $deposit();
        $this->postJson("/api/sales/{$finished}/payments", [...$card, 'amount' => 400])->assertOk()
            ->assertJsonPath('payment.payment_method_option.name', 'OPay');
        $this->postJson("/api/sales/{$finished}/complete-deposit", ['payments' => [[...$card, 'amount' => 500]]])->assertOk();

        $cancelled = $deposit();
        $this->postJson("/api/sales/{$cancelled}/cancel-deposit", $card)->assertOk();

        $this->assertSame(5, Payment::where('payment_method_option_id', $opay)->count());
        $this->assertSame(-100.0, (float) Payment::where('sale_id', $cancelled)->min('amount'));
    }

    public function test_shift_shows_money_by_method_and_option(): void
    {
        $moniepoint = ['payment_method_id' => $this->card->id, 'payment_method_option_id' => $this->optionId('Moniepoint')];
        $this->sell([[...$moniepoint, 'amount' => 1000]])->assertCreated();
        $this->sell([[...$moniepoint, 'amount' => 600], ['payment_method_id' => $this->cash->id, 'amount' => 400]])->assertCreated();
        // From an app that does not ask for the option
        $this->sell([['payment_method_id' => $this->card->id, 'amount' => 1000]])->assertCreated();

        // Removed since: old payments keep its name
        $this->card->syncOptions([['name' => 'GTBank']]);

        $expected = [
            [
                'method_id' => $this->card->id, 'method' => 'Card', 'type' => 'card', 'amount' => 2600, 'count' => 3,
                'options' => [
                    ['option_id' => $moniepoint['payment_method_option_id'], 'name' => 'Moniepoint', 'amount' => 1600, 'count' => 2],
                    ['option_id' => null, 'name' => null, 'amount' => 1000, 'count' => 1],
                ],
            ],
            ['method_id' => $this->cash->id, 'method' => 'Cash', 'type' => 'cash', 'amount' => 400, 'count' => 1, 'options' => []],
        ];
        $this->getJson("/api/shifts/{$this->shift->id}/summary")->assertOk()
            ->assertJsonPath('data.payments_by_method', $expected);
        $this->getJson("/api/shifts/branch-summary?branch_id={$this->branch->id}")->assertOk()
            ->assertJsonPath('data.payments_by_method', $expected);

        $methods = collect($this->getJson("/api/shifts/{$this->shift->id}/sales")->assertOk()->json('data'))
            ->flatMap(fn (array $sale) => array_column($sale['payment_methods'], 'method'));
        $this->assertEqualsCanonicalizing(['Card · Moniepoint', 'Card · Moniepoint', 'Cash', 'Card'], $methods->all());
    }

    public function test_offline_sale_keeps_its_option_and_is_never_refused_over_it(): void
    {
        DeviceRegistration::create([
            'device_id' => 'TILL-1', 'business_id' => $this->business->id, 'branch_id' => $this->branch->id,
            'device_name' => 'Till', 'device_type' => 'desktop', 'status' => 'active',
        ]);
        $opay = $this->optionId('OPay');
        // Removed while the till was offline
        $this->card->syncOptions([]);

        $sale = fn (int $methodId, int $optionId, string $number) => [
            'client_uuid' => Str::uuid()->toString(), 'sale_number' => $number, 'branch_id' => $this->branch->id,
            'shift_id' => $this->shift->id, 'sale_type' => 'pos', 'sale_date' => now()->toIso8601String(),
            'subtotal' => 1000, 'total_amount' => 1000, 'version' => 1, 'origin' => 'offline',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 1000]],
            'payments' => [['payment_method_id' => $methodId, 'payment_method_option_id' => $optionId, 'amount' => 1000]],
        ];
        $this->postJson('/api/sync/push', [
            'session_id' => Str::uuid()->toString(),
            'changes' => ['sales' => [
                $sale($this->card->id, $opay, 'WEB-1'),
                $sale($this->cash->id, $opay, 'WEB-2'),
            ]],
        ], ['X-Device-Id' => 'TILL-1'])->assertOk();

        $payments = Payment::query()->orderBy('id')->get();
        $this->assertSame([$opay, null], $payments->pluck('payment_method_option_id')->all());
        $this->assertSame(['Card · OPay', $this->cash->name], $payments->map->methodLabel()->all());
    }
}
