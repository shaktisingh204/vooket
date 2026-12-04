<?php

namespace Database\Seeders;

use App\Models\CanonicalDish;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R4-7: seed a small baseline of canonical dishes and backfill
 * `products.canonical_dish_id` via fuzzy name match so the reroute service
 * has something to key on across restaurants out of the box. Idempotent:
 * safe to re-run.
 */
class CanonicalDishSeeder extends Seeder
{
    /**
     * Seed data: canonical name + a short list of LIKE patterns that
     * identify a product as this dish on any restaurant's menu.
     *
     * @var list<array{name:string, veg:string, patterns:list<string>}>
     */
    private const DISHES = [
        ['name' => 'Chicken Biryani',  'veg' => CanonicalDish::NON_VEG, 'patterns' => ['chicken biryani', 'chicken biriyani', 'murg biryani']],
        ['name' => 'Veg Thali',        'veg' => CanonicalDish::VEG,     'patterns' => ['veg thali', 'vegetarian thali', 'veg meal', 'thali']],
        ['name' => 'Masala Dosa',      'veg' => CanonicalDish::VEG,     'patterns' => ['masala dosa', 'mysore masala dosa']],
        ['name' => 'Paneer Tikka',     'veg' => CanonicalDish::VEG,     'patterns' => ['paneer tikka']],
        ['name' => 'Chow Mein',        'veg' => CanonicalDish::VEG,     'patterns' => ['chow mein', 'chowmein', 'hakka noodles']],
        ['name' => 'Pizza Margherita', 'veg' => CanonicalDish::VEG,     'patterns' => ['margherita', 'margarita pizza', 'cheese pizza']],
    ];

    public function run(): void
    {
        if (! Schema::hasTable('canonical_dishes')) {
            return;
        }

        $productsHasCanonical = Schema::hasTable('products') && Schema::hasColumn('products', 'canonical_dish_id');

        foreach (self::DISHES as $row) {
            $dish = CanonicalDish::query()->firstOrCreate(
                ['name' => $row['name'], 'veg_type' => $row['veg']],
                ['description' => $row['name'].' (seeded)'],
            );

            if (! $productsHasCanonical) {
                continue;
            }

            // Backfill only products that have no mapping yet.
            $query = DB::table('products')->whereNull('canonical_dish_id');
            $query->where(function ($q) use ($row) {
                foreach ($row['patterns'] as $pattern) {
                    $q->orWhere('name', 'LIKE', '%'.$pattern.'%');
                }
            });
            $query->update(['canonical_dish_id' => $dish->id]);
        }
    }
}
