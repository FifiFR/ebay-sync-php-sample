<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayListing;
use Modules\CreateMyWebsite\Models\WebsiteProduct;

/**
 * ⭐ QUI PART SUR EBAY — la sélection des produits envoyés, calquée sur celle du flux Google Merchant
 * ({@see \Modules\CreateMyWebsite\Support\Merchant\MerchantMargin}), 22/11/2026.
 *
 * Deux règles, et elles ne dépublient JAMAIS le produit de la boutique :
 *
 *  1. `website_products.ebay_excluded` : « pas sur eBay », posé à la main sur la fiche, en lot depuis la liste des
 *     produits ou par `products_bulk_set_ebay_excluded`. Miroir de `merchant_excluded`.
 *  2. `website_ebay_accounts.min_price` : prix minimum eBay de la boutique (€ TTC). Un produit dont AUCUNE déclinaison
 *     n'atteint ce prix eBay calculé ({@see EbayListingBuilder::skuPrice()}) ne part pas. Le seuil se lit sur la
 *     déclinaison la PLUS CHÈRE : un produit reste sur eBay si au moins une déclinaison l'atteint, et il y part
 *     entier (toutes ses déclinaisons, une seule annonce). Même niveau que Merchant, qui juge la fiche et non la
 *     déclinaison. Retirer seulement les déclinaisons sous le seuil demanderait de recomposer le groupe eBay et de
 *     retirer des SKU un par un : écarté.
 *
 * Un produit dont le prix eBay est INCONNU (mode « cost » sans coût fournisseur) n'est pas jugé par le seuil : il est
 * déjà refusé par l'envoi avec son propre motif ({@see EbayListingBuilder::NO_COST}). Même décision que Merchant, où
 * une marge inconnue n'est pas une marge nulle.
 *
 * 🔴 SOURCE UNIQUE : l'envoi ({@see EbayCatalogSync::sync()}), la synchro prix et stock, l'écran de la fiche, le filtre
 * `ebay` de la liste ({@see \Modules\CreateMyWebsite\Support\ProductFilters}) et les outils MCP passent tous par
 * {@see self::verdict()}. Un produit exclu et déjà en ligne est RETIRÉ d'eBay par le même chemin que les produits
 * désactivés ({@see EbayCatalogSync::withdrawProduct()}).
 */
final class EbaySelection
{
    /** Retiré à la main sur la fiche. */
    public const REASON_MANUAL = 'manual';

    /** Prix eBay de la déclinaison la plus chère sous le prix minimum de la boutique. */
    public const REASON_BELOW = 'below_min_price';

    /**
     * Prix eBay calculé MAINTENANT pour chaque SKU du produit, avec la même découpe que l'envoi (produit simple ou
     * déclinaisons achetables, 250 au plus).
     *
     * @return list<array<string, mixed>> sku, variant_id, label, puis les champs de {@see EbayListingBuilder::skuPrice()}
     */
    public static function pricing(Website $website, WebsiteEbayAccount $account, WebsiteProduct $product): array
    {
        $variants = $product->purchasableVariants()->take(EbayListingBuilder::MAX_VARIATIONS)->values();
        $out = [];
        foreach ($variants->count() >= 2 ? $variants->all() : [$variants->first()] as $v) {
            $label = '';
            if ($v !== null && $variants->count() >= 2) {
                $parts = [];
                foreach ((array) ($v->options ?? []) as $axis => $value) {
                    if (trim((string) $value) !== '') {
                        $parts[] = trim((string) $value);
                    }
                }
                $label = $parts !== [] ? implode(' / ', $parts) : '#'.(int) $v->id;
            }
            $out[] = [
                'sku' => EbayListingBuilder::sku((int) $product->id, $v !== null ? (int) $v->id : null),
                'variant_id' => $v !== null ? (int) $v->id : null,
                'label' => $label,
            ] + EbayListingBuilder::skuPrice($website, $account, $product, $v);
        }

        return $out;
    }

    /** Prix eBay de la déclinaison la plus chère, ou null si aucun prix n'est connu. @param  list<array<string, mixed>>  $pricing */
    public static function topPrice(array $pricing): ?float
    {
        $prices = array_values(array_filter(array_map(static fn (array $p): ?float => isset($p['price']) && $p['price'] !== null ? (float) $p['price'] : null, $pricing), static fn (?float $p): bool => $p !== null));

        return $prices === [] ? null : max($prices);
    }

