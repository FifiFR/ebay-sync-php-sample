<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Illuminate\Support\Collection;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayListing;
use Modules\CreateMyWebsite\Models\WebsiteProduct;

/**
 * Envoi du catalogue d'une boutique sur son compte eBay (Inventory API), par lots de 25 :
 *
 *   1. `bulk_create_or_replace_inventory_item` : un article par SKU (produit simple ou déclinaison) ;
 *   2. `inventory_item_group` : un groupe par produit à déclinaisons (axes = `variesBy`) ;
 *   3. `bulk_create_offer` pour les SKU sans offre (une offre existante est relue par SKU), `PUT offer` sinon ;
 *   4. `bulk_publish_offer` (produits simples) et `publish_by_inventory_item_group` (déclinaisons).
 *
 * Un produit désactivé, archivé ou réservé au cadeau voit son annonce RETIRÉE (`withdraw`). Même chose pour un produit
 * que la SÉLECTION eBay écarte ({@see EbaySelection} : « pas sur eBay » posé sur la fiche, ou prix eBay sous le prix
 * minimum de la boutique) : jamais publié, et retiré s'il était en ligne, sans toucher à sa mise en vente sur la
 * boutique. Prix et stock
 * seuls : `bulk_update_price_quantity` ({@see self::syncPriceQuantity()}). Chaque étape écrit le journal par
 * produit : envoyé, publié, refusé avec le message d'eBay.
 *
 * Prix eBay en mode « coût fournisseur + marge » ({@see EbayListingBuilder::skuPrice()}) : un produit dont un SKU
 * n'a pas de coût fournisseur n'est PAS envoyé ; ses SKU passent en `error` avec le motif, et une annonce déjà en
 * ligne est retirée (aucun prix inventé, aucun ancien prix laissé en vente).
 */
class EbayCatalogSync
{
    public function __construct(
        private readonly EbayApiClient $client,
        private readonly EbayConnectionService $connections,
        private readonly EbayAccountSetupService $setup,
        private readonly EbayTaxonomyService $taxonomy,
        private readonly EbayListingBuilder $builder,
    ) {}

