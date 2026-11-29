<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-3: Vooket-run merch catalog (branded tape, uniforms, bags, printer
 * rolls) that vendors and delivery partners buy from inside their panels.
 * The first "Vooket Tape" SKU is free for each buyer; every other purchase
 * is a normal paid order. Courier integration is left as an admin-set
 * status + free-text tracking id; a full Shiprocket / Delhivery
 * integration is a follow-up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merch_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 64)->unique();
            $table->string('name');
            $table->string('image_url')->nullable();
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->integer('stock')->default(0);
            $table->boolean('is_first_time_free')->default(false);
            $table->string('for_party', 32)->default('all'); // all | vendor | delivery_partner | driver
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('merch_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 32)->unique();
            $table->string('buyer_type', 32); // vendor | delivery_partner | driver
            $table->unsignedBigInteger('buyer_id');
            $table->foreignId('buyer_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('shipping_name', 120);
            $table->string('shipping_phone', 20);
            $table->text('shipping_address');
            $table->string('shipping_city', 80)->nullable();
            $table->string('shipping_pincode', 10)->nullable();
            $table->decimal('subtotal', 10, 2);
            $table->decimal('shipping_fee', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            $table->string('payment_reference', 128)->nullable();
            $table->string('status', 24)->default('pending'); // pending | paid | shipped | delivered | cancelled
            $table->string('courier_tracking_id', 128)->nullable();
            $table->string('courier_name', 80)->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->boolean('is_complimentary')->default(false);
            $table->timestamps();

            $table->index(['buyer_type', 'buyer_id', 'created_at'], 'merch_orders_buyer_idx');
        });

        Schema::create('merch_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merch_order_id')->constrained('merch_orders')->cascadeOnDelete();
            $table->foreignId('merch_product_id')->constrained('merch_products')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->decimal('unit_price', 10, 2);
            $table->decimal('line_total', 10, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merch_order_items');
        Schema::dropIfExists('merch_orders');
        Schema::dropIfExists('merch_products');
    }
};
