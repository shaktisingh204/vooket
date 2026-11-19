<?php

/**
 * Load-test fixtures for tests/load/customer-api.js.
 *
 * Run through tinker against a NON-production, seeded database:
 *
 *   LOAD_USERS=40 LOAD_OUT=/tmp/vooket-load.json php artisan tinker tests/load/prepare-fixtures.php
 *
 * Creates (or reuses) LOAD_USERS customers with a delivery address inside the
 * Jaipur Central zone, mints one API token per customer, picks an orderable
 * restaurant product and grocery store near that address, and writes the
 * result as JSON for k6 to read. It also mints one token each for the
 * seeded super admin, the product's vendor, a food delivery partner and a
 * driver, used by the staff-app scenario. Requires `php artisan db:seed` and
 * `php artisan zone-delivery-configs:backfill` to have been run first.
 */

use App\Models\Address;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

if (app()->environment('production')) {
    fwrite(STDERR, "Refusing to create load-test users in production.\n");

    return;
}

$userCount = max(1, (int) (getenv('LOAD_USERS') ?: 40));
$outputPath = getenv('LOAD_OUT') ?: storage_path('app/load-fixtures.json');
$latitude = (float) (getenv('LOAD_LAT') ?: 26.9124);
$longitude = (float) (getenv('LOAD_LNG') ?: 75.7873);

$customerRole = Role::where('slug', 'customer')->first();

$product = Product::query()
    ->where('type', 'food')
    ->where('is_active', true)
    ->where('is_available', true)
    ->whereHas('restaurant', fn ($query) => $query->whereBetween('latitude', [$latitude - 0.05, $latitude + 0.05])
        ->whereBetween('longitude', [$longitude - 0.05, $longitude + 0.05]))
    ->whereDoesntHave('variationOptions', fn ($query) => $query->where('is_active', true))
    ->orderBy('price')
    ->first();

$store = Store::query()
    ->whereBetween('latitude', [$latitude - 0.05, $latitude + 0.05])
    ->whereBetween('longitude', [$longitude - 0.05, $longitude + 0.05])
    ->orderBy('id')
    ->first();

if (! $product) {
    fwrite(STDERR, "No orderable food product near {$latitude},{$longitude}. Seed the database first.\n");

    return;
}

$users = [];

for ($i = 1; $i <= $userCount; $i++) {
    $user = User::updateOrCreate(
        ['email' => "loadtest{$i}@example.test"],
        [
            'name' => "Load Test {$i}",
            'phone' => '70000'.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            'password' => Hash::make(bin2hex(random_bytes(16))),
            'user_type' => 'customer',
            'is_active' => true,
            'is_verified' => true,
            'phone_verified_at' => now(),
        ]
    );

    if ($customerRole) {
        $user->roles()->syncWithoutDetaching([$customerRole->id]);
    }

    $address = Address::updateOrCreate(
        ['user_id' => $user->id, 'label' => 'Load test'],
        [
            'contact_name' => $user->name,
            'contact_phone' => $user->phone,
            'address_line_1' => 'MI Road',
            'city' => 'Jaipur',
            'state' => 'Rajasthan',
            'postal_code' => '302001',
            'country' => 'India',
            'latitude' => $latitude,
            'longitude' => $longitude,
            'type' => 'home',
            'is_default' => true,
        ]
    );

    $user->tokens()->where('name', 'load-test')->delete();

    $users[] = [
        'token' => $user->createToken('load-test')->plainTextToken,
        'address_id' => $address->id,
    ];
}

/**
 * One token per staff app so the run also measures the vendor, delivery and
 * admin read paths those apps poll.
 */
$staffToken = function (?User $staff): ?string {
    if (! $staff) {
        return null;
    }

    $staff->tokens()->where('name', 'load-test')->delete();

    return $staff->createToken('load-test')->plainTextToken;
};

$admin = User::whereHas('roles', fn ($query) => $query->where('slug', 'super_admin'))->orderBy('id')->first();
$vendorUser = $product->vendor?->user;
$partnerUser = DeliveryPartner::where('service_type', 'food')->orderBy('id')->first()?->user;
$driverUser = Driver::orderBy('id')->first()?->user;

$fixtures = [
    'latitude' => $latitude,
    'longitude' => $longitude,
    'restaurant_id' => (int) $product->restaurant_id,
    'food_product_id' => (int) $product->id,
    'grocery_store_id' => $store?->id,
    'users' => $users,
    'staff' => [
        'admin' => $staffToken($admin),
        'vendor' => $staffToken($vendorUser),
        'partner' => $staffToken($partnerUser),
        'driver' => $staffToken($driverUser),
    ],
];

file_put_contents($outputPath, json_encode($fixtures, JSON_PRETTY_PRINT));

echo "Wrote {$userCount} load-test users to {$outputPath} (restaurant {$fixtures['restaurant_id']}, product {$fixtures['food_product_id']}).\n";
