<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Support\Tables;

/**
 * APPLICATION « eBay Sync » : le catalogue d'une boutique part sur SON compte vendeur eBay, les commandes eBay
 * reviennent dans la boutique.
 *
 *  - `website_ebay_accounts`      : un compte eBay par boutique (clés de l'application eBay, jetons, politiques,
 *                                   emplacement d'inventaire, réglages). Secrets et jetons chiffrés ;
 *  - `website_ebay_listings`      : une ligne par SKU envoyé (produit simple ou déclinaison) : offre, annonce, état ;
 *  - `website_ebay_category_maps` : catégorie CMW vers catégorie eBay, mémorisée et modifiable ;
 *  - `website_ebay_logs`          : le journal (par produit) : envoyé, publié, refusé avec le message d'eBay ;
 *  - `website_ebay_orders`        : commande eBay vers commande CMW, et le suivi renvoyé à eBay ;
 *  - `website_orders.sales_channel` : canal de vente de la commande (null = la boutique, `ebay`).
 *
 * Additive, idempotente : chaque table ou colonne n'est créée que si elle manque. Rien n'est supprimé.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = Tables::name('website_ebay_accounts');
        if (! Schema::hasTable($accounts)) {
            Schema::create($accounts, static function (Blueprint $t) use ($accounts): void {
                $t->id();
                $t->unsignedBigInteger('website_id');
                $t->string('environment', 20)->default('sandbox');
                $t->string('client_id', 200)->nullable();
                $t->text('client_secret')->nullable();
                $t->string('ru_name', 200)->nullable();
                $t->unsignedBigInteger('connected_by_user_id')->nullable();
                $t->string('ebay_username', 120)->nullable();
                $t->text('access_token')->nullable();
                $t->text('refresh_token')->nullable();
                $t->timestamp('access_expires_at')->nullable();
                $t->timestamp('refresh_expires_at')->nullable();
                $t->string('scopes', 1000)->nullable();
                $t->timestamp('connected_at')->nullable();
                $t->string('marketplace_id', 20)->default('EBAY_FR');
                $t->string('currency', 3)->default('EUR');
                $t->decimal('price_markup_percent', 6, 2)->default(0);
                $t->unsignedSmallInteger('handling_time_days')->default(3);
                $t->string('shipping_service_code', 120)->nullable();
                $t->string('ship_from_country', 2)->default('FR');
                $t->string('ship_from_postal_code', 20)->nullable();
                $t->string('ship_from_city', 120)->nullable();
                $t->string('merchant_location_key', 40)->nullable();
                $t->string('payment_policy_id', 40)->nullable();
                $t->string('return_policy_id', 40)->nullable();
                $t->string('fulfillment_policy_id', 40)->nullable();
                $t->timestamp('setup_at')->nullable();
                $t->boolean('auto_sync')->default(true);
                $t->timestamp('catalog_sent_at')->nullable();
                $t->timestamp('orders_synced_at')->nullable();
                $t->string('error', 500)->nullable();
                $t->timestamps();
                $t->unique('website_id', Tables::index($accounts, 'website_id', 'uniq'));
            });
        }

        $listings = Tables::name('website_ebay_listings');
        if (! Schema::hasTable($listings)) {
            Schema::create($listings, static function (Blueprint $t) use ($listings): void {
                $t->id();
                $t->unsignedBigInteger('website_id');
                $t->unsignedBigInteger('website_product_id');
                $t->unsignedBigInteger('website_product_variant_id')->nullable();
                $t->string('sku', 50);
                $t->string('group_key', 50)->nullable();
                $t->string('offer_id', 40)->nullable();
                $t->string('listing_id', 40)->nullable();
                $t->string('ebay_category_id', 20)->nullable();
                $t->string('status', 20)->default('pending');
                $t->decimal('price', 10, 2)->nullable();
                $t->integer('quantity')->nullable();
                $t->text('last_error')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->timestamp('published_at')->nullable();
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->unique(['website_id', 'sku'], Tables::index($listings, ['website_id', 'sku'], 'uniq'));
                $t->index(['website_id', 'website_product_id'], Tables::index($listings, ['website_id', 'website_product_id']));
            });
        }

        $maps = Tables::name('website_ebay_category_maps');
        if (! Schema::hasTable($maps)) {
            Schema::create($maps, static function (Blueprint $t) use ($maps): void {
                $t->id();
                $t->unsignedBigInteger('website_id');
                // 0 = catégorie eBay par défaut de la boutique (produit sans catégorie CMW).
                $t->unsignedBigInteger('website_product_category_id')->default(0);
                $t->string('ebay_category_id', 20);
                $t->string('ebay_category_name', 300)->nullable();
                $t->json('aspects')->nullable();
                $t->timestamps();
                $t->unique(['website_id', 'website_product_category_id'], Tables::index($maps, ['website_id', 'website_product_category_id'], 'uniq'));
            });
        }

        $logs = Tables::name('website_ebay_logs');
        if (! Schema::hasTable($logs)) {
            Schema::create($logs, static function (Blueprint $t) use ($logs): void {
                $t->id();
                $t->unsignedBigInteger('website_id');
                $t->unsignedBigInteger('website_product_id')->nullable();
                $t->string('sku', 50)->nullable();
                $t->string('action', 30);
                $t->string('level', 10)->default('info');
                $t->text('message');
                $t->timestamp('created_at')->nullable();
                $t->index(['website_id', 'id'], Tables::index($logs, ['website_id', 'id']));
                $t->index(['website_id', 'website_product_id'], Tables::index($logs, ['website_id', 'website_product_id']));
            });
        }

        $orders = Tables::name('website_ebay_orders');
        if (! Schema::hasTable($orders)) {
            Schema::create($orders, static function (Blueprint $t) use ($orders): void {
                $t->id();
                $t->unsignedBigInteger('website_id');
                $t->string('ebay_order_id', 60);
                $t->unsignedBigInteger('website_order_id')->nullable();
                $t->string('ebay_status', 40)->nullable();
                $t->json('line_item_ids')->nullable();
                $t->string('tracking_number_sent', 120)->nullable();
                $t->timestamp('tracking_sent_at')->nullable();
                $t->string('error', 500)->nullable();
                $t->timestamps();
                $t->unique(['website_id', 'ebay_order_id'], Tables::index($orders, ['website_id', 'ebay_order_id'], 'uniq'));
                $t->index('website_order_id', Tables::index($orders, 'website_order_id'));
            });
        }

        $websiteOrders = Tables::name('website_orders');
        if (Schema::hasTable($websiteOrders) && ! Schema::hasColumn($websiteOrders, 'sales_channel')) {
            Schema::table($websiteOrders, static function (Blueprint $t): void {
                $t->string('sales_channel', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Rien : les commandes importées et le journal portent l'historique des ventes eBay.
    }
};
