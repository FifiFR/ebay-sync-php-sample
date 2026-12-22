<?php

namespace Modules\CreateMyWebsite\Observers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Modules\CreateMyWebsite\Jobs\EbayPushTrackingJob;
use Modules\CreateMyWebsite\Jobs\EbaySyncCatalogJob;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayListing;
use Modules\CreateMyWebsite\Models\WebsiteOrder;
use Modules\CreateMyWebsite\Models\WebsiteProduct;
use Modules\CreateMyWebsite\Models\WebsiteProductVariant;

/**
 * Garde eBay à jour quand la boutique change, par n'importe quel chemin (écran, MCP, import, synchro fournisseur) :
 *
 *  - produit DÉJÀ sur eBay dont le prix ou le stock change : prix et stock renvoyés (`bulk_update_price_quantity`) ;
 *  - produit désactivé, archivé, réactivé, renommé, description ou photos changées, « pas sur eBay » coché ou décoché
 *    (`ebay_excluded`) : renvoi complet (retrait ou republication) ; un prix qui passe sous le prix minimum eBay
 *    retire l'annonce au renvoi des prix ({@see \Modules\CreateMyWebsite\Services\Ebay\EbaySelection}) ;
 *  - commande venue d'eBay qui reçoit un numéro de suivi : suivi transmis à eBay.
 *
 * Seulement pour une boutique dont le compte eBay est connecté avec la synchro automatique allumée. Les changements
 * d'une minute sont regroupés en un seul envoi (le job relit l'état au moment où il tourne). Un produit jamais
 * envoyé n'est pas publié ici : c'est « Tout envoyer » (ou `ebay_catalog_send`) qui le met en vente.
 */
class EbaySyncObserver
{
    private const DEBOUNCE_SECONDS = 60;

    /** @var array<int, array{on: bool, at: int}> boutique → compte eBay en synchro automatique (mémo du processus) */
    private static array $autoSync = [];

    public function saved(Model $model): void
    {
        try {
            match (true) {
                $model instanceof WebsiteProduct => $this->product($model),
                $model instanceof WebsiteProductVariant => $this->variant($model),
                $model instanceof WebsiteOrder => $this->order($model),
                default => null,
            };
        } catch (\Throwable) {
            // Jamais une sauvegarde de la boutique ne doit tomber à cause d'eBay.
        }
    }

    private function product(WebsiteProduct $p): void
    {
        $full = $p->wasChanged(['is_active', 'archived_at', 'gift_only', 'name', 'description', 'images', 'ebay_excluded']);
        $priceQty = $p->wasChanged(['price', 'sale_price', 'stock']);
        if (! $full && ! $priceQty) {
            return;
        }
        $this->queue((int) $p->website_id, (int) $p->id, $full ? 'full' : 'price_qty');
    }

    private function variant(WebsiteProductVariant $v): void
    {
        $full = $v->wasChanged(['is_visible', 'options', 'image']) || $v->wasRecentlyCreated;
        $priceQty = $v->wasChanged(['price', 'sale_price', 'stock']);
        if (! $full && ! $priceQty) {
            return;
        }
        $product = WebsiteProduct::query()->select(['id', 'website_id'])->find($v->website_product_id);
        if ($product !== null) {
            $this->queue((int) $product->website_id, (int) $product->id, $full ? 'full' : 'price_qty');
        }
    }

    private function order(WebsiteOrder $o): void
    {
        if ((string) $o->getAttribute('sales_channel') !== 'ebay' || ! $o->wasChanged('tracking_number') || trim((string) $o->tracking_number) === '') {
            return;
        }
        EbayPushTrackingJob::dispatch((int) $o->id);
    }

    private function queue(int $websiteId, int $productId, string $mode): void
    {
        if (! $this->autoSync($websiteId)) {
            return;
        }
        if (! WebsiteEbayListing::query()->where('website_id', $websiteId)->where('website_product_id', $productId)->exists()) {
            return;
        }
        // Un renvoi complet couvre aussi prix et stock : il prend la place d'un « price_qty » en attente.
        if (! Cache::add('ebay_sync:'.$productId.':'.$mode, 1, self::DEBOUNCE_SECONDS)) {
            return;
        }
        EbaySyncCatalogJob::dispatch($websiteId, [$productId], $mode)->delay(now()->addSeconds(self::DEBOUNCE_SECONDS));
    }

    private function autoSync(int $websiteId): bool
    {
        // Mémo de 5 minutes : un worker de file vit des heures, un compte connecté entre-temps doit être vu.
        $memo = self::$autoSync[$websiteId] ?? null;
        if ($memo === null || $memo['at'] < time() - 300) {
            $account = WebsiteEbayAccount::query()->where('website_id', $websiteId)->first();
            $memo = ['on' => $account !== null && (bool) $account->auto_sync && $account->isConnected(), 'at' => time()];
            self::$autoSync[$websiteId] = $memo;
        }

        return $memo['on'];
    }

    /** Oublie le mémo (réglage changé dans le même processus, tests). */
    public static function flush(): void
    {
        self::$autoSync = [];
    }
}
