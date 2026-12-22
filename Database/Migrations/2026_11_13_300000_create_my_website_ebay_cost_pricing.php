<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Support\Tables;

/**
 * eBay Sync : prix eBay calculé sur le COÛT FOURNISSEUR (13/11/2026).
 *
 *  - `price_basis`             : « cost » (coût fournisseur HT + marge) ou « shop » (prix de la boutique + majoration).
 *                                NULL = « shop », l'ancien comportement : la migration ne change le prix de personne.
 *                                Un compte créé après elle naît en « cost » (EbayConnectionService::accountOrNew) ;
 *  - `supplier_margin_percent` : marge sur le coût fournisseur HT, 20 par défaut ;
 *  - `ebay_fees_percent`       : frais eBay à couvrir, 0 par défaut (prix HT = coût × (1 + marge) ÷ (1 − frais)).
 *
 * Additive, idempotente. Aucune donnée de boutique n'est écrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = Tables::name('website_ebay_accounts');
        if (! Schema::hasTable($accounts)) {
            return;
        }
        if (! Schema::hasColumn($accounts, 'price_basis')) {
            Schema::table($accounts, static function (Blueprint $t): void {
                $t->string('price_basis', 10)->nullable();
            });
        }
        if (! Schema::hasColumn($accounts, 'supplier_margin_percent')) {
            Schema::table($accounts, static function (Blueprint $t): void {
                $t->decimal('supplier_margin_percent', 6, 2)->default(20);
            });
        }
        if (! Schema::hasColumn($accounts, 'ebay_fees_percent')) {
            Schema::table($accounts, static function (Blueprint $t): void {
                $t->decimal('ebay_fees_percent', 5, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        // Rien.
    }
};