    /**
     * Le produit part-il sur eBay ? `excluded` vrai = non, `reason` dit pourquoi.
     *
     * @param  list<array<string, mixed>>|null  $pricing  déjà calculé (sinon calculé ici quand un seuil est posé)
     * @return array{excluded: bool, reason: string|null, message: string|null, min_price: float|null, top_price: float|null}
     */
    public static function verdict(Website $website, ?WebsiteEbayAccount $account, WebsiteProduct $product, ?array $pricing = null): array
    {
        $min = $account?->minPrice();
        $out = ['excluded' => false, 'reason' => null, 'message' => null, 'min_price' => $min, 'top_price' => null];
        if ((bool) ($product->ebay_excluded ?? false)) {
            return array_merge($out, ['excluded' => true, 'reason' => self::REASON_MANUAL, 'message' => 'Retiré d\'eBay à la main sur la fiche : le produit reste en vente sur la boutique.']);
        }
        if ($account === null || $min === null) {
            return $out;
        }
        $top = self::topPrice($pricing ?? self::pricing($website, $account, $product));
        $out['top_price'] = $top;
        if ($top !== null && $top < $min) {
            return array_merge($out, [
                'excluded' => true,
                'reason' => self::REASON_BELOW,
                'message' => 'Sous le prix minimum eBay de la boutique : '.self::money($top).' € (déclinaison la plus chère) pour '.self::money($min).' € exigés. Le produit reste en vente sur la boutique.',
            ]);
        }

        return $out;
    }

    /**
     * Produits en vente (actifs, non archivés) que le prix minimum retire d'eBay. Calcul en PHP : le prix eBay dépend
     * du coût fournisseur, des frais d'import et de la TVA ; il n'a pas d'équivalent SQL.
     *
     * @return list<int>
     */
    public static function belowIds(Website $website, ?WebsiteEbayAccount $account): array
    {
        if ($account === null || $account->minPrice() === null) {
            return [];
        }
        $ids = [];
        WebsiteProduct::query()->where('website_id', $website->id)->where('is_active', true)->whereNull('archived_at')
            ->where(static fn ($q) => $q->whereNull('ebay_excluded')->orWhere('ebay_excluded', false))
            ->with('variants')->orderBy('id')
            ->chunk(100, static function ($products) use ($website, $account, &$ids): void {
                foreach ($products as $product) {
                    $product->setRelation('website', $website);
                    if (EbayListingBuilder::sellable($product) && self::verdict($website, $account, $product)['reason'] === self::REASON_BELOW) {
                        $ids[] = (int) $product->id;
                    }
                }
            });

        return $ids;
    }

    /**
     * Compteurs de la sélection, sur les produits en vente : retirés à la main, retirés par le prix minimum.
     *
     * @return array{min_price: float|null, sellable: int, manually_excluded: int, below_min_price: int, sent: int}
     */
    public static function counts(Website $website, ?WebsiteEbayAccount $account): array
    {
        $base = static fn () => WebsiteProduct::query()->where('website_id', $website->id)->where('is_active', true)->whereNull('archived_at');
        $sellable = (int) $base()->count();
        $manual = (int) $base()->where('ebay_excluded', true)->count();
        $below = count(self::belowIds($website, $account));

        return [
            'min_price' => $account?->minPrice(),
            'sellable' => $sellable,
            'manually_excluded' => $manual,
            'below_min_price' => $below,
            // Produits que « Tout envoyer » mettrait en vente (avant les refus d'eBay et les produits sans coût).
            'sent' => max(0, $sellable - $manual - $below),
        ];
    }

