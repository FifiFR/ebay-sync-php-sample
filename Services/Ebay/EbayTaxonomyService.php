<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayCategoryMap;
use Modules\CreateMyWebsite\Models\WebsiteEbayProductCategory;
use Modules\CreateMyWebsite\Models\WebsiteProduct;
use Modules\CreateMyWebsite\Models\WebsiteProductCategory;

/**
 * Catégories eBay (Taxonomy API, jeton d'application) : suggestion par produit, attributs obligatoires d'une
 * catégorie, et la correspondance catégorie CMW vers catégorie eBay de la boutique (mémorisée, modifiable).
 *
 * Ordre de décision d'une catégorie pour un produit ({@see self::categoryFor()}) : la catégorie fixée à la main pour
 * CE produit ({@see WebsiteEbayProductCategory}), puis la correspondance de sa catégorie CMW si le marchand l'a posée, puis la première suggestion d'eBay sur le nom DU PRODUIT (propre à
 * chaque produit, jamais mémorisée pour sa catégorie CMW), puis la catégorie eBay par défaut (ligne 0).
 */
class EbayTaxonomyService
{
    public function __construct(
        private readonly EbayApiClient $client,
        private readonly EbayConnectionService $connections,
    ) {}

    /**
     * Suggestions de catégories eBay pour un texte (nom de produit).
     *
     * @return array{ok: bool, error: string, suggestions: list<array{category_id: string, name: string, path: string}>}
     */
    public function suggest(Website $website, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['ok' => false, 'error' => 'empty_query', 'suggestions' => []];
        }
        [$account, $token, $tree] = $this->context($website);
        if ($token === null || $tree === null) {
            return ['ok' => false, 'error' => 'not_configured', 'suggestions' => []];
        }
        $r = $this->client->call($account, $token, 'GET', '/commerce/taxonomy/v1/category_tree/'.rawurlencode($tree).'/get_category_suggestions', null, ['q' => mb_substr($query, 0, 350)]);
        if (! $r['ok']) {
            return ['ok' => false, 'error' => $r['error'], 'suggestions' => []];
        }
        $out = [];
        foreach ((array) ($r['data']['categorySuggestions'] ?? []) as $s) {
            $cat = is_array($s) ? (array) ($s['category'] ?? []) : [];
            if (($cat['categoryId'] ?? '') === '') {
                continue;
            }
            $ancestors = array_reverse(array_map(static fn ($a): string => is_array($a) ? (string) ($a['categoryName'] ?? '') : '', (array) ($s['categoryTreeNodeAncestors'] ?? [])));
            $out[] = [
                'category_id' => (string) $cat['categoryId'],
                'name' => (string) ($cat['categoryName'] ?? ''),
                'path' => implode(' > ', array_filter([...$ancestors, (string) ($cat['categoryName'] ?? '')])),
            ];
        }

