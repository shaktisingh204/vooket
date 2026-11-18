<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dark stores: admin-operated grocery vendors run by staff accounts.
 *
 *  - vendors.is_dark_store / stores.is_dark_store flag the entity.
 *  - vendor_users lets a vendor have several login accounts (staff) besides
 *    the owner on vendors.user_id.
 *  - orders.packing_at records the real PACKING step of grocery fulfilment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vendors', 'is_dark_store')) {
            Schema::table('vendors', function (Blueprint $table) {
                $table->boolean('is_dark_store')->default(false)->index();
            });
        }

        if (! Schema::hasColumn('stores', 'is_dark_store')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->boolean('is_dark_store')->default(false)->index();
            });
        }

        if (! Schema::hasTable('vendor_users')) {
            Schema::create('vendor_users', function (Blueprint $table) {
                $table->id();
                $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('role', 30)->default('staff');
                $table->timestamps();
                $table->unique(['vendor_id', 'user_id']);
                $table->index('user_id');
            });
        }

        if (! Schema::hasColumn('orders', 'packing_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('packing_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'packing_at')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('packing_at'));
        }

        Schema::dropIfExists('vendor_users');

        if (Schema::hasColumn('stores', 'is_dark_store')) {
            Schema::table('stores', function (Blueprint $table) {
                $table->dropIndex(['is_dark_store']);
                $table->dropColumn('is_dark_store');
            });
        }

        if (Schema::hasColumn('vendors', 'is_dark_store')) {
            Schema::table('vendors', function (Blueprint $table) {
                $table->dropIndex(['is_dark_store']);
                $table->dropColumn('is_dark_store');
            });
        }
    }
};
