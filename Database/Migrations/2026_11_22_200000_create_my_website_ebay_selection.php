<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Support\Tables;

/**
 * eBay Sync : sélection des produits envoyés sur eBay (22/11/2026), calquée sur celle du flux Google Merchant.
 *
 *  - `website_products.ebay_excluded` : « pas sur eBay », posé à la main sur la fiche (miroir de `merchant_excluded`).
 *    Le produit reste en vente sur la boutique ; son annonce eBay est retirée au prochain envoi ou par la synchro
 *    automatique.
 *  - `website_ebay_accounts.min_price` : prix minimum eBay de la boutique, en euros TTC. Un produit dont la
 *    déclinaison la plus chère a un prix eBay calculé sous ce seuil n'est pas envoyé (et son annonce est retirée).
 *    NULL = aucun seuil.
 *
 * Raison : eBay facture chaque annonce tous les 30 jours ; une annonce à 20 € ne rembourse pas ses frais.
 *
 * Additive, idempotente. Aucune donnée de boutique n'est écrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        $products = Tables::name('website_products');
        if (Schema::hasTable($products) && ! Schema::hasColumn($products, 'ebay_excluded')) {
            Schema::table($products, static function (Blueprint $t): void {
                $t->boolean('ebay_excluded')->default(false)->index();
            });
        }
        $accounts = Tables::name('website_ebay_accounts');
        if (Schema::hasTable($accounts) && ! Schema::hasColumn($accounts, 'min_price')) {
            Schema::table($accounts, static function (Blueprint $t): void {
                $t->decimal('min_price', 10, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Rien.
    }
};
