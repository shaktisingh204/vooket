<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-7: canonical dish grouping (so "Chicken Biryani" at vendor A and vendor
 * B can be recognised as the same dish) + audit log of reroute attempts when
 * a vendor rejects or times out and we hand the order to a nearby vendor
 * carrying the same canonical dish.
 *
 * Only the audit + data model land here. The actual order-transfer ("move
 * the cart to the new vendor, confirm new price with customer") is a
 * product-decision follow-up; `OrderRerouteService::findCandidate` returns
 * the best candidate without side-effects today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('canonical_dishes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('veg_type', 16)->default('veg'); // veg | non_veg | egg
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['name', 'veg_type'], 'canonical_dishes_name_veg_unique');
        });

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'canonical_dish_id')) {
                $table->foreignId('canonical_dish_id')->nullable()->after('category_id')->constrained('canonical_dishes')->nullOnDelete();
                $table->index('canonical_dish_id', 'products_canonical_dish_idx');
            }
        });

        Schema::create('order_reroute_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('from_vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->foreignId('to_vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->string('reason', 32); // rejected | timeout
            $table->string('result', 32)->default('candidate_found'); // candidate_found | no_candidate | customer_declined | transferred
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_reroute_attempts');

        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'canonical_dish_id')) {
                $table->dropForeign(['canonical_dish_id']);
                $table->dropIndex('products_canonical_dish_idx');
                $table->dropColumn('canonical_dish_id');
            }
        });

        Schema::dropIfExists('canonical_dishes');
    }
};
