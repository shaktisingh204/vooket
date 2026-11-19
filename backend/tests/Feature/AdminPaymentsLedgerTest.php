<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Services\DeliveryService;
use App\Services\OrderService;
use App\Services\RideService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The admin payments ledger lists every vertical's money movements: gateway
 * payments, wallet-paid orders/rides and cash collected at the door.
 */
class AdminPaymentsLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_ledger_lists_cod_collections_and_wallet_debits_for_orders_and_rides(): void
    {
        // Cash on delivery: the row appears when the partner confirms collection.
        $codCustomer = $this->makeCustomer('9100000401');
        $this->makeCartWithProduct($codCustomer);
        $codOrder = $this->checkout($codCustomer, 'cash_on_delivery');
        $codOrder->update(['status' => 'READY']);
        $partner = $this->makePartner();
        $deliveries = app(DeliveryService::class);
        $codOrder = $deliveries->claimOrder($codOrder->fresh(), $partner);
        $deliveries->markPickedUp($codOrder, $partner);
        $deliveries->markOutForDelivery($codOrder, $partner);

        Sanctum::actingAs($this->makeAdmin(), ['*']);
        $this->assertSame(0, $this->getJson('/api/v1/admin/payments')->assertOk()->json('meta.pagination.total'));

        $deliveries->confirmPaymentCollection($codOrder->fresh(), $partner, 'cash');

        // Wallet checkout: the row is the customer wallet debit.
        $walletCustomer = $this->makeCustomer('9100000402');
        $this->makeCartWithProduct($walletCustomer);
        app(WalletService::class)->credit($walletCustomer, 'customer', 2000, 'CREDIT', null, null, 'Test credit');
        $walletOrder = $this->checkout($walletCustomer, 'wallet');

        // Rides: a cash ride collected by the driver and a wallet-paid ride.
        $driver = Driver::factory()->create(['vehicle_type_id' => VehicleType::factory()->create(['name' => 'Auto'])->id]);
        $cashRide = $this->makeRide($codCustomer, $driver, 'cash');
        app(RideService::class)->confirmCashCollection($cashRide, $driver);
        $walletRide = $this->makeRide($walletCustomer, $driver, 'wallet');
        app(WalletService::class)->debit($walletCustomer, 'customer', 150, 'DEBIT', Ride::class, $walletRide->id, 'Ride fare', "ride:{$walletRide->id}", ['ride_number' => $walletRide->ride_number]);

        // A gateway payment keeps its place in the ledger.
        $gateway = Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)), 'user_id' => $walletCustomer->id,
            'payable_type' => Order::class, 'payable_id' => $walletOrder->id, 'amount' => 10, 'currency' => 'INR',
            'method' => 'upi', 'gateway' => 'razorpay', 'status' => 'FAILED', 'failure_reason' => 'Declined',
        ]);

        $all = $this->getJson('/api/v1/admin/payments?per_page=50')->assertOk();
        $this->assertSame(5, $all->json('meta.pagination.total'));
        $rows = collect($all->json('data'));
        $this->assertSame(5, $rows->pluck('ledger_key')->unique()->count());

        $cod = $rows->firstWhere('reference_number', $codOrder->order_number);
        $this->assertSame('cash', $cod['source']);
        $this->assertSame('cash', $cod['method']);
        $this->assertSame('food', $cod['service']);
        $this->assertSame('Order', $cod['payable_type']);
        $this->assertSame($codOrder->id, $cod['payable_id']);
        $this->assertSame('SUCCESS', $cod['status']);
        $this->assertEquals((float) $codOrder->fresh()->total_amount, (float) $cod['amount']);
        $this->assertSame($codCustomer->id, $cod['user']['id']);

        $wallet = $rows->firstWhere('reference_number', $walletOrder->order_number);
        $this->assertSame('wallet', $wallet['source']);
        $this->assertSame('wallet', $wallet['method']);
        $this->assertEquals((float) $walletOrder->wallet_used, (float) $wallet['amount']);
        $this->assertSame($walletCustomer->id, $wallet['user']['id']);

        $rideCash = $rows->firstWhere('reference_number', $cashRide->ride_number);
        $this->assertSame('cash', $rideCash['source']);
        $this->assertSame('ride', $rideCash['service']);
        $this->assertEquals((float) $cashRide->fresh()->cash_collected_amount, (float) $rideCash['amount']);

        $rideWallet = $rows->firstWhere('reference_number', $walletRide->ride_number);
        $this->assertSame('wallet', $rideWallet['source']);
        $this->assertEquals(150.0, (float) $rideWallet['amount']);

        // Filters work across the unified ledger.
        $this->assertEqualsCanonicalizing(
            [$cashRide->ride_number, $walletRide->ride_number],
            collect($this->getJson('/api/v1/admin/payments?service=ride')->json('data'))->pluck('reference_number')->all()
        );
        $this->assertCount(2, $this->getJson('/api/v1/admin/payments?method=cash')->json('data'));
        $this->assertCount(2, $this->getJson('/api/v1/admin/payments?source=wallet')->json('data'));
        $this->assertSame([$gateway->payment_number], array_column($this->getJson('/api/v1/admin/payments?status=failed')->json('data'), 'payment_number'));
        $this->assertSame([$codOrder->order_number], array_column($this->getJson('/api/v1/admin/payments?search='.$codOrder->order_number)->json('data'), 'reference_number'));
        $this->assertCount(2, $this->getJson('/api/v1/admin/payments?search=9100000401')->json('data'));
        $this->assertSame(1, $all->json('meta.failed_count'));

        // Wallet top-ups are not mixed with order and ride wallet spend.
        $this->assertCount(0, $this->getJson('/api/v1/admin/payments?service=wallet')->json('data'));
    }

    private function makeAdmin(): User
    {
        Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::where('slug', 'super_admin')->first()->id]);

        return $admin;
    }

    private function makeRide(User $customer, Driver $driver, string $method): Ride
    {
        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'status' => Ride::STATUS_IN_PROGRESS,
            'pickup_address' => 'Station Square',
            'pickup_latitude' => 21.4934,
            'pickup_longitude' => 86.9135,
            'destination_address' => 'Market Road',
            'destination_latitude' => 21.5034,
            'destination_longitude' => 86.9235,
            'estimated_fare' => 150,
            'payment_method' => $method,
            'payment_status' => 'pending',
            'otp_verified' => true,
        ]);
    }

    private function makeCustomer(string $phone): User
    {
        return User::factory()->create([
            'name' => 'Customer '.$phone,
            'phone' => $phone,
            'user_type' => 'customer',
            'is_active' => true,
        ]);
    }

    private function makeCartWithProduct(User $user, float $deliveryFee = 20, float $unitPrice = 100): void
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Settle Kitchen',
            'owner_name' => 'Settle Owner',
            'phone' => '9898989003',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Settle Burger '.uniqid('p', true),
            'slug' => 'settle-burger-'.uniqid('s', true),
            'sku' => 'SKU_SETTLE_'.uniqid(),
            'price' => $unitPrice,
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ]);

        Inventory::create([
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'quantity' => 20,
            'reserved_quantity' => 0,
            'low_stock_threshold' => 5,
            'track_inventory' => true,
        ]);

        $cart = Cart::create([
            'user_id' => $user->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => $deliveryFee,
            'total' => 0,
            'items_count' => 0,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'unit_price' => $product->price,
            'quantity' => 4,
            'line_total' => round($product->price * 4, 2),
        ]);
    }

    private function checkout(User $user, string $paymentMethod, ?int $addressId = null): Order
    {
        return app(OrderService::class)->createOrder($user, [
            'order_type' => 'food',
            'payment_method' => $paymentMethod,
            'address_id' => $addressId,
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
        ]);
    }
}
