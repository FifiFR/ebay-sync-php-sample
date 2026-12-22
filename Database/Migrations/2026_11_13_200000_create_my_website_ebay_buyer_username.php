<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Support\Tables;

/**
 * eBay « Marketplace Account Deletion » : `website_ebay_orders.buyer_username` (pseudo eBay de l'acheteur), pour
 * retrouver les commandes d'un compte eBay supprimé et en effacer les données personnelles.
 *
 * Additive, idempotente. Rien n'est supprimé.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orders = Tables::name('website_ebay_orders');
        if (Schema::hasTable($orders) && ! Schema::hasColumn($orders, 'buyer_username')) {
            Schema::table($orders, static function (Blueprint $t) use ($orders): void {
                $t->string('buyer_username', 120)->nullable();
                $t->index('buyer_username', Tables::index($orders, 'buyer_username'));
            });
        }
    }

    public function down(): void
    {
        // Rien.
    }
};
