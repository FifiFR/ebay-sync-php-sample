<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Support\Tables;

/**
 * eBay Sync : catégorie eBay fixée à la main pour UN produit (`website_ebay_product_categories`), prioritaire sur la
 * correspondance de sa catégorie CMW et sur la suggestion d'eBay. `aspects` = attributs obligatoires de la catégorie
 * eBay, relus chez eBay à l'enregistrement.
 *
 * Additive, idempotente : la table n'est créée que si elle manque. Rien n'est supprimé.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = Tables::name('website_ebay_product_categories');
        if (Schema::hasTable($table)) {
            return;
        }
        Schema::create($table, static function (Blueprint $t) use ($table): void {
            $t->id();
            $t->unsignedBigInteger('website_id');
            $t->unsignedBigInteger('website_product_id');
            $t->string('ebay_category_id', 20);
            $t->string('ebay_category_name', 300)->nullable();
            $t->json('aspects')->nullable();
            $t->timestamps();
            $t->unique(['website_id', 'website_product_id'], Tables::index($table, ['website_id', 'website_product_id'], 'uniq'));
        });
    }

    public function down(): void
    {
        // Rien : les catégories fixées à la main se reposent difficilement.
    }
};
