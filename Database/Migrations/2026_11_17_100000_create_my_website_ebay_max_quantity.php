<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Support\Tables;

/**
 * eBay Sync : quantité maximale envoyée à eBay par SKU (17/11/2026).
 *
 *  - `website_ebay_accounts.max_quantity_per_sku` : plafond de la quantité mise en vente sur eBay pour chaque produit
 *    simple ou déclinaison. NULL ou 0 = tout le stock CMW (l'ancien comportement).
 *
 * Raison : la limite de vente d'un compte eBay neuf porte sur prix x quantité des annonces actives (erreur 25002) ;
 * un stock AliExpress de 100 unités par déclinaison la remplit en quelques dizaines de SKU.
 *
 * Additive, idempotente. Aucune donnée de boutique n'est écrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = Tables::name('website_ebay_accounts');
        if (Schema::hasTable($accounts) && ! Schema::hasColumn($accounts, 'max_quantity_per_sku')) {
            Schema::table($accounts, static function (Blueprint $t): void {
                $t->unsignedSmallInteger('max_quantity_per_sku')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Rien.
    }
};
