<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The product is called Vooket. Earlier builds seeded the General setting
 * `platform_name` as "SuperApp" (and some installs used "SuperBasket"), and
 * every client builds its labels from that value: the customer wallet card
 * read "SuperApp Money", the header and the document title showed the old
 * brand.
 *
 * Where the setting still holds one of those old brand names, switch it to
 * Vooket. Any other name an admin has chosen is left alone.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const OLD_NAMES = ['SuperApp', 'Super App', 'SuperBasket', 'Super Basket'];

    public function up(): void
    {
        DB::table('app_settings')
            ->where('key', 'platform_name')
            ->whereIn('value', self::OLD_NAMES)
            ->update(['value' => 'Vooket', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Nothing to restore: the old brand name is retired.
    }
};
