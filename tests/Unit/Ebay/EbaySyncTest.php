<?php

namespace Modules\CreateMyWebsite\Tests\Unit\Ebay;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Jobs\EbaySyncCatalogJob;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayCategoryMap;
use Modules\CreateMyWebsite\Models\WebsiteEbayListing;
use Modules\CreateMyWebsite\Models\WebsiteEbayLog;
use Modules\CreateMyWebsite\Models\WebsiteOrder;
use Modules\CreateMyWebsite\Models\WebsiteProduct;
use Modules\CreateMyWebsite\Models\WebsiteProductVariant;
use Modules\CreateMyWebsite\Observers\EbaySyncObserver;
use Modules\CreateMyWebsite\Services\Ebay\EbayAccountSetupService;
use Modules\CreateMyWebsite\Services\Ebay\EbayApiClient;
use Modules\CreateMyWebsite\Services\Ebay\EbayCatalogSync;
use Modules\CreateMyWebsite\Services\Ebay\EbayConnectionService;
use Modules\CreateMyWebsite\Services\Ebay\EbayListingBuilder;
use Modules\CreateMyWebsite\Services\Ebay\EbaySelection;
use Modules\CreateMyWebsite\Services\Ebay\EbayOrderSync;
use Modules\CreateMyWebsite\Services\Ebay\EbayTaxonomyService;
use PHPUnit\Framework\TestCase;

/**
 * Application eBay Sync : la VRAIE migration du module sur un SQLite en mémoire, le traducteur produit vers eBay,
 * puis un envoi complet (articles, groupe, offres, publication) contre un eBay simulé (Http::fake). Aucun réseau.
 */
final class EbaySyncTest extends TestCase
{
    private Website $shop;

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $calls = [];

    private HttpFactory $http;