    /**
     * Identifiants des produits à envoyer pour « Tout envoyer » : tout le catalogue en vente, plus les
     * produits retirés de la vente qui ont encore une annonce (pour la retirer).
     *
     * @return list<int>
     */
    public function catalogProductIds(Website $website): array
    {
        $sellable = WebsiteProduct::query()->where('website_id', $website->id)->where('is_active', true)->whereNull('archived_at')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $listed = WebsiteEbayListing::query()->where('website_id', $website->id)->onEbay()->distinct()->pluck('website_product_id')->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_unique([...$sellable, ...$listed]));
    }

    /**
     * Envoie (ou retire) les produits donnés.
     *
     * @param  list<int>  $productIds
     * @return array{ok: bool, error: string, sent: int, published: int, withdrawn: int, failed: int, skipped: int, excluded: int}
     */
    public function sync(Website $website, array $productIds): array
    {
        $out = ['ok' => false, 'error' => '', 'sent' => 0, 'published' => 0, 'withdrawn' => 0, 'failed' => 0, 'skipped' => 0, 'excluded' => 0];
        // Autorisations de la boutique (10/12/2026) : case « Envoi des annonces eBay ».
        if (($refusal = app(\Modules\CreateMyWebsite\Services\Permissions\ShopPermissions::class)->refusal($website, \Modules\CreateMyWebsite\Support\Permissions\PermissionCatalog::EBAY_SYNC)) !== null) {
            $out['error'] = $refusal;

            return $out;
        }
        [$account, $token, $error] = $this->ready($website);
        if ($account === null || $token === null) {
            $out['error'] = $error;

            return $out;
        }

        $products = WebsiteProduct::query()->where('website_id', $website->id)->whereIn('id', $productIds)->with('variants')->orderBy('id')->get();

        $toSell = [];
        foreach ($products as $product) {
            if (! EbayListingBuilder::sellable($product)) {
                $out['withdrawn'] += $this->withdrawProduct($website, $account, $token, $product) ? 1 : 0;

                continue;
            }
            // Sélection eBay : « pas sur eBay » ou sous le prix minimum.
            if ($this->excluded($website, $account, $token, $product)) {
                $out['excluded']++;
                $out['withdrawn'] += $this->lastWithdrawn ? 1 : 0;

                continue;
            }
            $map = $this->taxonomy->categoryFor($website, $product);
            if ($map === null) {
                $this->fail($website, $product, null, 'category', 'Aucune catégorie eBay : choisissez-en une pour sa catégorie CMW dans l\'écran eBay Sync.');
                $out['failed']++;

                continue;
            }
            // Produit à déclinaisons : tous les attributs de la catégorie (cache 24 h), pour renommer un axe interdit.
            $catAspects = null;
            if ($product->purchasableVariants()->count() >= 2) {
                $a = $this->taxonomy->aspects($website, (string) $map->ebay_category_id);
                $catAspects = $a['ok'] ? $a['aspects'] : null;
            }
            $built = $this->builder->build($website, $account, $product, (string) $map->ebay_category_id, (array) ($map->aspects ?? []), $catAspects);
            if ($built['refused'] !== null) {
                $this->refuse($website, $account, $token, $product, $built, (string) $map->ebay_category_id);
                $out['skipped']++;

                continue;
            }
            // Annonce déjà en ligne dont le stock est épuisé : la quantité 0 part chez eBay, sinon elle resterait en
            // vente avec son ancienne quantité.
            if (in_array(EbayListingBuilder::NO_STOCK, $built['problems'], true) && ($sent = $this->sendZeroStock($website, $account, $token, $product)) !== null) {
                $out[$sent ? 'skipped' : 'failed']++;

                continue;
            }
            if (array_intersect(['aucune photo : eBay exige au moins une photo', 'prix nul', EbayListingBuilder::NO_STOCK], $built['problems']) !== []) {
                $reason = 'Non envoyé : '.implode(', ', $built['problems']).'.';
                // Motif visible dans « État par produit » (sinon l'ancienne erreur eBay y restait affichée).
                foreach ($built['items'] as $item) {
                    $this->saveListing($website, $item + ['category' => (string) $map->ebay_category_id], ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => mb_substr($reason, 0, 1000)]);
                }
                $this->fail($website, $product, null, 'inventory', $reason);
                $out['skipped']++;

                continue;
            }
            if ($built['problems'] !== []) {
                EbayJournal::write((int) $website->id, 'inventory', 'warning', 'À vérifier : '.implode(', ', $built['problems']).'.', (int) $product->id);
            }
            $toSell[(int) $product->id] = ['product' => $product, 'built' => $built, 'category' => (string) $map->ebay_category_id];
        }

        // Jeton relu après la préparation (catégories, attributs) qui peut durer de longues minutes.
        $token = $this->connections->accessToken($account) ?? $token;

        // 1. Articles d'inventaire, par lots de 25 SKU.
        $items = [];
        foreach ($toSell as $pid => $entry) {
            foreach ($entry['built']['items'] as $item) {
                $items[$item['sku']] = $item + ['category' => $entry['category']];
            }
        }
        $failedProducts = [];
        foreach (array_chunk($items, EbayConfig::BULK_SIZE, true) as $chunk) {
            $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/bulk_create_or_replace_inventory_item', [
                'requests' => array_values(array_map(static fn (array $i): array => $i['inventory'], $chunk)),
            ]);
            $bySku = $this->responsesBySku($r, array_keys($chunk));
            foreach ($chunk as $sku => $item) {
                $res = $bySku[$sku];
                if (! $res['ok']) {
                    $failedProducts[$item['product_id']] = true;
                    $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => $res['error']]);
                    $this->fail($website, null, $item, 'inventory', 'Article refusé par eBay : '.$res['error']);
                }
            }
        }

        // 2. Groupes des produits à déclinaisons. Une déclinaison sortie de la fiche (plus achetable) est d'abord ôtée
        // de l'annonce eBay en ligne : sinon eBay refuse le groupe (25604 « Converting active listing from Multi-SKU
        // to single SKU is not allowed », constaté le 01/12/2026).
        foreach ($toSell as $pid => $entry) {
            if (isset($failedProducts[$pid])) {
                continue;
            }
            $stale = $this->dropStaleVariations($website, $account, $token, $entry['product'], $entry['built']);
            if ($stale !== '') {
                $failedProducts[$pid] = true;
                $this->fail($website, $entry['product'], null, 'group', 'Déclinaison sortie de la fiche non retirée d\'eBay : '.$stale);

                continue;
            }
            $group = $entry['built']['group'];
            if ($group === null) {
                continue;
            }
            $r = $this->client->call($account, $token, 'PUT', '/sell/inventory/v1/inventory_item_group/'.rawurlencode($group['key']), $group['body']);
            if (! $r['ok']) {
                $failedProducts[$pid] = true;
                foreach ($entry['built']['items'] as $item) {
                    $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => $r['error']]);
                }
                $this->fail($website, $entry['product'], null, 'group', 'Groupe de déclinaisons refusé par eBay : '.$r['error']);
            }
        }

        // 3. Offres : création des nouvelles par lots, mise à jour des existantes.
        $offerIds = [];
        $create = [];
        foreach ($items as $sku => $item) {
            if (isset($failedProducts[$item['product_id']])) {
                continue;
            }
            $existing = WebsiteEbayListing::query()->where('website_id', $website->id)->where('sku', $sku)->value('offer_id');
            if ($existing) {
                $u = $this->client->call($account, $token, 'PUT', '/sell/inventory/v1/offer/'.rawurlencode((string) $existing), $item['offer']);
                if (! $u['ok']) {
                    $failedProducts[$item['product_id']] = true;
                    $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_ERROR, 'offer_id' => (string) $existing, 'last_error' => $u['error']]);
                    $this->fail($website, null, $item, 'offer', 'Offre refusée par eBay : '.$u['error']);

                    continue;
                }
                $offerIds[$sku] = (string) $existing;
            } else {
                $create[$sku] = $item;
            }
        }
        foreach (array_chunk($create, EbayConfig::BULK_SIZE, true) as $chunk) {
            $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/bulk_create_offer', [
                'requests' => array_values(array_map(static fn (array $i): array => $i['offer'], $chunk)),
            ]);
            $bySku = $this->responsesBySku($r, array_keys($chunk));
            foreach ($chunk as $sku => $item) {
                $res = $bySku[$sku];
                $id = (string) ($res['data']['offerId'] ?? '');
                if ($id === '') {
                    // L'offre existe déjà chez eBay (envoi d'un autre outil, ligne perdue) : relue par son SKU, puis mise à jour.
                    $id = (string) ($this->findOfferId($account, $token, $sku) ?? '');
                    if ($id !== '' && ! $this->client->call($account, $token, 'PUT', '/sell/inventory/v1/offer/'.rawurlencode($id), $item['offer'])['ok']) {
                        $id = '';
                    }
                }
                if ($id === '') {
                    $failedProducts[$item['product_id']] = true;
                    $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => $res['error'] ?: 'offre non créée']);
                    $this->fail($website, null, $item, 'offer', 'Offre refusée par eBay : '.($res['error'] ?: 'offre non créée'));

                    continue;
                }
                $offerIds[$sku] = $id;
            }
        }
        foreach ($items as $sku => $item) {
            if (isset($offerIds[$sku]) && ! isset($failedProducts[$item['product_id']])) {
                $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_SENT, 'offer_id' => $offerIds[$sku], 'last_error' => null, 'sent_at' => now()]);
            }
        }

        // 4. Publication.
        $single = [];
        foreach ($toSell as $pid => $entry) {
            if (isset($failedProducts[$pid])) {
                $out['failed']++;

                continue;
            }
            $out['sent']++;
            if ($entry['built']['group'] !== null) {
                $key = $entry['built']['group']['key'];
                $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/offer/publish_by_inventory_item_group', [
                    'inventoryItemGroupKey' => $key,
                    'marketplaceId' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE),
                ]);
                $listingId = (string) ($r['data']['listingId'] ?? '');
                foreach ($entry['built']['items'] as $item) {
                    $this->saveListing($website, $item, $r['ok'] && $listingId !== ''
                        ? ['status' => WebsiteEbayListing::STATUS_PUBLISHED, 'listing_id' => $listingId, 'published_at' => now(), 'last_error' => null, 'synced_at' => now()]
                        : ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => $r['error'] ?: 'publication refusée']);
                }
                if ($r['ok'] && $listingId !== '') {
                    $out['published']++;
                    EbayJournal::write((int) $website->id, 'publish', 'success', 'Publié sur eBay avec '.count($entry['built']['items']).' déclinaisons (annonce '.$listingId.').', $pid, $key);
                } else {
                    $out['failed']++;
                    $out['sent']--;
                    $this->fail($website, $entry['product'], null, 'publish', 'Publication refusée par eBay : '.($r['error'] ?: 'sans message'));
                }
            } else {
                foreach ($entry['built']['items'] as $item) {
                    $single[$item['sku']] = $item;
                }
            }
        }
        foreach (array_chunk($single, EbayConfig::BULK_SIZE, true) as $chunk) {
            $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/bulk_publish_offer', [
                'requests' => array_values(array_map(static fn (string $sku): array => ['offerId' => $offerIds[$sku]], array_keys($chunk))),
            ]);
            $byOffer = [];
            foreach ((array) ($r['data']['responses'] ?? []) as $resp) {
                if (is_array($resp) && isset($resp['offerId'])) {
                    $byOffer[(string) $resp['offerId']] = $resp;
                }
            }
            foreach ($chunk as $sku => $item) {
                $resp = $byOffer[$offerIds[$sku]] ?? null;
                $listingId = is_array($resp) ? (string) ($resp['listingId'] ?? '') : '';
                $okLine = is_array($resp) && (int) ($resp['statusCode'] ?? 0) < 300 && $listingId !== '';
                if ($okLine) {
                    $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_PUBLISHED, 'listing_id' => $listingId, 'published_at' => now(), 'last_error' => null, 'synced_at' => now()]);
                    $out['published']++;
                    EbayJournal::write((int) $website->id, 'publish', 'success', 'Publié sur eBay (annonce '.$listingId.', '.number_format($item['price'], 2, ',', ' ').' €, stock '.$item['quantity'].').', $item['product_id'], $sku);
                } else {
                    $err = is_array($resp) ? EbayApiClient::errorText($resp) : ($r['error'] ?: 'publication refusée');
                    $this->saveListing($website, $item, ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => $err]);
                    $out['failed']++;
                    $out['sent']--;
                    $this->fail($website, null, $item, 'publish', 'Publication refusée par eBay : '.$err);
                }
            }
        }

        $account->forceFill(['catalog_sent_at' => now()])->save();
        EbayJournal::prune((int) $website->id);
        $out['ok'] = true;

        return $out;
    }

    /**
     * Prix et stock seuls (`bulk_update_price_quantity`) pour des produits déjà sur eBay. Un produit retiré
     * de la vente est retiré d'eBay.
     *
     * @param  list<int>  $productIds
     * @return array{ok: bool, error: string, updated: int, withdrawn: int, failed: int, excluded: int}
     */
    public function syncPriceQuantity(Website $website, array $productIds): array
    {
        $out = ['ok' => false, 'error' => '', 'updated' => 0, 'withdrawn' => 0, 'failed' => 0, 'excluded' => 0];
        if (($refusal = app(\Modules\CreateMyWebsite\Services\Permissions\ShopPermissions::class)->refusal($website, \Modules\CreateMyWebsite\Support\Permissions\PermissionCatalog::EBAY_SYNC)) !== null) {
            $out['error'] = $refusal;

            return $out;
        }
        [$account, $token, $error] = $this->ready($website, false);
        if ($account === null || $token === null) {
            $out['error'] = $error;

            return $out;
        }
        $listings = WebsiteEbayListing::query()->where('website_id', $website->id)->whereIn('website_product_id', $productIds)
            ->whereNotNull('offer_id')->onEbay()->get()->keyBy('sku');
        if ($listings->isEmpty()) {
            $out['ok'] = true;

            return $out;
        }
        $products = WebsiteProduct::query()->where('website_id', $website->id)->whereIn('id', $listings->pluck('website_product_id')->unique()->all())->with('variants')->get();
        $requests = [];
        $meta = [];
        foreach ($products as $product) {
            if (! EbayListingBuilder::sellable($product)) {
                $out['withdrawn'] += $this->withdrawProduct($website, $account, $token, $product) ? 1 : 0;

                continue;
            }
            // Un prix qui passe sous le prix minimum eBay retire l'annonce (même chemin que l'envoi complet).
            if ($this->excluded($website, $account, $token, $product)) {
                $out['excluded']++;
                $out['withdrawn'] += $this->lastWithdrawn ? 1 : 0;

                continue;
            }
            $built = $this->builder->build($website, $account, $product, (string) ($listings->firstWhere('website_product_id', $product->id)?->ebay_category_id ?? '0'));
            if ($built['refused'] !== null) {
                $this->refuse($website, $account, $token, $product, $built, null);
                $out['failed']++;

                continue;
            }
            foreach ($built['items'] as $item) {
                $listing = $listings->get($item['sku']);
                if ($listing === null) {
                    continue;
                }
                $requests[$item['sku']] = [
                    'sku' => $item['sku'],
                    'shipToLocationAvailability' => ['quantity' => $item['quantity']],
                    'offers' => [[
                        'offerId' => (string) $listing->offer_id,
                        'availableQuantity' => $item['quantity'],
                        'price' => ['value' => number_format($item['price'], 2, '.', ''), 'currency' => (string) ($account->currency ?: EbayConfig::CURRENCY)],
                    ]],
                ];
                $meta[$item['sku']] = $item;
            }
        }
        foreach (array_chunk($requests, EbayConfig::BULK_SIZE, true) as $chunk) {
            $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/bulk_update_price_quantity', ['requests' => array_values($chunk)]);
            $bySku = $this->responsesBySku($r, array_keys($chunk));
            foreach ($chunk as $sku => $req) {
                $item = $meta[$sku];
                if ($bySku[$sku]['ok']) {
                    $out['updated']++;
                    $this->saveListing($website, $item, ['synced_at' => now()]);
                    EbayJournal::write((int) $website->id, 'price_qty', 'info', 'Prix '.number_format($item['price'], 2, ',', ' ').' € et stock '.$item['quantity'].' envoyés à eBay.', $item['product_id'], $sku);
                } else {
                    $out['failed']++;
                    $this->fail($website, null, $item, 'price_qty', 'Prix et stock refusés par eBay : '.$bySku[$sku]['error']);
                }
            }
        }
        $out['ok'] = true;

        return $out;
    }

    /**
     * Stock épuisé : quantité 0 pour chaque SKU en ligne du produit, y compris une déclinaison sortie de la fiche.
     * eBay garde l'annonce, masquée et non achetable ; elle revient en vente par {@see self::syncPriceQuantity()}
     * dès que le stock remonte. Refus d'eBay : ligne en `error` avec son `listing_id`, donc renvoyée au passage suivant.
     *
     * @return bool|null null = rien en ligne pour ce produit, sinon vrai si eBay a tout accepté
     */
    private function sendZeroStock(Website $website, WebsiteEbayAccount $account, string $token, WebsiteProduct $product): ?bool
    {
        $live = WebsiteEbayListing::query()->where('website_id', $website->id)->where('website_product_id', $product->id)
            ->whereNotNull('offer_id')->get()->filter(static fn (WebsiteEbayListing $l): bool => $l->isLive())->keyBy('sku');
        if ($live->isEmpty()) {
            return null;
        }
        $ok = true;
        foreach ($live->chunk(EbayConfig::BULK_SIZE) as $chunk) {
            $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/bulk_update_price_quantity', [
                'requests' => $chunk->map(static fn (WebsiteEbayListing $l): array => [
                    'sku' => (string) $l->sku,
                    'shipToLocationAvailability' => ['quantity' => 0],
                    'offers' => [['offerId' => (string) $l->offer_id, 'availableQuantity' => 0]],
                ])->values()->all(),
            ]);
            $bySku = $this->responsesBySku($r, $chunk->keys()->all());
            foreach ($chunk as $sku => $listing) {
                if ($bySku[$sku]['ok']) {
                    $listing->forceFill(['status' => WebsiteEbayListing::STATUS_PUBLISHED, 'quantity' => 0, 'last_error' => null, 'synced_at' => now()])->save();
                    EbayJournal::write((int) $website->id, 'price_qty', 'info', 'Stock épuisé : quantité 0 envoyée à eBay, l\'annonce n\'est plus achetable.', (int) $product->id, (string) $sku);

                    continue;
                }
                $ok = false;
                $message = 'Stock à 0 refusé par eBay, annonce encore en vente : '.$bySku[$sku]['error'];
                $listing->forceFill(['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => mb_substr($message, 0, 1000)])->save();
                $this->fail($website, $product, ['sku' => (string) $sku], 'price_qty', $message);
            }
        }

        return $ok;
    }

    /**
     * Produit refusé avant envoi (mode « cost » sans coût fournisseur) : annonce existante retirée, chaque SKU en
     * `error` avec le motif (visible dans « État par produit »), une ligne au journal. Retrait refusé par eBay :
     * `listing_id` est gardé, le retrait est retenté au passage suivant.
     *
     * @param  array{items: list<array<string, mixed>>, refused: string|null}  $built
     */
    private function refuse(Website $website, WebsiteEbayAccount $account, string $token, WebsiteProduct $product, array $built, ?string $category): void
    {
        $live = WebsiteEbayListing::query()->where('website_id', $website->id)->where('website_product_id', $product->id)->get()
            ->contains(static fn (WebsiteEbayListing $l): bool => $l->isLive());
        $stillOnline = $live && ! $this->withdrawProduct($website, $account, $token, $product);
        foreach ($built['items'] as $item) {
            $this->saveListing($website, $item + ['category' => $category], ['status' => WebsiteEbayListing::STATUS_ERROR, 'last_error' => (string) $built['refused']] + ($stillOnline ? [] : ['listing_id' => null]));
        }
        $this->fail($website, $product, null, 'price', (string) $built['refused']);
    }

    /**
     * Prix eBay calculé MAINTENANT pour les produits en vente qui n'ont encore aucune ligne eBay (écran, avant
     * « Tout envoyer ») : une ligne par SKU, statut `pending` (prix connu) ou `error` (refusé, motif).
     *
     * @return list<array{sku: string, product_id: int, name: string, status: string, price: float|null, price_ht: float|null, cost_ht: float|null, error: string|null}>
     */
    public function pricePreview(Website $website, int $limit = 300): array
    {
        $account = $this->connections->account($website);
        if ($account === null) {
            return [];
        }
        $listed = WebsiteEbayListing::query()->where('website_id', $website->id)->distinct()->pluck('website_product_id')->map(static fn ($id): int => (int) $id)->all();
        $products = WebsiteProduct::query()->where('website_id', $website->id)->where('is_active', true)->whereNull('archived_at')
            ->whereNotIn('id', $listed)->with(['variants', 'website'])->orderBy('id')->limit($limit)->get();
        $rows = [];
        foreach ($products as $product) {
            if (! EbayListingBuilder::sellable($product) || EbaySelection::verdict($website, $account, $product)['excluded']) {
                continue;
            }
            $variants = $product->purchasableVariants()->take(EbayListingBuilder::MAX_VARIATIONS)->values();
            $units = $variants->count() >= 2 ? $variants->all() : [$variants->first()];
            foreach ($units as $v) {
                $p = EbayListingBuilder::skuPrice($website, $account, $product, $v);
                $rows[] = [
                    'sku' => EbayListingBuilder::sku((int) $product->id, $v !== null ? (int) $v->id : null),
                    'product_id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'status' => $p['price'] === null ? WebsiteEbayListing::STATUS_ERROR : WebsiteEbayListing::STATUS_PENDING,
                    'price' => $p['price'],
                    'price_ht' => $p['price_ht'],
                    'cost_ht' => $p['cost_ht'],
                    'error' => $p['error'],
                    'pricing' => $p,
                ];
            }
            if (count($rows) >= $limit) {
                break;
            }
        }

        return array_slice($rows, 0, $limit);
    }

    /** Vrai quand le dernier {@see self::excluded()} a réellement retiré une annonce d'eBay. */
    private bool $lastWithdrawn = false;

    /**
     * Sélection eBay ({@see EbaySelection::verdict()}) : produit écarté = annonce retirée s'il en a une, ligne au
     * journal sinon. Rend true si le produit ne doit PAS partir.
     */
    private function excluded(Website $website, WebsiteEbayAccount $account, string $token, WebsiteProduct $product): bool
    {
        $this->lastWithdrawn = false;
        $verdict = EbaySelection::verdict($website, $account, $product);
        if (! $verdict['excluded']) {
            return false;
        }
        $message = (string) $verdict['message'];
        $this->lastWithdrawn = $this->withdrawProduct($website, $account, $token, $product, 'Annonce retirée d\'eBay. '.$message);
        if (! $this->lastWithdrawn) {
            EbayJournal::write((int) $website->id, 'selection', 'info', 'Non envoyé : '.$message, (int) $product->id);
        }

        return true;
    }

    /**
     * Ôte de l'annonce eBay les déclinaisons qui ne sont plus dans la fiche (stock nul, masquées, supprimées).
     * Produit encore à déclinaisons : l'offre de chaque SKU sorti est supprimée (DELETE offer), ce qui l'enlève de
     * l'annonce multi-déclinaisons en ligne. Produit devenu simple alors que son annonce était un groupe : le groupe
     * est retiré puis supprimé, l'offre restante repart seule. Rend '' si tout va bien, sinon le refus d'eBay.
     *
     * @param  array{group: array<string, mixed>|null, items: list<array<string, mixed>>}  $built
     */
    private function dropStaleVariations(Website $website, WebsiteEbayAccount $account, string $token, WebsiteProduct $product, array $built): string
    {
        $keep = array_map(static fn (array $i): string => (string) $i['sku'], $built['items']);
        $rows = WebsiteEbayListing::query()->where('website_id', $website->id)->where('website_product_id', $product->id)
            ->where('status', '!=', WebsiteEbayListing::STATUS_WITHDRAWN)->get();

        // Devenu simple : l'ancien groupe en ligne est retiré puis supprimé.
        $oldGroup = $rows->firstWhere('group_key', '!=', null)?->group_key;
        if ($built['group'] === null && $oldGroup !== null) {
            $w = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/offer/withdraw_by_inventory_item_group', [
                'inventoryItemGroupKey' => (string) $oldGroup,
                'marketplaceId' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE),
            ]);
            $d = $this->client->call($account, $token, 'DELETE', '/sell/inventory/v1/inventory_item_group/'.rawurlencode((string) $oldGroup));
            if (! $w['ok'] && ! $d['ok']) {
                return $w['error'];
            }
            WebsiteEbayListing::query()->whereIn('id', $rows->pluck('id'))->update(['group_key' => null, 'listing_id' => null, 'updated_at' => now()]);
            EbayJournal::write((int) $website->id, 'group', 'info', 'Annonce à déclinaisons retirée : le produit n\'a plus qu\'une déclinaison en vente, il repart en annonce simple.', (int) $product->id, (string) $oldGroup);
        }

        foreach ($rows as $row) {
            if (in_array((string) $row->sku, $keep, true) || (string) $row->offer_id === '') {
                continue;
            }
            $r = $this->client->call($account, $token, 'DELETE', '/sell/inventory/v1/offer/'.rawurlencode((string) $row->offer_id));
            if (! $r['ok'] && ($r['status'] ?? 0) !== 404) {
                return $r['error'];
            }
            $row->forceFill(['status' => WebsiteEbayListing::STATUS_WITHDRAWN, 'offer_id' => null, 'listing_id' => null, 'last_error' => null, 'synced_at' => now()])->save();
            EbayJournal::write((int) $website->id, 'withdraw', 'info', 'Déclinaison ôtée de l\'annonce eBay : elle n\'est plus en vente sur la boutique.', (int) $product->id, (string) $row->sku);
        }

        return '';
    }

    /**
     * Retire l'annonce eBay d'un produit (groupe ou offre simple). Rend true si quelque chose a été retiré.
     *
     * @param  string|null  $reason  ligne du journal (null = produit désactivé ou archivé)
     */
    public function withdrawProduct(Website $website, WebsiteEbayAccount $account, string $token, WebsiteProduct $product, ?string $reason = null): bool
    {
        if (! app(\Modules\CreateMyWebsite\Services\Permissions\ShopPermissions::class)->allows($website, \Modules\CreateMyWebsite\Support\Permissions\PermissionCatalog::EBAY_SYNC)) {
            return false;
        }
        $listings = WebsiteEbayListing::query()->where('website_id', $website->id)->where('website_product_id', $product->id)
            ->whereIn('status', [WebsiteEbayListing::STATUS_PUBLISHED, WebsiteEbayListing::STATUS_SENT, WebsiteEbayListing::STATUS_ERROR])->get();
        if ($listings->isEmpty()) {
            return false;
        }
        $done = false;
        $groupKey = $listings->firstWhere('group_key', '!=', null)?->group_key;
        if ($groupKey !== null) {
            $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/offer/withdraw_by_inventory_item_group', [
                'inventoryItemGroupKey' => $groupKey,
                'marketplaceId' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE),
            ]);
            $done = $r['ok'] || ! $listings->contains(static fn (WebsiteEbayListing $l): bool => $l->isLive());
            $error = $r['ok'] ? '' : $r['error'];
        } else {
            $error = '';
            foreach ($listings->whereNotNull('offer_id') as $l) {
                $r = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/offer/'.rawurlencode((string) $l->offer_id).'/withdraw');
                $done = $done || $r['ok'] || ! $l->isLive();
                $error = $r['ok'] ? $error : $r['error'];
            }
        }
        if ($done) {
            WebsiteEbayListing::query()->whereIn('id', $listings->pluck('id'))->update(['status' => WebsiteEbayListing::STATUS_WITHDRAWN, 'listing_id' => null, 'synced_at' => now(), 'updated_at' => now()]);
            EbayJournal::write((int) $website->id, 'withdraw', 'info', $reason ?? 'Annonce retirée d\'eBay : produit désactivé ou archivé dans la boutique.', (int) $product->id);
        } else {
            EbayJournal::write((int) $website->id, 'withdraw', 'error', 'Retrait refusé par eBay : '.$error, (int) $product->id);
        }

        return $done;
    }

    /**
     * État eBay d'un produit : ses SKU et les dernières lignes de son journal.
     *
     * @return array<string, mixed>
     */
    public function productStatus(Website $website, int $productId): array
    {
        $pricing = [];
        $account = $this->connections->account($website);
        $product = WebsiteProduct::query()->where('website_id', $website->id)->with(['variants', 'website'])->find($productId);
        $selection = $product !== null ? EbaySelection::verdict($website, $account, $product) + ['ebay_excluded' => (bool) ($product->ebay_excluded ?? false)] : null;
        if ($account !== null && $product !== null) {
            $variants = $product->purchasableVariants()->take(EbayListingBuilder::MAX_VARIATIONS)->values();
            foreach ($variants->count() >= 2 ? $variants->all() : [$variants->first()] as $v) {
                $pricing[] = ['sku' => EbayListingBuilder::sku($productId, $v !== null ? (int) $v->id : null)] + EbayListingBuilder::skuPrice($website, $account, $product, $v);
            }
        }

        return [
            'product_id' => $productId,
            'price_basis' => $account?->priceBasis(),
            // Sélection eBay : exclu à la main (`manual`) ou sous le prix minimum (`below_min_price`), et pourquoi.
            'selection' => $selection,
            'pricing' => $pricing,
            'listings' => WebsiteEbayListing::query()->where('website_id', $website->id)->where('website_product_id', $productId)->orderBy('sku')->get()->map(static fn (WebsiteEbayListing $l): array => $l->summary())->values()->all(),
            'journal' => \Modules\CreateMyWebsite\Models\WebsiteEbayLog::query()->where('website_id', $website->id)->where('website_product_id', $productId)->orderByDesc('id')->limit(30)->get()->map(static fn ($l): array => $l->summary())->values()->all(),
        ];
    }

    /**
     * Prix eBay calculé maintenant pour des SKU déjà envoyés (écran « État par produit »).
     *
     * @param  list<int>  $productIds
     * @return array<string, array<string, mixed>> par SKU
     */
    public function pricingBySku(Website $website, array $productIds): array
    {
        $account = $this->connections->account($website);
        if ($account === null || $productIds === []) {
            return [];
        }
        $out = [];
        $products = WebsiteProduct::query()->where('website_id', $website->id)->whereIn('id', $productIds)->with(['variants', 'website'])->get();
        foreach ($products as $product) {
            $variants = $product->purchasableVariants()->take(EbayListingBuilder::MAX_VARIATIONS)->values();
            foreach ($variants->count() >= 2 ? $variants->all() : [$variants->first()] as $v) {
                $out[EbayListingBuilder::sku((int) $product->id, $v !== null ? (int) $v->id : null)] = EbayListingBuilder::skuPrice($website, $account, $product, $v);
            }
        }

        return $out;
    }

    /**
     * Compteurs de l'écran : SKU par statut et produits par statut (le pire statut de ses SKU).
     *
     * @return array<string, int>
     */
    public function counts(Website $website): array
    {
        $out = array_fill_keys(WebsiteEbayListing::STATUSES, 0);
        foreach (WebsiteEbayListing::query()->where('website_id', $website->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $out[(string) $status] = (int) $n;
        }

        return $out;
    }

    /**
     * Compte prêt à vendre : connecté, jeton valable, politiques et emplacement créés.
     *
     * @return array{0: WebsiteEbayAccount|null, 1: string|null, 2: string}
     */
    private function ready(Website $website, bool $requireSetup = true): array
    {
        $account = $this->connections->account($website);
        if ($account === null || ! $account->appConfigured()) {
            return [null, null, 'app_not_configured'];
        }
        $token = $this->connections->accessToken($account);
        if ($token === null) {
            return [$account, null, 'not_connected'];
        }
        if ($requireSetup && ! $this->setup->ensureReady($website, $account)) {
            return [$account, null, 'setup_failed: '.(string) $account->fresh()?->error];
        }
        $account->refresh();

        return [$account, $token, ''];
    }

    private function findOfferId(WebsiteEbayAccount $account, string $token, string $sku): ?string
    {
        $r = $this->client->call($account, $token, 'GET', '/sell/inventory/v1/offer', null, ['sku' => $sku, 'marketplace_id' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE)]);
        foreach ((array) ($r['data']['offers'] ?? []) as $offer) {
            if (is_array($offer) && ($offer['offerId'] ?? '') !== '') {
                return (string) $offer['offerId'];
            }
        }

        return null;
    }

    /**
     * Réponses ligne à ligne d'un appel bulk, par SKU. Appel entier refusé : chaque SKU porte son erreur.
     *
     * @param  array{ok: bool, status: int, data: array<string, mixed>, error: string}  $r
     * @param  list<string>  $skus
     * @return array<string, array{ok: bool, error: string, data: array<string, mixed>}>
     */
    private function responsesBySku(array $r, array $skus): array
    {
        $out = [];
        foreach ((array) ($r['data']['responses'] ?? []) as $resp) {
            if (is_array($resp) && isset($resp['sku'])) {
                $code = (int) ($resp['statusCode'] ?? 0);
                $out[(string) $resp['sku']] = ['ok' => $code >= 200 && $code < 300, 'error' => $code >= 200 && $code < 300 ? '' : EbayApiClient::errorText($resp), 'data' => $resp];
            }
        }
        foreach ($skus as $sku) {
            $out[$sku] ??= ['ok' => false, 'error' => $r['ok'] ? 'pas de réponse d\'eBay pour ce SKU' : $r['error'], 'data' => []];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $item  @param  array<string, mixed>  $values */
    private function saveListing(Website $website, array $item, array $values): void
    {
        $attrs = $values + [
            'website_product_id' => (int) $item['product_id'],
            'website_product_variant_id' => $item['variant_id'],
            'group_key' => $item['group_key'],
            'price' => $item['price'],
            'quantity' => $item['quantity'],
        ];
        // Les étapes d'offre et de publication relisent les SKU sans leur catégorie : ne pas effacer celle posée à
        // l'envoi de l'article (la colonne restait vide, 14/11/2026).
        if (($item['category'] ?? '') !== '') {
            $attrs['ebay_category_id'] = (string) $item['category'];
        }
        WebsiteEbayListing::query()->updateOrCreate(['website_id' => (int) $website->id, 'sku' => (string) $item['sku']], $attrs);
    }

    /** @param  array<string, mixed>|null  $item */
    private function fail(Website $website, ?WebsiteProduct $product, ?array $item, string $action, string $message): void
    {
        $productId = $product !== null ? (int) $product->id : (int) ($item['product_id'] ?? 0);
        EbayJournal::write((int) $website->id, $action, 'error', $message, $productId > 0 ? $productId : null, $item['sku'] ?? null);
    }

    /** @return Collection<int, WebsiteEbayListing> */
    public function listings(Website $website, ?string $status = null, int $limit = 500): Collection
    {
        $q = WebsiteEbayListing::query()->where('website_id', $website->id);
        if ($status !== null && in_array($status, WebsiteEbayListing::STATUSES, true)) {
            $q->where('status', $status);
        }

        return $q->orderByDesc('updated_at')->limit($limit)->get();
    }
}