        return ['ok' => true, 'error' => '', 'suggestions' => $out];
    }

    /**
     * Attributs d'une catégorie eBay, réduits à l'utile : nom, obligatoire, saisie libre ou liste, valeurs, et s'il
     * peut servir d'axe de déclinaison (`variations`, aspectEnabledForVariations : « Modèle » ou « Style » ne le
     * peuvent pas dans certaines catégories, refus 25002 du 14/11/2026).
     *
     * @return array{ok: bool, error: string, aspects: list<array{name: string, required: bool, mode: string, multiple: bool, variations: bool, values: list<string>}>}
     */
    public function aspects(Website $website, string $categoryId): array
    {
        $categoryId = trim($categoryId);
        if ($categoryId === '' || ! ctype_digit($categoryId)) {
            return ['ok' => false, 'error' => 'invalid_category', 'aspects' => []];
        }
        [$account, $token, $tree] = $this->context($website);
        if ($token === null || $tree === null) {
            return ['ok' => false, 'error' => 'not_configured', 'aspects' => []];
        }
        $cacheKey = 'ebay_aspects:v2:'.$account->environment.':'.$tree.':'.$categoryId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'error' => '', 'aspects' => $cached];
        }
        $r = $this->client->call($account, $token, 'GET', '/commerce/taxonomy/v1/category_tree/'.rawurlencode($tree).'/get_item_aspects_for_category', null, ['category_id' => $categoryId]);
        if (! $r['ok']) {
            return ['ok' => false, 'error' => $r['error'], 'aspects' => []];
        }
        $aspects = self::normalizeAspects((array) ($r['data']['aspects'] ?? []));
        Cache::put($cacheKey, $aspects, now()->addDay());

        return ['ok' => true, 'error' => '', 'aspects' => $aspects];
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return list<array{name: string, required: bool, mode: string, multiple: bool, variations: bool, values: list<string>}>
     */
    public static function normalizeAspects(array $raw): array
    {
        $out = [];
        foreach ($raw as $a) {
            if (! is_array($a) || trim((string) ($a['localizedAspectName'] ?? '')) === '') {
                continue;
            }
            $c = (array) ($a['aspectConstraint'] ?? []);
            $values = [];
            foreach (array_slice((array) ($a['aspectValues'] ?? []), 0, 60) as $v) {
                if (is_array($v) && trim((string) ($v['localizedValue'] ?? '')) !== '') {
                    $values[] = (string) $v['localizedValue'];
                }
            }
            $out[] = [
                'name' => (string) $a['localizedAspectName'],
                'required' => (bool) ($c['aspectRequired'] ?? false),
                'mode' => (string) ($c['aspectMode'] ?? 'FREE_TEXT'),
                'multiple' => (string) ($c['itemToAspectCardinality'] ?? 'SINGLE') === 'MULTI',
                'variations' => (bool) ($c['aspectEnabledForVariations'] ?? false),
                'values' => $values,
            ];
        }

        return $out;
    }

    /**
     * Enregistre la correspondance d'une catégorie CMW (0 = défaut de la boutique) vers une catégorie eBay,
     * avec ses attributs obligatoires relus chez eBay.
     */
    public function saveMap(Website $website, int $cmwCategoryId, string $ebayCategoryId, ?string $ebayCategoryName = null): WebsiteEbayCategoryMap
    {
        $ebayCategoryId = trim($ebayCategoryId);
        if ($ebayCategoryId === '' || ! ctype_digit($ebayCategoryId)) {
            throw new InvalidArgumentException('ebay_category_id: identifiant numérique de catégorie eBay.');
        }
        if ($cmwCategoryId > 0 && ! WebsiteProductCategory::query()->where('website_id', $website->id)->whereKey($cmwCategoryId)->exists()) {
            throw new InvalidArgumentException('Catégorie CMW inconnue dans cette boutique.');
        }
        $aspects = $this->aspects($website, $ebayCategoryId);
        $required = array_values(array_filter($aspects['aspects'], static fn (array $a): bool => $a['required']));

        return WebsiteEbayCategoryMap::query()->updateOrCreate(
            ['website_id' => (int) $website->id, 'website_product_category_id' => max(0, $cmwCategoryId)],
            [
                'ebay_category_id' => $ebayCategoryId,
                'ebay_category_name' => $ebayCategoryName !== null ? mb_substr($ebayCategoryName, 0, 300) : null,
                'aspects' => $aspects['ok'] ? $required : null,
            ],
        );
    }

    public function deleteMap(Website $website, int $cmwCategoryId): bool
    {
        return WebsiteEbayCategoryMap::query()->where('website_id', $website->id)->where('website_product_category_id', max(0, $cmwCategoryId))->delete() > 0;
    }

    /**
     * Fixe la catégorie eBay d'UN produit (prioritaire sur sa catégorie CMW et sur la suggestion d'eBay), avec ses
     * attributs obligatoires relus chez eBay.
     */
    public function saveProductMap(Website $website, int $productId, string $ebayCategoryId, ?string $ebayCategoryName = null): WebsiteEbayProductCategory
    {
        $ebayCategoryId = trim($ebayCategoryId);
        if ($ebayCategoryId === '' || ! ctype_digit($ebayCategoryId)) {
            throw new InvalidArgumentException('ebay_category_id: identifiant numérique de catégorie eBay.');
        }
        if ($productId <= 0 || ! WebsiteProduct::query()->where('website_id', $website->id)->whereKey($productId)->exists()) {
            throw new InvalidArgumentException('Produit inconnu dans cette boutique.');
        }
        $aspects = $this->aspects($website, $ebayCategoryId);
        $required = array_values(array_filter($aspects['aspects'], static fn (array $a): bool => $a['required']));

        return WebsiteEbayProductCategory::query()->updateOrCreate(
            ['website_id' => (int) $website->id, 'website_product_id' => $productId],
            [
                'ebay_category_id' => $ebayCategoryId,
                'ebay_category_name' => $ebayCategoryName !== null ? mb_substr($ebayCategoryName, 0, 300) : null,
                'aspects' => $aspects['ok'] ? $required : null,
            ],
        );
    }

    public function deleteProductMap(Website $website, int $productId): bool
    {
        return WebsiteEbayProductCategory::query()->where('website_id', $website->id)->where('website_product_id', $productId)->delete() > 0;
    }

    /** Catégorie fixée à la main pour ce produit, ou null. */
    public function productMap(Website $website, int $productId): ?WebsiteEbayProductCategory
    {
        return WebsiteEbayProductCategory::query()->where('website_id', $website->id)->where('website_product_id', $productId)->first();
    }

    /**
     * Correspondances de la boutique, avec toutes ses catégories CMW (une catégorie sans correspondance a
     * `ebay_category_id` null).
     *
     * @return list<array<string, mixed>>
     */
    public function maps(Website $website): array
    {
        $maps = WebsiteEbayCategoryMap::query()->where('website_id', $website->id)->get()->keyBy('website_product_category_id');
        $rows = [];
        $default = $maps->get(0);
        $rows[] = [
            'cmw_category_id' => 0,
            'cmw_category_name' => null,
            'ebay_category_id' => $default?->ebay_category_id,
            'ebay_category_name' => $default?->ebay_category_name,
            'required_aspects' => array_values(array_map(static fn ($a) => is_array($a) ? ($a['name'] ?? '') : '', (array) ($default?->aspects ?? []))),
        ];
        foreach (WebsiteProductCategory::query()->where('website_id', $website->id)->orderBy('name')->get(['id', 'name']) as $cat) {
            $m = $maps->get((int) $cat->id);
            $rows[] = [
                'cmw_category_id' => (int) $cat->id,
                'cmw_category_name' => (string) $cat->name,
                'ebay_category_id' => $m?->ebay_category_id,
                'ebay_category_name' => $m?->ebay_category_name,
                'required_aspects' => array_values(array_map(static fn ($a) => is_array($a) ? ($a['name'] ?? '') : '', (array) ($m?->aspects ?? []))),
            ];
        }

        return $rows;
    }

    /**
     * Catégorie eBay d'un produit (voir l'en-tête), ou null : aucune correspondance et eBay ne suggère rien.
     */
    public function categoryFor(Website $website, WebsiteProduct $product): ?WebsiteEbayCategoryMap
    {
        // Catégorie fixée à la main pour CE produit : rendue comme une correspondance non enregistrée.
        $own = $this->productMap($website, (int) $product->id);
        if ($own !== null) {
            EbayJournal::write((int) $website->id, 'category', 'info', 'Catégorie eBay fixée pour ce produit : '.($own->ebay_category_name ?: $own->ebay_category_id).' ('.$own->ebay_category_id.').', (int) $product->id);

            return (new WebsiteEbayCategoryMap)->forceFill([
                'website_id' => (int) $website->id,
                'website_product_category_id' => (int) ($product->website_product_category_id ?? 0),
                'ebay_category_id' => (string) $own->ebay_category_id,
                'ebay_category_name' => $own->ebay_category_name,
                'aspects' => $own->aspects,
            ]);
        }
        $cmwCategory = (int) ($product->website_product_category_id ?? 0);
        $query = WebsiteEbayCategoryMap::query()->where('website_id', $website->id);
        if ($cmwCategory > 0 && ($m = (clone $query)->where('website_product_category_id', $cmwCategory)->first()) !== null) {
            return $m;
        }
        // Suggestion propre AU PRODUIT, jamais mémorisée pour toute sa catégorie CMW : une catégorie de boutique
        // mélange souvent des produits différents (« Cadre de lit » : sommiers, housses et lits), et la suggestion
        // du premier produit envoyé classait tous les autres au même endroit.
        $suggested = $this->productSuggestion($website, $product);
        if ($suggested !== null) {
            return $suggested;
        }

        return (clone $query)->where('website_product_category_id', 0)->first();
    }

    /**
     * Première suggestion eBay sur les mots utiles du nom du produit (le titre brut égare eBay : « Lit coffre ...
     * (sans matelas) » donnait « Bordures et retenue de terre »), avec ses attributs obligatoires. Gardée 30 jours ;
     * rendue comme une correspondance non enregistrée.
     */
    private function productSuggestion(Website $website, WebsiteProduct $product): ?WebsiteEbayCategoryMap
    {
        $q = self::keywords((string) $product->name);
        $q = $q !== '' ? $q : trim((string) $product->name);
        if ($q === '') {
            return null;
        }
        $key = 'ebay_product_category:'.EbayConfig::MARKETPLACE.':'.sha1($q);
        $cached = Cache::get($key);
        if (! is_array($cached)) {
            $s = $this->suggest($website, $q);
            $first = $s['suggestions'][0] ?? null;
            if (! $s['ok'] || $first === null) {
                return null;
            }
            $aspects = $this->aspects($website, (string) $first['category_id']);
            if (! $aspects['ok']) {
                return null;
            }
            $cached = [
                'id' => (string) $first['category_id'],
                'path' => (string) $first['path'],
                'aspects' => array_values(array_filter($aspects['aspects'], static fn (array $a): bool => $a['required'])),
            ];
            Cache::put($key, $cached, now()->addDays(30));
            EbayJournal::write((int) $website->id, 'category', 'info', 'Catégorie eBay suggérée pour ce produit : '.$cached['path'].' ('.$cached['id'].').', (int) $product->id);
        }

        return (new WebsiteEbayCategoryMap)->forceFill([
            'website_id' => (int) $website->id,
            'website_product_category_id' => (int) ($product->website_product_category_id ?? 0),
            'ebay_category_id' => $cached['id'],
            'ebay_category_name' => mb_substr($cached['path'], 0, 300),
            'aspects' => $cached['aspects'],
        ]);
    }

    /**
     * Mots utiles d'un titre (8 au plus), dimension comprise (« 140 x 190 cm » devient « 140x190 »). Écartés :
     * parenthèses, « sans matelas » (eBay chercherait le mot « matelas »), mots vides, ponctuation, « cm ».
     */
    private static function keywords(string $name): string
    {
        $name = mb_strtolower(trim(strip_tags($name)));
        $name = preg_replace('/\([^)]*\)/u', ' ', $name) ?? '';
        $dim = '';
        if (preg_match('/(?<!\d)(\d{2,3})\s*[x×]\s*(\d{2,3})(?!\d)/u', $name, $m) === 1) {
            $dim = $m[1].'x'.$m[2];
            $name = preg_replace('/(?<!\d)\d{2,3}\s*[x×]\s*\d{2,3}(?!\d)/u', ' ', $name) ?? '';
        }
        $name = preg_replace('/\bsans\s+\p{L}+/u', ' ', $name) ?? '';
        $name = preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $name) ?? '';
        $stop = ['de', 'du', 'des', 'la', 'le', 'les', 'un', 'une', 'et', 'pour', 'avec', 'en', 'au', 'aux', 'à', 'a', 'sur', 'par', 'l', 'd', 'cm', 'x'];
        $words = [];
        foreach (preg_split('/\s+/u', $name) ?: [] as $w) {
            $w = trim($w, '-');
            if ($w === '' || in_array($w, $stop, true) || in_array($w, $words, true)) {
                continue;
            }
            $words[] = $w;
        }

        return mb_substr(trim(implode(' ', array_slice($words, 0, 8)).' '.$dim), 0, 100);
    }

    /** @return array{0: WebsiteEbayAccount|null, 1: string|null, 2: string|null} */
    private function context(Website $website): array
    {
        $account = $this->connections->account($website);
        if ($account === null) {
            return [null, null, null];
        }
        $token = $this->client->applicationToken($account) ?? $this->connections->accessToken($account);
        if ($token === null) {
            return [$account, null, null];
        }
        $marketplace = (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE);
        $cacheKey = 'ebay_tree:'.$account->environment.':'.$marketplace;
        $tree = Cache::get($cacheKey);
        if (! is_string($tree) || $tree === '') {
            $r = $this->client->call($account, $token, 'GET', '/commerce/taxonomy/v1/get_default_category_tree_id', null, ['marketplace_id' => $marketplace]);
            $tree = (string) ($r['data']['categoryTreeId'] ?? '');
            if ($tree === '') {
                return [$account, $token, null];
            }
            Cache::put($cacheKey, $tree, now()->addDay());
        }

        return [$account, $token, $tree];
    }
}