    /** Appels que l'eBay simulé refuse (méthode, chemin), modifiable en cours de test. */
    private ?\Closure $refuse = null;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new Container;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('date', new DateFactory);
        $app->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $app->instance('config', new \Illuminate\Config\Repository(['app' => ['url' => 'https://create-my-website.test']]));
        $this->http = new HttpFactory;
        $app->instance(HttpFactory::class, $this->http);
        // Une erreur eBay s'écrit aussi au journal de la boutique, par __().
        $app->instance('translator', new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader, 'fr'));
        $app->instance('log', new \Psr\Log\NullLogger);
        // Cache en mémoire : catégorie suggérée et attributs eBay (Taxonomy) sont mis en cache.
        $app->instance('cache', new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore));

        $capsule = new Capsule($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->bind('db.schema', static fn () => $capsule->getConnection()->getSchemaBuilder());

        $schema = $capsule->getConnection()->getSchemaBuilder();
        // Table des commandes réduite : la migration doit seulement y AJOUTER `sales_channel`.
        $schema->create(\Modules\CreateMyWebsite\Support\Tables::name('website_orders'), static function ($t): void {
            $t->id();
            $t->unsignedBigInteger('website_id');
        });
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_100000_create_my_website_ebay_sync.php')->up();
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_100000_create_my_website_ebay_sync.php')->up(); // idempotente
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_300000_create_my_website_ebay_cost_pricing.php')->up();
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_300000_create_my_website_ebay_cost_pricing.php')->up(); // idempotente
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_17_100000_create_my_website_ebay_max_quantity.php')->up();
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_17_100000_create_my_website_ebay_max_quantity.php')->up(); // idempotente
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_14_160000_create_my_website_ebay_product_categories.php')->up();

        $schema->create((new WebsiteProduct)->getTable(), static function ($t): void {
            $t->id();
            $t->unsignedBigInteger('website_id');
            $t->unsignedBigInteger('website_product_category_id')->nullable();
            $t->string('name');
            $t->text('description')->nullable();
            $t->decimal('price', 10, 2)->nullable();
            $t->decimal('sale_price', 10, 2)->nullable();
            $t->integer('stock')->nullable();
            $t->text('images')->nullable();
            $t->text('specs')->nullable();
            $t->text('selling_points')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('archived_at')->nullable();
            $t->string('source')->nullable();
            $t->decimal('source_price', 10, 2)->nullable();
            $t->decimal('source_shipping_cost', 10, 2)->nullable();
            $t->string('source_country', 2)->nullable();
            $t->boolean('purchase_vat_recoverable')->nullable();
            $t->decimal('purchase_vat_rate', 5, 2)->nullable();
            $t->timestamps();
        });
        $schema->create((new WebsiteProductVariant)->getTable(), static function ($t): void {
            $t->id();
            $t->unsignedBigInteger('website_product_id');
            $t->text('options')->nullable();
            $t->decimal('price', 10, 2)->nullable();
            $t->decimal('sale_price', 10, 2)->nullable();
            $t->integer('stock')->nullable();
            $t->boolean('is_visible')->default(true);
            $t->string('image')->nullable();
            $t->integer('display_order')->default(0);
            $t->decimal('source_price', 10, 2)->nullable();
        });
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_22_200000_create_my_website_ebay_selection.php')->up();
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_22_200000_create_my_website_ebay_selection.php')->up(); // idempotente

        $this->shop = (new Website)->forceFill(['id' => 9001, 'name' => 'Boutique Exemple']);
        $this->shop->exists = true;
        Carbon::setTestNow('2026-11-13 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Model::clearBootedModels();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_migration_additive_et_colonne_canal_de_vente(): void
    {
        foreach (['website_ebay_accounts', 'website_ebay_listings', 'website_ebay_category_maps', 'website_ebay_logs', 'website_ebay_orders'] as $t) {
            $this->assertTrue(Schema::hasTable(\Modules\CreateMyWebsite\Support\Tables::name($t)), $t);
        }
        $this->assertTrue(Schema::hasColumn(\Modules\CreateMyWebsite\Support\Tables::name('website_orders'), 'sales_channel'));
        $this->assertContains('sales_channel', (new WebsiteOrder)->getFillable());
    }

    public function test_reglages_secret_chiffre_jamais_relu(): void
    {
        $conn = new EbayConnectionService(new EbayApiClient);
        $conn->saveSettings($this->shop, ['environment' => 'sandbox', 'client_id' => 'App-ID-1', 'client_secret' => 'SBX-secret', 'ru_name' => 'Ru-Name', 'price_markup_percent' => 12.5, 'ship_from_country' => 'cn']);
        $raw = Capsule::table((new WebsiteEbayAccount)->getTable())->first();
        $this->assertNotSame('SBX-secret', $raw->client_secret);
        $status = $conn->status($this->shop);
        $this->assertTrue($status['account']['client_secret_configured']);
        $this->assertTrue($status['account']['app_configured']);
        $this->assertSame('CN', $status['account']['ship_from_country']);
        $this->assertStringNotContainsString('SBX-secret', json_encode($status));
        // Secret vide = gardé.
        $conn->saveSettings($this->shop, ['client_secret' => '']);
        $this->assertSame('SBX-secret', $conn->account($this->shop)->client_secret);

        $this->expectException(\InvalidArgumentException::class);
        $conn->saveSettings($this->shop, ['price_markup_percent' => 500]);
    }

    public function test_prix_sur_le_cout_fournisseur_formule(): void
    {
        // Exemple : 100 € HT, marge 20 %, frais 0, TVA 20 % -> 120 € HT, 144 € TTC envoyés à eBay.
        $this->assertSame(['ht' => 120.0, 'ttc' => 144.0], EbayListingBuilder::costPrice(100, 20, 0, 20));
        // Frais eBay 10 % : 100 x 1,2 / 0,9 = 133,33 € HT, 160 € TTC.
        $this->assertSame(['ht' => 133.33, 'ttc' => 160.0], EbayListingBuilder::costPrice(100, 20, 10, 20));
        // Boutique en franchise de TVA : TTC = HT.
        $this->assertSame(['ht' => 120.0, 'ttc' => 120.0], EbayListingBuilder::costPrice(100, 20, 0, 0));
        // Frais plafonnés à 50 % : jamais de division par zéro.
        $this->assertSame(['ht' => 240.0, 'ttc' => 288.0], EbayListingBuilder::costPrice(100, 20, 100, 20));
    }

    public function test_prix_sur_le_cout_fournisseur_produit_et_refus_sans_cout(): void
    {
        $shop = (new Website)->forceFill(['id' => 9001, 'name' => 'Boutique Exemple', 'ecommerce_default_tax_rate' => 20, 'import_duty_per_item' => 3]);
        $shop->exists = true;
        $account = $this->account();
        $account->forceFill(['price_basis' => 'cost', 'supplier_margin_percent' => 20, 'ebay_fees_percent' => 0])->save();

        // AliExpress, expédié d'Allemagne (pas de frais d'import) : 120 € TTC payés = 100 € HT -> 120 € HT, 144 € TTC.
        $de = $this->product(['name' => 'Oreiller', 'price' => 99, 'stock' => 5, 'source' => 'aliexpress', 'source_price' => 120, 'source_country' => 'DE']);
        $de->setRelation('website', $shop);
        $this->assertSame(100.0, EbayListingBuilder::supplierCostHt($shop, $de));
        $p = EbayListingBuilder::skuPrice($shop, $account, $de);
        $this->assertSame([144.0, 120.0, 100.0, null], [$p['price'], $p['price_ht'], $p['cost_ht'], $p['error']]);

        // Expédié de Chine avec 6 € de port : (60 + 6) / 1,2 + 3 € de frais d'import = 58 € HT -> 69,60 HT, 83,52 TTC.
        $cn = $this->product(['name' => 'Masque', 'price' => 50, 'stock' => 5, 'source' => 'aliexpress', 'source_price' => 60, 'source_shipping_cost' => 6, 'source_country' => 'CN']);
        $cn->setRelation('website', $shop);
        $this->assertSame(58.0, EbayListingBuilder::supplierCostHt($shop, $cn));
        $this->assertSame(83.52, EbayListingBuilder::skuPrice($shop, $account, $cn)['price']);

        // Déclinaison : son coût propre prime ; sans coût propre, celui de la fiche.
        $multi = $this->product(['name' => 'Couette', 'price' => 80, 'stock' => 5, 'source' => 'aliexpress', 'source_price' => 36, 'source_country' => 'FR']);
        $this->variant($multi, ['Taille' => '140'], null, 2);
        $this->variant($multi, ['Taille' => '200'], null, 2);
        Capsule::table((new WebsiteProductVariant)->getTable())->where('website_product_id', $multi->id)->orderBy('id')->limit(1)->update(['source_price' => 48]);
        $multi = $multi->fresh();
        $multi->setRelation('website', $shop);
        $built = (new EbayListingBuilder)->build($shop, $account, $multi, '20460');
        $this->assertNull($built['refused']);
        $this->assertSame([57.6, 43.2], array_column($built['items'], 'price')); // 48/1,2*1,2*1,2 et 36/1,2*1,2*1,2
        $this->assertSame('57.60', $built['items'][0]['offer']['pricingSummary']['price']['value']);

        // Sans coût fournisseur : refusé, aucun prix inventé.
        $manual = $this->product(['name' => 'Fiche à la main', 'price' => 30, 'stock' => 5]);
        $manual->setRelation('website', $shop);
        $built = (new EbayListingBuilder)->build($shop, $account, $manual, '20460');
        $this->assertSame(EbayListingBuilder::NO_COST, $built['refused']);
        $this->assertNull($built['items'][0]['price']);

        // L'ancien mode reste : prix de la boutique + majoration.
        $account->forceFill(['price_basis' => 'shop'])->save();
        $this->assertSame(108.9, EbayListingBuilder::skuPrice($shop, $account, $de)['price']); // 99 + 10 %
        // Compte d'avant la migration (price_basis NULL) = ancien mode.
        $account->forceFill(['price_basis' => null])->save();
        $this->assertSame('shop', $account->priceBasis());
    }

    public function test_envoi_refuse_un_produit_sans_cout_fournisseur(): void
    {
        $account = $this->account();
        $account->forceFill(['price_basis' => 'cost'])->save();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'aspects' => []]);
        $p = $this->product(['name' => 'Fiche à la main', 'price' => 30, 'stock' => 3]);
        $this->fakeEbay();
        $r = $this->sync()->sync($this->shop, [$p->id]);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame([0, 1], [$r['published'], $r['skipped']]);
        // La recherche de catégorie (lecture) précède le calcul du prix ; aucune annonce n'est écrite chez eBay.
        $this->assertSame([], array_filter($this->calls, static fn (array $c): bool => str_starts_with($c['path'], '/sell/')));
        $row = WebsiteEbayListing::query()->where('sku', 'CMW'.$p->id)->first();
        $this->assertSame('error', $row->status);
        $this->assertNull($row->price);
        $this->assertSame(EbayListingBuilder::NO_COST, $row->last_error);
    }

    public function test_reglages_base_du_prix(): void
    {
        $conn = new EbayConnectionService(new EbayApiClient);
        $status = $conn->status($this->shop);
        $this->assertSame(['cost', 20.0, 0.0], [$status['account']['price_basis'], $status['account']['supplier_margin_percent'], $status['account']['ebay_fees_percent']]);
        $conn->saveSettings($this->shop, ['price_basis' => 'cost', 'supplier_margin_percent' => 25, 'ebay_fees_percent' => 12.5]);
        $acc = $conn->account($this->shop);
        $this->assertSame(['cost', 25.0, 12.5], [$acc->priceBasis(), $acc->supplierMarginPercent(), $acc->ebayFeesPercent()]);
        $this->expectException(\InvalidArgumentException::class);
        $conn->saveSettings($this->shop, ['ebay_fees_percent' => 60]);
    }

    public function test_traducteur_titre_prix_et_declinaisons(): void
    {
        $this->assertSame(80, mb_strlen(EbayListingBuilder::title(str_repeat('a', 100))));
        $this->assertLessThanOrEqual(80, mb_strlen(EbayListingBuilder::title(str_repeat('Couverture lestée apaisante ', 6))));
        $this->assertSame(22.4, EbayListingBuilder::price(20, 12));
        $this->assertSame('CMW7-V3', EbayListingBuilder::sku(7, 3));

        $product = $this->product(['name' => 'Couverture lestée', 'price' => 50, 'sale_price' => 40, 'stock' => 9, 'specs' => json_encode(['Matière' => 'Coton'])]);
        $this->variant($product, ['Couleur' => 'Gris', 'Poids' => '7 kg'], 45, 3);
        $this->variant($product, ['Couleur' => 'Bleu', 'Poids' => '9 kg'], null, 4);
        $account = $this->account();

        $built = (new EbayListingBuilder)->build($this->shop, $account, $product->fresh(), '20460', [
            ['name' => 'Type', 'required' => true, 'mode' => 'FREE_TEXT', 'multiple' => false, 'values' => []],
            ['name' => 'Couleur', 'required' => true, 'mode' => 'SELECTION_ONLY', 'multiple' => false, 'values' => ['Gris', 'Bleu']],
        ]);
        $this->assertNotNull($built['group']);
        $this->assertSame(['CMW'.$product->id.'-V1', 'CMW'.$product->id.'-V2'], $built['group']['body']['variantSKUs']);
        $this->assertSame([['name' => 'Couleur', 'values' => ['Gris', 'Bleu']], ['name' => 'Poids', 'values' => ['7 kg', '9 kg']]], $built['group']['body']['variesBy']['specifications']);
        // Prix de la déclinaison (45) majoré de 10 % ; déclinaison sans prix : prix promo du produit (40) majoré.
        $this->assertSame(49.5, $built['items'][0]['price']);
        $this->assertSame(44.0, $built['items'][1]['price']);
        $inv = $built['items'][0]['inventory'];
        $this->assertSame(['Gris'], $inv['product']['aspects']['Couleur']);
        $this->assertSame(['Coton'], $inv['product']['aspects']['Matière']);
        $this->assertSame(['Ne s\'applique pas'], $inv['product']['aspects']['Type']);
        // EAN inconnu : libellé d'eBay France « Non applicable » (« Ne s'applique pas » refusé, 25002) ; « Sans marque » : pas de MPN.
        $this->assertSame(['Non applicable'], $inv['product']['ean']);
        $this->assertArrayNotHasKey('mpn', $inv['product']);
        // Attribut obligatoire rempli depuis le titre (valeurs réelles de la catégorie 175758), et la taille.
        $types = ['Avec rangement', 'Base', 'Cadre de lit', 'Lit', 'Lit plate-forme', 'Sommier'];
        $this->assertSame('Sommier', EbayListingBuilder::valueFromTitle('Sommier exemple 180x200 sans matelas', $types));
        $this->assertSame('Lit', EbayListingBuilder::valueFromTitle('Lit exemple gris (sans matelas) — 140 x 190 cm', $types));
        $this->assertNull(EbayListingBuilder::valueFromTitle('Oreiller ergonomique', $types));
        $this->assertSame('140 x 190 cm', EbayListingBuilder::sizeFromTitle('Taille de matelas compatible', 'Lit coffre — 140 x 190 cm'));
        $this->assertNull(EbayListingBuilder::sizeFromTitle('Type', 'Lit coffre — 140 x 190 cm'));
        $this->assertSame('Sans marque', $inv['product']['brand']);
        $this->assertSame('https://cdn.example.test/a.jpg', $inv['product']['imageUrls'][0]);
        $this->assertSame('44.00', $built['items'][1]['offer']['pricingSummary']['price']['value']);
        $this->assertSame('LOC', $built['items'][1]['offer']['merchantLocationKey']);
        $this->assertSame([], $built['problems']);
    }

    public function test_axes_interdits_renommes_et_jamais_repetes_dans_le_groupe(): void
    {
        // Catégorie eBay : « Modèle » et « Style » interdits comme axe ; « Couleur » et « Taille » autorisés.
        $cat = [
            ['name' => 'Modèle', 'required' => false, 'mode' => 'FREE_TEXT', 'multiple' => false, 'variations' => false, 'values' => []],
            ['name' => 'Style', 'required' => false, 'mode' => 'FREE_TEXT', 'multiple' => false, 'variations' => false, 'values' => []],
            ['name' => 'Couleur', 'required' => false, 'mode' => 'FREE_TEXT', 'multiple' => false, 'variations' => true, 'values' => []],
            ['name' => 'Taille', 'required' => false, 'mode' => 'FREE_TEXT', 'multiple' => false, 'variations' => true, 'values' => []],
            ['name' => 'Département', 'required' => true, 'mode' => 'SELECTION_ONLY', 'multiple' => false, 'variations' => false, 'values' => ['Homme', 'Femme', 'Unisexe adulte', 'Garçons']],
        ];
        // Valeurs de couleur = Couleur ; de taille = Taille ; sinon nom libre « Option » ; axe hors liste ou autorisé = gardé.
        $this->assertSame(['Modèle' => 'Couleur', 'Taille' => 'Taille'], EbayListingBuilder::variationNames(['Modèle' => ['Blanc et bleu', 'Carreaux beiges'], 'Taille' => ['150 x 200 cm']], $cat));
        $this->assertSame(['Modèle' => 'Taille'], EbayListingBuilder::variationNames(['Modèle' => ['58,5 x 30 cm - Bleu', '64 x 38 cm - ES', 'Standard']], $cat));
        $this->assertSame(['Taille' => 'Taille', 'Style' => 'Option'], EbayListingBuilder::variationNames(['Taille' => ['150 x 200 cm'], 'Style' => ['Style 1', 'Style 2']], $cat));
        $this->assertSame(['Modèle' => 'Option', 'Style' => 'Variante', 'Horloge' => 'Horloge'], EbayListingBuilder::variationNames(['Modèle' => ['Avec poignée'], 'Style' => ['Style 1'], 'Horloge' => ['Avec', 'Sans']], $cat));
        // Catégorie inconnue, ou réponse eBay sans l'information : aucun renommage.
        $this->assertSame(['Modèle' => 'Modèle'], EbayListingBuilder::variationNames(['Modèle' => ['A']], null));
        $this->assertSame('Unisexe adulte', EbayListingBuilder::genericValue(['Homme', 'Femme', 'Unisexe adulte', 'Garçons']));
        $this->assertNull(EbayListingBuilder::genericValue(['Homme', 'Femme']));

        $product = $this->product(['name' => 'Parure de lit', 'price' => 50, 'stock' => 9, 'specs' => json_encode(['Modèle' => 'C80', 'Forme' => 'Rectangle', 'Matière' => 'Coton'])]);
        $this->variant($product, ['Modèle' => 'Blanc et bleu', 'Taille' => '150 x 200 cm'], null, 3);
        $this->variant($product, ['Modèle' => 'Gris', 'Taille' => '200 x 230 cm'], null, 4);
        $built = (new EbayListingBuilder)->build($this->shop, $this->account(), $product->fresh(), '37644', [$cat[4]], $cat);
        $body = $built['group']['body'];
        $this->assertSame([['name' => 'Couleur', 'values' => ['Blanc et bleu', 'Gris']], ['name' => 'Taille', 'values' => ['150 x 200 cm', '200 x 230 cm']]], $body['variesBy']['specifications']);
        // Groupe : ni l'axe d'origine (« Modèle » de la fiche), ni les axes envoyés (refus 25013).
        $this->assertArrayNotHasKey('Modèle', $body['aspects']);
        $this->assertArrayNotHasKey('Couleur', $body['aspects']);
        $this->assertArrayNotHasKey('Taille', $body['aspects']);
        $this->assertSame(['Coton'], $body['aspects']['Matière']);
        $this->assertSame(['Unisexe adulte'], $body['aspects']['Département']);
        $aspects = $built['items'][0]['inventory']['product']['aspects'];
        $this->assertSame(['Blanc et bleu'], $aspects['Couleur']);
        $this->assertSame(['150 x 200 cm'], $aspects['Taille']);
        $this->assertArrayNotHasKey('Modèle', $aspects);
        $this->assertSame([], $built['problems']);
    }

    public function test_stock_des_declinaisons_a_zero_et_stock_nul(): void
    {
        $account = $this->account();
        // Une déclinaison à 0, fiche à 50 (import AliExpress) : stock de la fiche.
        $p = $this->product(['name' => 'Lit coffre', 'price' => 300, 'stock' => 50]);
        $this->variant($p, [], null, 0);
        $built = (new EbayListingBuilder)->build($this->shop, $account, $p->fresh(), '175758');
        $this->assertSame(50, $built['items'][0]['quantity']);
        $this->assertSame(50, $built['items'][0]['offer']['availableQuantity']);
        // Une déclinaison en stock : les autres restent à 0.
        $m = $this->product(['name' => 'Couette', 'price' => 80, 'stock' => 50]);
        $this->variant($m, ['Taille' => '140'], null, 0);
        $this->variant($m, ['Taille' => '200'], null, 2);
        $this->assertSame([0, 2], array_column((new EbayListingBuilder)->build($this->shop, $account, $m->fresh(), '20460')['items'], 'quantity'));
        // Rien en stock nulle part : non envoyé (eBay refuse de publier à 0, 25004).
        $z = $this->product(['name' => 'Oreiller', 'price' => 30, 'stock' => 0]);
        $this->assertContains(EbayListingBuilder::NO_STOCK, (new EbayListingBuilder)->build($this->shop, $account, $z->fresh(), '20460')['problems']);
    }

    public function test_plafond_de_quantite_par_declinaison(): void
    {
        $conn = new EbayConnectionService(new EbayApiClient);
        $this->assertNull($conn->status($this->shop)['account']['max_quantity_per_sku']);
        $conn->saveSettings($this->shop, ['max_quantity_per_sku' => 3]);
        $account = $conn->account($this->shop);
        $this->assertSame(3, $account->maxQuantityPerSku());
        // Stock AliExpress 100 et 2 : 3 et 2 envoyés à eBay, offre comprise.
        $m = $this->product(['name' => 'Lit coffre LED', 'price' => 400, 'stock' => 100]);
        $this->variant($m, ['Taille' => '140x190'], null, 100);
        $this->variant($m, ['Taille' => '160x200'], null, 2);
        $items = (new EbayListingBuilder)->build($this->shop, $account, $m->fresh(), '175758')['items'];
        $this->assertSame([3, 2], array_column($items, 'quantity'));
        $this->assertSame([3, 2], array_map(static fn (array $i): int => $i['offer']['availableQuantity'], $items));
        // Repli sur le stock de la fiche (déclinaison à 0) : plafonné aussi.
        $p = $this->product(['name' => 'Sommier', 'price' => 200, 'stock' => 80]);
        $this->variant($p, [], null, 0);
        $this->assertSame(3, (new EbayListingBuilder)->build($this->shop, $account, $p->fresh(), '175758')['items'][0]['quantity']);
        // 0 = tout le stock.
        $conn->saveSettings($this->shop, ['max_quantity_per_sku' => 0]);
        $account = $conn->account($this->shop);
        $this->assertNull($account->maxQuantityPerSku());
        $this->assertSame(80, (new EbayListingBuilder)->build($this->shop, $account, $p->fresh(), '175758')['items'][0]['quantity']);
        $this->expectException(\InvalidArgumentException::class);
        $conn->saveSettings($this->shop, ['max_quantity_per_sku' => 5000]);
    }

    public function test_selection_ebay_prix_minimum_et_exclusion_a_la_main(): void
    {
        $conn = new EbayConnectionService(new EbayApiClient);
        $conn->saveSettings($this->shop, ['price_basis' => 'shop', 'price_markup_percent' => 0, 'min_price' => '100']);
        $account = $conn->account($this->shop);
        $this->assertSame(100.0, $account->minPrice());
        $this->assertSame(100.0, $conn->status($this->shop)['account']['min_price']);

        // Produit simple à 40 € : sous le seuil, retiré.
        $cheap = $this->product(['name' => 'Oreiller', 'price' => 40, 'stock' => 5]);
        $v = EbaySelection::verdict($this->shop, $account, $cheap->fresh());
        $this->assertTrue($v['excluded']);
        $this->assertSame(EbaySelection::REASON_BELOW, $v['reason']);
        $this->assertSame(40.0, $v['top_price']);

        // Déclinaisons à 90 et 120 € : la plus chère atteint le seuil, le produit part entier.
        $bed = $this->product(['name' => 'Lit', 'price' => 90, 'stock' => 5]);
        $this->variant($bed, ['Taille' => '140'], 90, 5);
        $this->variant($bed, ['Taille' => '160'], 120, 5);
        $this->assertFalse(EbaySelection::verdict($this->shop, $account, $bed->fresh())['excluded']);
        $this->assertSame([(int) $cheap->id], EbaySelection::belowIds($this->shop, $account));

        // « Pas sur eBay » posé à la main : retiré quel que soit le prix, et compté à part.
        $bed->forceFill(['ebay_excluded' => true])->save();
        $v = EbaySelection::verdict($this->shop, $account, $bed->fresh());
        $this->assertSame(EbaySelection::REASON_MANUAL, $v['reason']);
        $counts = EbaySelection::counts($this->shop, $account);
        $this->assertSame(['min_price' => 100.0, 'sellable' => 2, 'manually_excluded' => 1, 'below_min_price' => 1, 'sent' => 0], $counts);

        // Seuil à 0 : plus de seuil, seul le produit exclu à la main reste écarté.
        $conn->saveSettings($this->shop, ['min_price' => 0]);
        $account = $conn->account($this->shop);
        $this->assertNull($account->minPrice());
        $this->assertFalse(EbaySelection::verdict($this->shop, $account, $cheap->fresh())['excluded']);
        $this->expectException(\InvalidArgumentException::class);
        $conn->saveSettings($this->shop, ['min_price' => -5]);
    }

    public function test_un_produit_exclu_deja_en_ligne_est_retire_d_ebay(): void
    {
        $account = $this->account();
        $account->forceFill(['min_price' => 100])->save();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'ebay_category_name' => 'Maison', 'aspects' => []]);
        // Exclu à la main, déjà en ligne : retiré. Sous le prix minimum (40 € + 10 %), déjà en ligne : retiré.
        $manual = $this->product(['name' => 'Lit', 'price' => 300, 'stock' => 5, 'ebay_excluded' => true]);
        $cheap = $this->product(['name' => 'Oreiller', 'price' => 40, 'stock' => 5]);
        $never = $this->product(['name' => 'Masque', 'price' => 20, 'stock' => 5]);
        WebsiteEbayListing::query()->create(['website_id' => 9001, 'website_product_id' => $manual->id, 'sku' => 'CMW'.$manual->id, 'offer_id' => 'OF-M', 'status' => 'published', 'listing_id' => '1']);
        WebsiteEbayListing::query()->create(['website_id' => 9001, 'website_product_id' => $cheap->id, 'sku' => 'CMW'.$cheap->id, 'offer_id' => 'OF-C', 'status' => 'published', 'listing_id' => '2']);

        $this->fakeEbay();
        $r = $this->sync()->sync($this->shop, [$manual->id, $cheap->id, $never->id]);

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(3, $r['excluded']);
        $this->assertSame(2, $r['withdrawn']);
        $this->assertSame(0, $r['published']);
        $paths = array_map(static fn (array $c): string => $c['method'].' '.$c['path'], $this->calls);
        $this->assertContains('POST /sell/inventory/v1/offer/OF-M/withdraw', $paths);
        $this->assertContains('POST /sell/inventory/v1/offer/OF-C/withdraw', $paths);
        $this->assertNotContains('POST /sell/inventory/v1/bulk_create_or_replace_inventory_item', $paths);
        $this->assertSame('withdrawn', WebsiteEbayListing::query()->where('sku', 'CMW'.$cheap->id)->value('status'));
        $this->assertFalse(WebsiteEbayListing::query()->where('website_product_id', $never->id)->exists());
        $this->assertSame(EbaySelection::REASON_BELOW, EbaySelection::verdict($this->shop, $account->fresh(), $cheap->fresh())['reason']);
    }

    public function test_envoi_complet_contre_un_ebay_simule(): void
    {
        $account = $this->account();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'ebay_category_name' => 'Maison', 'aspects' => []]);
        $simple = $this->product(['name' => 'Masque de sommeil', 'price' => 19.9, 'stock' => 50]);
        $multi = $this->product(['name' => 'Couverture lestée', 'price' => 89, 'stock' => 10]);
        $this->variant($multi, ['Poids' => '7 kg'], null, 5);
        $this->variant($multi, ['Poids' => '9 kg'], 99, 5);
        $off = $this->product(['name' => 'Ancien produit', 'price' => 10, 'stock' => 1, 'is_active' => false]);
        WebsiteEbayListing::query()->create(['website_id' => 9001, 'website_product_id' => $off->id, 'sku' => 'CMW'.$off->id, 'offer_id' => 'OF-OLD', 'status' => 'published', 'listing_id' => '111']);

        $this->fakeEbay();
        $r = $this->sync()->sync($this->shop, [$simple->id, $multi->id, $off->id]);

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(2, $r['published']);
        $this->assertSame(1, $r['withdrawn']);
        $this->assertSame(0, $r['failed']);
        $paths = array_map(static fn (array $c): string => $c['method'].' '.$c['path'], $this->calls);
        $this->assertContains('POST /sell/inventory/v1/bulk_create_or_replace_inventory_item', $paths);
        $this->assertContains('PUT /sell/inventory/v1/inventory_item_group/CMWG'.$multi->id, $paths);
        $this->assertContains('POST /sell/inventory/v1/bulk_create_offer', $paths);
        $this->assertContains('POST /sell/inventory/v1/bulk_publish_offer', $paths);
        $this->assertContains('POST /sell/inventory/v1/offer/publish_by_inventory_item_group', $paths);
        $this->assertContains('POST /sell/inventory/v1/offer/OF-OLD/withdraw', $paths);

        $s = WebsiteEbayListing::query()->where('sku', 'CMW'.$simple->id)->first();
        $this->assertSame('published', $s->status);
        $this->assertSame('LIST-SIMPLE', $s->listing_id);
        $this->assertSame(21.89, $s->price); // 19,90 + 10 %
        $this->assertSame(2, WebsiteEbayListing::query()->where('website_product_id', $multi->id)->where('status', 'published')->where('listing_id', 'LIST-GROUP')->count());
        $this->assertSame('withdrawn', WebsiteEbayListing::query()->where('sku', 'CMW'.$off->id)->value('status'));
        $this->assertGreaterThanOrEqual(3, WebsiteEbayLog::query()->where('website_id', 9001)->count());
        $this->assertNotNull($account->fresh()->catalog_sent_at);

        // Prix et stock seuls : bulk_update_price_quantity, avec la majoration.
        WebsiteProduct::query()->whereKey($simple->id)->update(['price' => 25, 'stock' => 7]);
        $this->calls = [];
        $p = $this->sync()->syncPriceQuantity($this->shop, [$simple->id]);
        $this->assertSame(1, $p['updated']);
        $req = $this->calls[0]['body']['requests'][0];
        $this->assertSame(7, $req['shipToLocationAvailability']['quantity']);
        $this->assertSame('27.50', $req['offers'][0]['price']['value']);
    }

    public function test_declinaison_sortie_de_la_fiche_otee_de_l_annonce_avant_le_groupe(): void
    {
        $this->account();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'aspects' => []]);
        // Groupe en ligne à 3 déclinaisons ; la 3e est masquée (plus achetable) : eBay refusait le groupe (25604).
        $p = $this->product(['name' => 'Lit coffre', 'price' => 400, 'stock' => 10]);
        $this->variant($p, ['Couleur' => 'Gris'], null, 5);
        $this->variant($p, ['Couleur' => 'Beige'], null, 5);
        $this->variant($p, ['Couleur' => 'Noir'], null, 0);
        WebsiteProductVariant::query()->where('website_product_id', $p->id)->where('stock', 0)->toBase()->update(['is_visible' => false]);
        $ids = WebsiteProductVariant::query()->where('website_product_id', $p->id)->orderBy('id')->pluck('id')->all();
        foreach ($ids as $i => $vid) {
            WebsiteEbayListing::query()->create(['website_id' => 9001, 'website_product_id' => $p->id, 'variant_id' => $vid, 'sku' => 'CMW'.$p->id.'-V'.$vid, 'group_key' => 'CMWG'.$p->id, 'offer_id' => 'OF-'.$i, 'status' => 'published', 'listing_id' => 'LIST-GROUP']);
        }

        $this->fakeEbay();
        $r = $this->sync()->sync($this->shop, [$p->id]);

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(1, $r['published']);
        $paths = array_map(static fn (array $c): string => $c['method'].' '.$c['path'], $this->calls);
        $delete = array_search('DELETE /sell/inventory/v1/offer/OF-2', $paths, true);
        $group = array_search('PUT /sell/inventory/v1/inventory_item_group/CMWG'.$p->id, $paths, true);
        $this->assertIsInt($delete);
        $this->assertIsInt($group);
        $this->assertLessThan($group, $delete, 'l\'offre sortie est supprimée AVANT le renvoi du groupe');
        $this->assertNotContains('DELETE /sell/inventory/v1/offer/OF-0', $paths);
        $stale = WebsiteEbayListing::query()->where('sku', 'CMW'.$p->id.'-V'.$ids[2])->first();
        $this->assertSame('withdrawn', $stale->status);
        $this->assertNull($stale->offer_id);
        $this->assertSame(2, WebsiteEbayListing::query()->where('website_product_id', $p->id)->where('status', 'published')->count());
    }

    public function test_produit_devenu_simple_retire_son_ancien_groupe(): void
    {
        $this->account();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'aspects' => []]);
        $p = $this->product(['name' => 'Lit coffre', 'price' => 400, 'stock' => 10]);
        $this->variant($p, ['Couleur' => 'Gris'], null, 5);
        $this->variant($p, ['Couleur' => 'Noir'], null, 0);
        WebsiteProductVariant::query()->where('website_product_id', $p->id)->where('stock', 0)->toBase()->update(['is_visible' => false]);
        $ids = WebsiteProductVariant::query()->where('website_product_id', $p->id)->orderBy('id')->pluck('id')->all();
        foreach ($ids as $i => $vid) {
            WebsiteEbayListing::query()->create(['website_id' => 9001, 'website_product_id' => $p->id, 'variant_id' => $vid, 'sku' => 'CMW'.$p->id.'-V'.$vid, 'group_key' => 'CMWG'.$p->id, 'offer_id' => 'OF-'.$i, 'status' => 'published', 'listing_id' => 'LIST-GROUP']);
        }

        $this->fakeEbay();
        $r = $this->sync()->sync($this->shop, [$p->id]);

        $this->assertTrue($r['ok'], $r['error']);
        $paths = array_map(static fn (array $c): string => $c['method'].' '.$c['path'], $this->calls);
        $this->assertContains('POST /sell/inventory/v1/offer/withdraw_by_inventory_item_group', $paths);
        $this->assertContains('DELETE /sell/inventory/v1/inventory_item_group/CMWG'.$p->id, $paths);
        $this->assertContains('DELETE /sell/inventory/v1/offer/OF-1', $paths);
        $this->assertSame(1, $r['published']);
    }

    public function test_refus_d_ebay_ecrit_le_message_dans_le_journal(): void
    {
        $this->account();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'aspects' => []]);
        $p = $this->product(['name' => 'Oreiller', 'price' => 30, 'stock' => 3]);
        $this->fakeEbay(rejectInventory: true);
        $r = $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame(1, $r['failed']);
        $this->assertSame('error', WebsiteEbayListing::query()->where('sku', 'CMW'.$p->id)->value('status'));
        $this->assertStringContainsString('[25002] Titre trop long', (string) WebsiteEbayLog::query()->where('level', 'error')->value('message'));
    }

    public function test_stock_a_zero_d_une_annonce_en_ligne_part_a_ebay_puis_revient(): void
    {
        $p = $this->onlineSimple();
        WebsiteProduct::query()->whereKey($p->id)->update(['stock' => 0]);
        $this->calls = [];
        $r = $this->sync()->sync($this->shop, [$p->id]);

        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(['CMW'.$p->id => 0], $this->sentQuantities());
        $this->assertNotContains('/sell/inventory/v1/bulk_publish_offer', array_column($this->calls, 'path'));
        $row = $this->row($p);
        $this->assertSame(['published', 'LIST-SIMPLE', 0, null], [$row->status, $row->listing_id, $row->quantity, $row->last_error]);

        // Le stock remonte : l'observateur demande « prix et stock », ce qui suffit à remettre l'annonce en vente.
        $bus = new \Illuminate\Support\Testing\Fakes\BusFake(new \Illuminate\Bus\Dispatcher(Container::getInstance()));
        Container::getInstance()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
        EbaySyncObserver::flush();
        $p = $p->fresh();
        $p->forceFill(['stock' => 4])->saveQuietly();
        (new EbaySyncObserver)->saved($p);
        $jobs = $bus->dispatched(EbaySyncCatalogJob::class);
        $this->assertCount(1, $jobs);
        $this->assertSame('price_qty', $jobs->first()->mode);

        $this->calls = [];
        $this->assertSame(1, $this->sync()->syncPriceQuantity($this->shop, $jobs->first()->productIds)['updated']);
        $this->assertSame(['CMW'.$p->id => 4], $this->sentQuantities());
        $this->assertSame(4, $this->row($p)->quantity);
    }

    public function test_stock_a_zero_d_une_annonce_a_declinaisons(): void
    {
        $p = $this->onlineMulti();
        $ids = WebsiteProductVariant::query()->where('website_product_id', $p->id)->orderBy('id')->pluck('id')->all();
        // Tout est épuisé, et une déclinaison vient d'être masquée : elle est encore dans l'annonce en ligne.
        WebsiteProduct::query()->whereKey($p->id)->update(['stock' => 0]);
        WebsiteProductVariant::query()->where('website_product_id', $p->id)->toBase()->update(['stock' => 0]);
        WebsiteProductVariant::query()->whereKey($ids[2])->toBase()->update(['is_visible' => false]);
        $this->calls = [];
        $this->sync()->sync($this->shop, [$p->id]);

        $sku = static fn (int $id): string => 'CMW'.$p->id.'-V'.$id;
        $this->assertEquals([$sku($ids[0]) => 0, $sku($ids[1]) => 0, $sku($ids[2]) => 0], $this->sentQuantities());
        $this->assertSame(3, WebsiteEbayListing::query()->where('website_product_id', $p->id)->where('status', 'published')->where('listing_id', 'LIST-GROUP')->where('quantity', 0)->count());

        WebsiteProductVariant::query()->whereKey($ids[1])->toBase()->update(['stock' => 6]);
        $this->calls = [];
        $this->sync()->syncPriceQuantity($this->shop, [$p->id]);
        $this->assertEquals([$sku($ids[0]) => 0, $sku($ids[1]) => 6], $this->sentQuantities());
    }

    public function test_stock_a_zero_refuse_par_ebay_reste_suivi_et_repart(): void
    {
        $p = $this->onlineSimple();
        WebsiteProduct::query()->whereKey($p->id)->update(['stock' => 0]);
        $this->refuse = static fn (string $method, string $path): bool => str_ends_with($path, '/bulk_update_price_quantity');
        $r = $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame(1, $r['failed']);
        $row = $this->row($p);
        $this->assertSame(['error', 'LIST-SIMPLE'], [$row->status, $row->listing_id]);
        $this->assertStringContainsString('Erreur passagère', (string) $row->last_error);

        $this->refuse = null;
        $this->calls = [];
        $this->assertSame(1, $this->sync()->syncPriceQuantity($this->shop, [$p->id])['updated']);
        $this->assertSame(['CMW'.$p->id => 0], $this->sentQuantities());

        $this->calls = [];
        $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame(['CMW'.$p->id => 0], $this->sentQuantities());
        $this->assertSame(['published', null], [$this->row($p)->status, $this->row($p)->last_error]);
    }

    public function test_produit_jamais_publie_sans_stock_n_envoie_rien(): void
    {
        $this->shopReady();
        $p = $this->product(['name' => 'Masque de sommeil', 'price' => 19.9, 'stock' => 0]);
        $r = $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame(1, $r['skipped']);
        $this->assertSame([], array_filter($this->calls, static fn (array $c): bool => str_starts_with($c['path'], '/sell/')));
        $this->assertSame(['error', null], [$this->row($p)->status, $this->row($p)->listing_id]);
    }

    /** @return array<string, array{0: string, 1: string}> étape refusée : méthode, morceau du chemin */
    public static function etapesRefusees(): array
    {
        return [
            'article' => ['POST', '/bulk_create_or_replace_inventory_item'],
            'groupe' => ['PUT', '/inventory_item_group/'],
            'offre' => ['PUT', '/v1/offer/'],
            'publication' => ['POST', '/publish_by_inventory_item_group'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('etapesRefusees')]
    public function test_refus_passager_n_arrete_pas_l_envoi_du_stock(string $method, string $part): void
    {
        $p = $this->onlineMulti();
        $this->refuse = static fn (string $m, string $path): bool => $m === $method && str_contains($path, $part);
        $this->sync()->sync($this->shop, [$p->id]);
        $this->assertTrue(WebsiteEbayListing::query()->where('website_product_id', $p->id)->where('status', 'error')->where('listing_id', 'LIST-GROUP')->exists());

        $this->refuse = null;
        WebsiteProductVariant::query()->where('website_product_id', $p->id)->toBase()->update(['stock' => 1]);
        $this->calls = [];
        $this->assertSame(3, $this->sync()->syncPriceQuantity($this->shop, [$p->id])['updated']);
        $this->assertSame([1, 1, 1], array_values($this->sentQuantities()));
    }

    public function test_retrait_refuse_d_une_annonce_en_erreur_est_retente(): void
    {
        $p = $this->onlineSimple();
        WebsiteEbayListing::query()->update(['status' => 'error']); // refus passager d'un envoi précédent
        WebsiteProduct::query()->whereKey($p->id)->update(['is_active' => false]);
        $this->refuse = static fn (string $method, string $path): bool => str_ends_with($path, '/withdraw');
        $this->assertSame(0, $this->sync()->sync($this->shop, [$p->id])['withdrawn']);
        $this->assertSame(['error', 'LIST-SIMPLE'], [$this->row($p)->status, $this->row($p)->listing_id]);
        $this->assertContains((int) $p->id, $this->sync()->catalogProductIds($this->shop));

        $this->refuse = null;
        $this->assertSame(1, $this->sync()->sync($this->shop, [$p->id])['withdrawn']);
        $this->assertSame(['withdrawn', null], [$this->row($p)->status, $this->row($p)->listing_id]);
    }

    public function test_produit_sans_cout_dont_le_retrait_echoue_garde_son_annonce(): void
    {
        $p = $this->onlineSimple();
        WebsiteEbayAccount::query()->first()->forceFill(['price_basis' => 'cost'])->save();
        $this->refuse = static fn (string $method, string $path): bool => str_ends_with($path, '/withdraw');
        $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame(['error', 'LIST-SIMPLE'], [$this->row($p)->status, $this->row($p)->listing_id]);

        $this->refuse = null;
        $this->calls = [];
        $this->sync()->syncPriceQuantity($this->shop, [$p->id]);
        $this->assertContains('/sell/inventory/v1/offer/OF-CMW'.$p->id.'/withdraw', array_column($this->calls, 'path'));
        $this->assertNull($this->row($p)->listing_id);
    }

    private function shopReady(): void
    {
        $this->account();
        WebsiteEbayCategoryMap::query()->create(['website_id' => 9001, 'website_product_category_id' => 0, 'ebay_category_id' => '20460', 'aspects' => []]);
        $this->fakeEbay();
    }

    private function onlineSimple(): WebsiteProduct
    {
        $this->shopReady();
        $p = $this->product(['name' => 'Masque de sommeil', 'price' => 19.9, 'stock' => 5]);
        $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame('published', $this->row($p)->status);

        return $p;
    }

    private function onlineMulti(): WebsiteProduct
    {
        $this->shopReady();
        $p = $this->product(['name' => 'Couverture lestée', 'price' => 89, 'stock' => 10]);
        foreach (['5 kg', '7 kg', '9 kg'] as $weight) {
            $this->variant($p, ['Poids' => $weight], null, 5);
        }
        $this->sync()->sync($this->shop, [$p->id]);
        $this->assertSame(3, WebsiteEbayListing::query()->where('website_product_id', $p->id)->where('status', 'published')->count());

        return $p;
    }

    private function row(WebsiteProduct $p): WebsiteEbayListing
    {
        return WebsiteEbayListing::query()->where('sku', 'CMW'.$p->id)->firstOrFail();
    }

    /** @return array<string, int> quantités envoyées par `bulk_update_price_quantity`, par SKU */
    private function sentQuantities(): array
    {
        $out = [];
        foreach ($this->calls as $c) {
            foreach (str_ends_with($c['path'], '/bulk_update_price_quantity') ? $c['body']['requests'] : [] as $q) {
                $this->assertSame($q['shipToLocationAvailability']['quantity'], $q['offers'][0]['availableQuantity']);
                $out[$q['sku']] = $q['offers'][0]['availableQuantity'];
            }
        }

        return $out;
    }

    public function test_transporteurs_services_et_erreurs(): void
    {
        $this->assertSame('Colissimo', EbayOrderSync::carrierCode('La Poste Colissimo'));
        $this->assertSame('YunExpress', EbayOrderSync::carrierCode('YunExpress'));
        $this->assertSame('Other', EbayOrderSync::carrierCode('Transporteur inconnu'));
        $xml = '<?xml version="1.0"?><GeteBayDetailsResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Success</Ack>'
            .'<ShippingServiceDetails><ShippingService>FR_A</ShippingService><Description>Service A</Description><ValidForSellingFlow>true</ValidForSellingFlow></ShippingServiceDetails>'
            .'<ShippingServiceDetails><ShippingService>FR_INT</ShippingService><InternationalService>true</InternationalService><ValidForSellingFlow>true</ValidForSellingFlow></ShippingServiceDetails>'
            .'<ShippingServiceDetails><ShippingService>FR_OLD</ShippingService><ValidForSellingFlow>false</ValidForSellingFlow></ShippingServiceDetails>'
            .'</GeteBayDetailsResponse>';
        $this->assertSame([['code' => 'FR_A', 'label' => 'Service A', 'carrier' => '']], EbayApiClient::parseShippingServices($xml)['services']);
        $this->assertSame('[25002] Titre trop long (text=x)', EbayApiClient::errorText(['errors' => [['errorId' => 25002, 'message' => 'Titre trop long', 'parameters' => [['name' => 'text', 'value' => 'x']]]]]));
    }

    private function sync(): EbayCatalogSync
    {
        $client = new EbayApiClient;
        $conn = new EbayConnectionService($client);

        return new EbayCatalogSync($client, $conn, new EbayAccountSetupService($client, $conn), new EbayTaxonomyService($client, $conn), new EbayListingBuilder);
    }

    private function account(): WebsiteEbayAccount
    {
        return WebsiteEbayAccount::query()->create([
            'website_id' => 9001, 'environment' => 'sandbox', 'client_id' => 'App-ID', 'client_secret' => 'secret', 'ru_name' => 'Ru',
            'access_token' => 'ACCESS', 'refresh_token' => 'REFRESH', 'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addYear(),
            'price_markup_percent' => 10, 'handling_time_days' => 3, 'ship_from_country' => 'FR', 'ship_from_postal_code' => '75001',
            'merchant_location_key' => 'LOC', 'payment_policy_id' => 'PAY', 'return_policy_id' => 'RET', 'fulfillment_policy_id' => 'FUL',
            'setup_at' => now(), 'auto_sync' => true,
        ]);
    }

    /** @param  array<string, mixed>  $attrs */
    private function product(array $attrs): WebsiteProduct
    {
        $id = (int) WebsiteProduct::query()->insertGetId($attrs + [
            'website_id' => 9001, 'description' => '<p>Belle fiche</p><script>alert(1)</script>', 'images' => json_encode(['https://cdn.example.test/a.jpg']),
            'is_active' => true,
        ]);

        return WebsiteProduct::query()->find($id);
    }

    /** @param  array<string, string>  $options */
    private function variant(WebsiteProduct $p, array $options, ?float $price, int $stock): void
    {
        WebsiteProductVariant::query()->insert(['website_product_id' => $p->id, 'options' => json_encode($options), 'price' => $price, 'stock' => $stock, 'is_visible' => true]);
    }

    private function fakeEbay(bool $rejectInventory = false): void
    {
        $this->http->fake(function (HttpRequest $request) use ($rejectInventory) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $body = json_decode((string) $request->body(), true) ?: [];
            $this->calls[] = ['method' => $request->method(), 'path' => $path, 'body' => $body];
            if (str_starts_with($path, '/sell/')) {
                $this->assertSame('Bearer ACCESS', $request->header('Authorization')[0] ?? null);
            }

            if ($this->refuse !== null && ($this->refuse)($request->method(), $path)) {
                return HttpFactory::response(['errors' => [['errorId' => 25001, 'message' => 'Erreur passagère']]], 400);
            }

            return match (true) {
                str_ends_with($path, '/bulk_create_or_replace_inventory_item') => HttpFactory::response(['responses' => array_map(
                    static fn (array $r): array => $rejectInventory
                        ? ['statusCode' => 400, 'sku' => $r['sku'], 'errors' => [['errorId' => 25002, 'message' => 'Titre trop long']]]
                        : ['statusCode' => 200, 'sku' => $r['sku']],
                    $body['requests'] ?? [],
                )], 207),
                str_contains($path, '/inventory_item_group/') => HttpFactory::response('', 204),
                $request->method() === 'DELETE' && str_contains($path, '/offer/') => HttpFactory::response('', 204),
                $request->method() === 'PUT' && str_contains($path, '/offer/') => HttpFactory::response('', 204),
                str_ends_with($path, '/publish') => HttpFactory::response(['listingId' => 'LIST-SIMPLE'], 200),
                str_ends_with($path, '/withdraw_by_inventory_item_group') => HttpFactory::response(['listingId' => 'LIST-GROUP'], 200),
                $request->method() === 'GET' && str_ends_with($path, '/offer') => HttpFactory::response(['offers' => []], 200),
                str_ends_with($path, '/bulk_create_offer') => HttpFactory::response(['responses' => array_map(
                    static fn (array $r): array => ['statusCode' => 201, 'sku' => $r['sku'], 'offerId' => 'OF-'.$r['sku']],
                    $body['requests'] ?? [],
                )], 207),
                str_ends_with($path, '/bulk_publish_offer') => HttpFactory::response(['responses' => array_map(
                    static fn (array $r): array => ['statusCode' => 200, 'offerId' => $r['offerId'], 'listingId' => 'LIST-SIMPLE'],
                    $body['requests'] ?? [],
                )], 200),
                str_ends_with($path, '/publish_by_inventory_item_group') => HttpFactory::response(['listingId' => 'LIST-GROUP'], 200),
                str_ends_with($path, '/withdraw') => HttpFactory::response(['listingId' => '111'], 200),
                str_ends_with($path, '/bulk_update_price_quantity') => HttpFactory::response(['responses' => array_map(
                    static fn (array $r): array => ['statusCode' => 200, 'sku' => $r['sku'], 'offerId' => $r['offers'][0]['offerId']],
                    $body['requests'] ?? [],
                )], 200),
                default => HttpFactory::response(['errors' => [['message' => 'inattendu '.$path]]], 500),
            };
        });
    }
}