    /**
     * Produits à renvoyer après un changement du prix minimum : ceux en ligne que le seuil retire désormais, et ceux
     * retirés d'eBay qui repassent au-dessus. Le job d'envoi relit tout au moment où il tourne.
     *
     * @return list<int>
     */
    public static function reconcileIds(Website $website, WebsiteEbayAccount $account): array
    {
        $listed = WebsiteEbayListing::query()->where('website_id', $website->id)
            ->whereIn('status', [WebsiteEbayListing::STATUS_PUBLISHED, WebsiteEbayListing::STATUS_SENT, WebsiteEbayListing::STATUS_WITHDRAWN])
            ->distinct()->pluck('website_product_id')->map(static fn ($id): int => (int) $id)->all();
        if ($listed === []) {
            return [];
        }
        $online = WebsiteEbayListing::query()->where('website_id', $website->id)
            ->whereIn('status', [WebsiteEbayListing::STATUS_PUBLISHED, WebsiteEbayListing::STATUS_SENT])
            ->distinct()->pluck('website_product_id')->map(static fn ($id): int => (int) $id)->all();
        $out = [];
        $products = WebsiteProduct::query()->where('website_id', $website->id)->whereIn('id', $listed)->with('variants')->get();
        foreach ($products as $product) {
            $product->setRelation('website', $website);
            if (! EbayListingBuilder::sellable($product)) {
                continue;
            }
            $excluded = self::verdict($website, $account, $product)['excluded'];
            $isOnline = in_array((int) $product->id, $online, true);
            if ($excluded === $isOnline) {
                $out[] = (int) $product->id;
            }
        }

        return $out;
    }

    /**
     * « Pas sur eBay » en lot (liste des produits, `products_bulk_set_ebay_excluded`). La mise à jour en masse ne passe
     * pas par l'observateur : les produits qui ont une ligne eBay sont donc renvoyés ici (retrait ou republication)
     * quand la synchro automatique est allumée ; sinon au prochain « Tout envoyer ».
     *
     * @param  list<int>  $productIds
     * @return array{updated: int, resync_jobs: int, resync_products: int}
     */
    public static function setExcluded(Website $website, array $productIds, bool $excluded): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['updated' => 0, 'resync_jobs' => 0, 'resync_products' => 0];
        }
        $updated = (int) WebsiteProduct::query()->where('website_id', $website->id)->whereIn('id', $ids)->update(['ebay_excluded' => $excluded, 'updated_at' => now()]);
        $jobs = 0;
        $listed = [];
        $account = WebsiteEbayAccount::query()->where('website_id', $website->id)->first();
        if ($updated > 0 && $account !== null && (bool) $account->auto_sync && $account->isConnected()) {
            $listed = WebsiteEbayListing::query()->where('website_id', $website->id)->whereIn('website_product_id', $ids)
                ->distinct()->pluck('website_product_id')->map(static fn ($id): int => (int) $id)->all();
            if ($listed !== []) {
                $jobs = \Modules\CreateMyWebsite\Jobs\EbaySyncCatalogJob::dispatchChunks((int) $website->id, $listed);
            }
        }

        return ['updated' => $updated, 'resync_jobs' => $jobs, 'resync_products' => count($listed)];
    }

    /**
     * Le bloc eBay de la fiche produit : état, exclusion et prix eBay par déclinaison.
     *
     * @return array<string, mixed>
     */
    public static function panel(Website $website, WebsiteProduct $product): array
    {
        $account = WebsiteEbayAccount::query()->where('website_id', $website->id)->first();
        $listings = WebsiteEbayListing::query()->where('website_id', $website->id)->where('website_product_id', $product->id)->orderBy('sku')->get();
        $pricing = $account !== null ? self::pricing($website, $account, $product) : [];
        $verdict = self::verdict($website, $account, $product, $pricing);

        $status = null;
        foreach ([WebsiteEbayListing::STATUS_PUBLISHED, WebsiteEbayListing::STATUS_ERROR, WebsiteEbayListing::STATUS_SENT, WebsiteEbayListing::STATUS_WITHDRAWN, WebsiteEbayListing::STATUS_PENDING] as $s) {
            if ($listings->contains('status', $s)) {
                $status = $s;
                break;
            }
        }
        $sent = $listings->keyBy('sku');
        foreach ($pricing as $i => $p) {
            $l = $sent->get($p['sku']);
            $pricing[$i]['listing_status'] = $l?->status;
            $pricing[$i]['sent_price'] = $l?->price !== null ? (float) $l->price : null;
        }

        return [
            'connected' => $account !== null && $account->isConnected(),
            'configured' => $account !== null,
            'price_basis' => $account?->priceBasis(),
            'auto_sync' => (bool) ($account?->auto_sync ?? false),
            'status' => $status,
            'listing_id' => $listings->firstWhere('listing_id', '!=', null)?->listing_id,
            'last_error' => $listings->firstWhere('status', WebsiteEbayListing::STATUS_ERROR)?->last_error,
            'sellable' => EbayListingBuilder::sellable($product),
            'verdict' => $verdict,
            'pricing' => $pricing,
        ];
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, ',', ' ');
    }
}
