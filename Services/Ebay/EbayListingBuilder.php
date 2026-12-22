<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteProduct;
use Modules\CreateMyWebsite\Models\WebsiteProductVariant;
use Modules\CreateMyWebsite\Support\ImportDuty;

/**
 * Traduit un produit CMW en ce qu'attend l'Inventory API d'eBay : articles d'inventaire (un par SKU), groupe
 * d'articles pour les déclinaisons, offres. Aucun appel réseau : tout se teste sans eBay.
 *
 * Règles :
 *  - SKU `CMW<produit>` (produit simple) ou `CMW<produit>-V<déclinaison>` ; groupe `CMWG<produit>` ;
 *  - titre coupé à 80 caractères sur un mot ; description HTML de la fiche (scripts et iframes retirés) ;
 *  - photos en adresses https absolues, 24 au plus (photo de la déclinaison d'abord) ;
 *  - EAN « Non applicable » (aucun code connu ; c'est le libellé d'eBay France : « Ne s'applique pas » y est REFUSÉ
 *    dans l'EAN, et sans EAN les catégories qui l'exigent refusent : erreurs 25002 du 14/11/2026), marque = nom de
 *    la boutique en Full Marketing avec MPN = SKU (eBay exige le couple marque + MPN : erreur 25002 « BrandMPN »),
 *    sinon « Sans marque » sans MPN (même règle que le flux Google Merchant) ;
 *  - déclinaisons : un axe que la catégorie eBay interdit comme axe (aspectEnabledForVariations faux : « Modèle »,
 *    « Style », refus 25002) est renommé ({@see self::variationNames()}) ; aucun nom d'axe n'est répété dans les
 *    attributs du groupe ni repris des caractéristiques de la fiche (refus 25013) ;
 *  - attributs : caractéristiques de la fiche, axes de la déclinaison, puis chaque attribut OBLIGATOIRE de la
 *    catégorie eBay encore absent : valeur proposée par eBay trouvée dans le titre (« Sommier », « Lit »), sinon
 *    la dimension du titre pour un attribut de taille (« 140 x 190 cm »), sinon « Ne s'applique pas » s'il est en
 *    saisie libre, sinon signalé dans `problems` (eBay refusera l'offre, et le journal le dira) ;
 *  - prix eBay, selon la base choisie par la boutique ({@see WebsiteEbayAccount::priceBasis()}) :
 *      « cost » (défaut) : coût fournisseur HT × (1 + marge %) ÷ (1 − frais eBay %) = prix HT, × (1 + TVA de la
 *                          boutique) = prix TTC envoyé à eBay ({@see self::costPrice()}, {@see self::supplierCostHt()}).
 *                          Un SKU sans coût fournisseur connu n'est PAS envoyé : aucun prix inventé ;
 *      « shop »          : prix de vente CMW (promotion comprise) majoré du pourcentage de la boutique ;
 *    arrondi au centime ;
 *  - quantité = stock CMW (jamais négatif) ; tous les SKU à 0 alors que la fiche a du stock = stock de la fiche (piège
 *    des imports AliExpress, variant.stock ≠ product.stock) ; stock total nul = non envoyé (eBay refuse de publier une
 *    annonce à 0 : erreur 25004) ; puis plafonnée par SKU si la boutique a posé `max_quantity_per_sku` (limite de vente
 *    d'un compte eBay neuf, prix x quantité : erreur 25002 du 17/11/2026).
 */
class EbayListingBuilder
{
    /** Déclinaisons par annonce eBay : 250 au plus. */
    public const MAX_VARIATIONS = 250;

    public static function sku(int $productId, ?int $variantId = null): string
    {
        return 'CMW'.$productId.($variantId !== null ? '-V'.$variantId : '');
    }

    public static function groupKey(int $productId): string
    {
        return 'CMWG'.$productId;
    }

    /** Le produit doit-il être en vente sur eBay ? Actif, pas archivé, pas réservé au cadeau. */
    public static function sellable(WebsiteProduct $product): bool
    {
        return (bool) $product->is_active
            && $product->archived_at === null
            && ! (bool) ($product->getAttribute('gift_only') ?? false);
    }

    public static function price(float $base, float $markupPercent): float
    {
        return round(max(0.0, $base) * (1 + max(0.0, $markupPercent) / 100), 2);
    }

    /**
     * Prix eBay en mode « coût fournisseur + marge ».
     *
     *   prix HT  = coût HT × (1 + marge %) ÷ (1 − frais eBay %)
     *   prix TTC = prix HT × (1 + TVA %)     ← le prix envoyé à eBay, arrondi au centime
     *
     * Exemple : coût 100 HT, marge 20, frais 0, TVA 20 → 120 HT, 144 TTC ; frais 10 → 133,33 HT, 160 TTC.
     *
     * @return array{ht: float, ttc: float}
     */
    public static function costPrice(float $costHt, float $marginPercent, float $feesPercent, float $vatPercent): array
    {
        $fees = min(WebsiteEbayAccount::FEES_MAX, max(0.0, $feesPercent)) / 100;
        $ht = max(0.0, $costHt) * (1 + max(0.0, $marginPercent) / 100) / (1 - $fees);

        return ['ht' => round($ht, 2), 'ttc' => round($ht * (1 + max(0.0, $vatPercent) / 100), 2)];
    }

    /**
     * COÛT FOURNISSEUR HORS TAXES d'une unité (déclinaison, sinon fiche), base du mode « cost » :
     *
     *   prix payé au fournisseur (`source_price` de la déclinaison, sinon de la fiche), TVA d'achat RETIRÉE
     *   quand ce prix la contient ({@see WebsiteProduct::supplierPriceIncludesVat()} : AliExpress jusqu'à 150 €,
     *   origine UE...), au taux d'achat de la fiche (20 % par défaut) : 120 TTC payés = 100 HT ;
     * + port fournisseur, au même régime de TVA (livraison eBay gratuite pour l'acheteur : le port est un coût) ;
     * + frais d'import forfaitaires de la boutique ({@see ImportDuty}, hors UE seulement).
     *
     * ⚠️ Différent de {@see WebsiteProduct::realGoodsCost()}, qui GARDE la TVA non récupérable dans le coût.
     * Ici la marge se calcule sur le coût hors taxes.
     *
     * @return float|null null quand aucun coût fournisseur n'est connu (fiche créée à la main sans prix d'achat).
     */
    public static function supplierCostHt(Website $website, WebsiteProduct $product, ?WebsiteProductVariant $variant = null): ?float
    {
        $paid = $variant !== null && $variant->source_price !== null && (float) $variant->source_price > 0
            ? (float) $variant->source_price
            : ($product->source_price !== null ? (float) $product->source_price : null);
        if ($paid === null || $paid <= 0) {
            return null;
        }
        $divisor = $product->supplierPriceIncludesVat($paid) ? 1 + $product->purchaseVatRate() / 100 : 1.0;
        $shipping = $product->source_shipping_cost !== null ? max(0.0, (float) $product->source_shipping_cost) : 0.0;

        return round(($paid + $shipping) / $divisor + ImportDuty::forProduct($website, $product->source_country), 2);
    }

    /** Message du refus d'un produit sans coût fournisseur en mode « cost ». */
    public const NO_COST = 'Non envoyé : aucun coût fournisseur connu. Le prix eBay se calcule sur le coût fournisseur + marge : renseignez le prix d\'achat de la fiche, ou passez la base du prix sur « Prix de la boutique ».';

    /**
     * Prix eBay d'un SKU selon la base de la boutique. `price` null = SKU à ne pas envoyer (`error` dit pourquoi).
     *
     * @return array{basis: string, price: float|null, price_ht: float|null, cost_ht: float|null, error: string|null}
     */
    public static function skuPrice(Website $website, WebsiteEbayAccount $account, WebsiteProduct $product, ?WebsiteProductVariant $variant = null): array
    {
        $productPrice = self::basePrice($product->price, $product->sale_price);
        if ($account->priceBasis() === WebsiteEbayAccount::BASIS_SHOP) {
            $base = $variant !== null && $variant->price !== null ? (self::basePrice($variant->price, $variant->sale_price) ?: $productPrice) : $productPrice;

            return ['basis' => WebsiteEbayAccount::BASIS_SHOP, 'price' => self::price($base, (float) $account->price_markup_percent), 'price_ht' => null, 'cost_ht' => null, 'error' => null];
        }
        $cost = self::supplierCostHt($website, $product, $variant);
        if ($cost === null) {
            return ['basis' => WebsiteEbayAccount::BASIS_COST, 'price' => null, 'price_ht' => null, 'cost_ht' => null, 'error' => self::NO_COST];
        }
        $p = self::costPrice($cost, $account->supplierMarginPercent(), $account->ebayFeesPercent(), $product->siteTaxRatePercent());

        return ['basis' => WebsiteEbayAccount::BASIS_COST, 'price' => $p['ttc'], 'price_ht' => $p['ht'], 'cost_ht' => $cost, 'error' => null];
    }

    public static function title(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)) ?? '');
        if (mb_strlen($name) <= EbayConfig::TITLE_MAX) {
            return $name;
        }
        $cut = mb_substr($name, 0, EbayConfig::TITLE_MAX);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > 40 ? mb_substr($cut, 0, $space) : $cut, " ,;:-");
    }

    public static function description(WebsiteProduct $product): string
    {
        $html = trim((string) $product->description);
        $html = preg_replace('#<(script|style|iframe|object|embed|form)\b[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = preg_replace('#\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html) ?? '';
        $points = array_values(array_filter(array_map(static fn ($p): string => trim(is_array($p) ? (string) ($p['text'] ?? $p['title'] ?? '') : (string) $p), (array) ($product->selling_points ?? []))));
        if ($points !== []) {
            $html .= '<ul>'.implode('', array_map(static fn (string $p): string => '<li>'.e($p).'</li>', $points)).'</ul>';
        }
        if (trim(strip_tags($html)) === '') {
            $html = '<p>'.e((string) $product->name).'</p>';
        }

        return mb_substr($html, 0, 400000);
    }

    /** Adresse https absolue d'une image de la boutique (chemin `/medias/...` résolu sur son hôte public). */
    public static function imageUrl(Website $website, string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        if (str_starts_with($path, '//')) {
            $path = 'https:'.$path;
        }
        if (str_starts_with($path, 'http://')) {
            $path = 'https://'.substr($path, 7);
        }
        if (str_starts_with($path, 'https://')) {
            return $path;
        }
        $host = '';
        try {
            $host = (string) $website->publicSiteHost();
        } catch (\Throwable) {
        }
        if ($host === '') {
            $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: '');
        }

        return $host === '' ? null : 'https://'.$host.'/'.ltrim($path, '/');
    }

    /** @return list<string> */
    public static function images(Website $website, WebsiteProduct $product, ?WebsiteProductVariant $variant = null): array
    {
        $paths = [];
        if ($variant !== null && is_string($variant->image) && trim($variant->image) !== '') {
            $paths[] = $variant->image;
        }
        foreach ((array) ($product->images ?? []) as $img) {
            if (is_string($img)) {
                $paths[] = $img;
            }
        }
        $out = [];
        foreach ($paths as $p) {
            $u = self::imageUrl($website, $p);
            if ($u !== null && ! in_array($u, $out, true)) {
                $out[] = $u;
            }
            if (count($out) >= EbayConfig::IMAGES_MAX) {
                break;
            }
        }

        return $out;
    }

    public static function brand(Website $website): string
    {
        $full = false;
        try {
            $full = method_exists($website, 'isFullMarketing') && $website->isFullMarketing();
        } catch (\Throwable) {
        }

        return $full && trim((string) $website->name) !== '' ? mb_substr(trim((string) $website->name), 0, 65) : EbayConfig::UNBRANDED;
    }

    /**
     * Construit tout ce qu'il faut envoyer pour un produit.
     *
     * @param  list<array{name: string, required: bool, mode: string, multiple: bool, values: list<string>}>  $requiredAspects
     * @param  list<array<string, mixed>>|null  $categoryAspects  tous les attributs de la catégorie
     * ({@see EbayTaxonomyService::aspects()}), null si inconnus : sert à renommer les axes interdits.
     * `refused` non nul = le produit ne part pas (mode « cost » sans coût fournisseur pour un de ses SKU).
     *
     * @return array{group: array<string, mixed>|null, items: list<array<string, mixed>>, problems: list<string>, refused: string|null}
     */
    public function build(Website $website, WebsiteEbayAccount $account, WebsiteProduct $product, string $categoryId, array $requiredAspects = [], ?array $categoryAspects = null): array
    {
        $problems = [];
        $brand = self::brand($website);
        $title = self::title((string) $product->name);
        $description = self::description($product);
        $common = $this->commonAspects($product, $brand);
        $currency = (string) ($account->currency ?: EbayConfig::CURRENCY);

        $variants = $product->purchasableVariants()->take(self::MAX_VARIATIONS)->values();
        $quantities = self::quantities($product, $variants->count() >= 2 ? $variants->all() : [$variants->first()], $account->maxQuantityPerSku());

        $items = [];
        $group = null;
        $refused = null;
        if ($variants->count() >= 2) {
            $axes = [];
            foreach ($variants as $v) {
                foreach ((array) ($v->options ?? []) as $axis => $value) {
                    $axis = mb_substr(trim((string) $axis), 0, 40);
                    $value = mb_substr(trim((string) $value), 0, 65);
                    if ($axis !== '' && $value !== '' && ! in_array($value, $axes[$axis] ?? [], true)) {
                        $axes[$axis][] = $value;
                    }
                }
            }
            $noOptions = $axes === [];
            if ($noOptions) {
                $axes['Modèle'] = [];
                foreach ($variants as $i => $v) {
                    $axes['Modèle'][] = 'Modèle '.($i + 1);
                }
            }
            // Nom envoyé à eBay pour chaque axe (axe interdit comme déclinaison dans la catégorie = renommé).
            $names = self::variationNames($axes, $categoryAspects);
            $axisKeys = [];
            foreach ($names as $from => $to) {
                $axisKeys[self::fold((string) $from)] = true;
                $axisKeys[self::fold($to)] = true;
            }
            $withoutAxes = static function (array $aspects) use ($axisKeys): array {
                foreach (array_keys($aspects) as $k) {
                    if (isset($axisKeys[self::fold((string) $k)])) {
                        unset($aspects[$k]);
                    }
                }

                return $aspects;
            };
            $skus = [];
            foreach ($variants as $i => $v) {
                $options = (array) ($v->options ?? []);
                // Attributs communs SANS les noms d'axes : une caractéristique « Modèle » de la fiche ne double pas l'axe.
                $variantAspects = $withoutAxes($common);
                foreach ($names as $axis => $sent) {
                    $val = $noOptions ? 'Modèle '.($i + 1) : mb_substr(trim((string) ($options[$axis] ?? '')), 0, 65);
                    if ($val !== '') {
                        $variantAspects[$sent] = [$val];
                    }
                }
                $variantAspects = $this->fillRequired($variantAspects, $requiredAspects, $problems, (string) $product->name);
                $sku = self::sku((int) $product->id, (int) $v->id);
                $skus[] = $sku;
                $pricing = self::skuPrice($website, $account, $product, $v);
                $price = (float) ($pricing['price'] ?? 0);
                $refused ??= $pricing['error'];
                $qty = $quantities[$i];
                $images = self::images($website, $product, $v);
                $items[] = [
                    'sku' => $sku,
                    'product_id' => (int) $product->id,
                    'variant_id' => (int) $v->id,
                    'group_key' => self::groupKey((int) $product->id),
                    'price' => $pricing['price'],
                    'price_ht' => $pricing['price_ht'],
                    'cost_ht' => $pricing['cost_ht'],
                    'quantity' => $qty,
                    'inventory' => $this->inventoryItem($sku, $title, $description, $variantAspects, $images, $brand, $qty),
                    'offer' => $this->offer($account, $sku, $categoryId, $qty, $price, $currency, null),
                ];
            }
            $imageAxis = null;
            foreach ($names as $sent) {
                if ($variants->contains(static fn ($v) => is_string($v->image) && trim($v->image) !== '')) {
                    $imageAxis = $sent;
                    break;
                }
            }
            // Attributs du groupe : jamais un nom d'axe (refus 25013 « les caractéristiques des versions et de l'objet
            // doivent être différentes »), ni avant ni après le complément des obligatoires.
            $groupRequired = array_values(array_filter($requiredAspects, static fn (array $a): bool => ! isset($axisKeys[self::fold((string) ($a['name'] ?? ''))])));
            $groupAspects = $withoutAxes($this->fillRequired($withoutAxes($common), $groupRequired, $problems, (string) $product->name));
            $group = [
                'key' => self::groupKey((int) $product->id),
                'body' => [
                    'title' => $title,
                    'description' => $description,
                    'imageUrls' => self::images($website, $product),
                    'aspects' => $groupAspects,
                    'variantSKUs' => $skus,
                    'variesBy' => array_filter([
                        'aspectsImageVariesBy' => $imageAxis !== null ? [$imageAxis] : null,
                        'specifications' => array_map(static fn (string $axis, array $values): array => ['name' => $names[$axis], 'values' => $values], array_keys($axes), array_values($axes)),
                    ]),
                ],
            ];
        } else {
            $v = $variants->first();
            $sku = self::sku((int) $product->id, $v !== null ? (int) $v->id : null);
            $aspects = $common;
            foreach ((array) ($v?->options ?? []) as $axis => $value) {
                if (trim((string) $axis) !== '' && trim((string) $value) !== '') {
                    $aspects[mb_substr(trim((string) $axis), 0, 40)] = [mb_substr(trim((string) $value), 0, 65)];
                }
            }
            $aspects = $this->fillRequired($aspects, $requiredAspects, $problems, (string) $product->name);
            $pricing = self::skuPrice($website, $account, $product, $v);
            $price = (float) ($pricing['price'] ?? 0);
            $refused ??= $pricing['error'];
            $qty = $quantities[0];
            $images = self::images($website, $product, $v);
            $items[] = [
                'sku' => $sku,
                'product_id' => (int) $product->id,
                'variant_id' => $v !== null ? (int) $v->id : null,
                'group_key' => null,
                'price' => $pricing['price'],
                'price_ht' => $pricing['price_ht'],
                'cost_ht' => $pricing['cost_ht'],
                'quantity' => $qty,
                'inventory' => $this->inventoryItem($sku, $title, $description, $aspects, $images, $brand, $qty),
                'offer' => $this->offer($account, $sku, $categoryId, $qty, $price, $currency, $description),
            ];
        }

        if (self::images($website, $product) === []) {
            $problems[] = 'aucune photo : eBay exige au moins une photo';
        }
        if ($refused === null && collect($items)->every(static fn (array $i): bool => (float) $i['price'] <= 0)) {
            $problems[] = 'prix nul';
        }
        if (array_sum($quantities) <= 0) {
            $problems[] = self::NO_STOCK;
        }

        return ['group' => $group, 'items' => $items, 'problems' => array_values(array_unique($problems)), 'refused' => $refused];
    }

    /** Problème bloquant : eBay refuse de publier une annonce dont le stock total est nul (erreur 25004). */
    public const NO_STOCK = 'stock nul : eBay refuse de publier une annonce à 0';

    /**
     * Quantité de chaque SKU : stock de la déclinaison, sinon de la fiche. Tous les SKU à 0 alors que la fiche a du
     * stock (imports AliExpress : variant.stock ≠ product.stock, la boutique vend sur le stock de la fiche) = stock de
     * la fiche pour chacun. Puis chaque quantité est ramenée au plafond `$cap` s'il est donné.
     *
     * @param  list<WebsiteProductVariant|null>  $units
     * @return list<int>
     */
    public static function quantities(WebsiteProduct $product, array $units, ?int $cap = null): array
    {
        $productStock = max(0, (int) ($product->stock ?? 0));
        $out = array_map(static fn ($v): int => max(0, (int) ($v?->stock ?? $product->stock ?? 0)), $units);
        if (array_sum($out) <= 0 && $productStock > 0) {
            $out = array_fill(0, count($units), $productStock);
        }
        if ($cap !== null && $cap > 0) {
            $out = array_map(static fn (int $q): int => min($q, $cap), $out);
        }

        return $out;
    }

    /** Noms libres de repli pour un axe interdit sans équivalent eBay (eBay accepte un axe hors liste de la catégorie). */
    private const FREE_AXIS_NAMES = ['Option', 'Variante', 'Choix', 'Version'];

    private const COLOR_WORDS = ['blanc', 'noir', 'gris', 'bleu', 'rouge', 'vert', 'jaune', 'rose', 'beige', 'marron', 'violet', 'orange', 'kaki', 'dore', 'argent', 'creme', 'ivoire', 'bordeaux', 'turquoise', 'marine', 'taupe', 'anthracite', 'ecru', 'brun', 'multicolore', 'fuchsia', 'lilas', 'corail', 'menthe', 'moutarde', 'camel', 'chocolat', 'sable', 'prune', 'cuivre', 'bronze', 'transparent', 'lavande', 'olive', 'caramel', 'cognac', 'grise', 'blanche', 'noire', 'verte', 'violette'];

    /**
     * Nom envoyé à eBay pour chaque axe de déclinaison. Un axe que la catégorie connaît mais interdit comme déclinaison
     * (aspectEnabledForVariations faux : « Modèle n'est pas une caractéristique de version autorisée ») est renommé :
     *   valeurs de couleur (« Blanc et bleu », « Carreaux beiges ») = attribut autorisé « Couleur » ;
     *   valeurs de taille (« 150 x 200 cm », « EU Double ») = attribut autorisé « Taille » (ou « Dimensions ») ;
     *   sinon un nom libre hors liste de la catégorie, « Option » d'abord (eBay accepte un axe personnalisé).
     * Un axe hors liste (personnalisé) ou autorisé garde son nom. Attributs inconnus, ou aucun attribut marqué
     * autorisé (réponse eBay sans l'information) : aucun renommage.
     *
     * @param  array<string, list<string>>  $axes  axe => valeurs
     * @param  list<array<string, mixed>>|null  $categoryAspects
     * @return array<string, string> axe d'origine => nom envoyé
     */
    public static function variationNames(array $axes, ?array $categoryAspects): array
    {
        $out = [];
        foreach (array_keys($axes) as $axis) {
            $out[(string) $axis] = (string) $axis;
        }
        $known = [];
        $anyAllowed = false;
        foreach ((array) $categoryAspects as $a) {
            if (is_array($a) && trim((string) ($a['name'] ?? '')) !== '') {
                $known[self::fold(trim((string) $a['name']))] = $a;
                $anyAllowed = $anyAllowed || (bool) ($a['variations'] ?? false);
            }
        }
        if (! $anyAllowed) {
            return $out;
        }
        $forbidden = static fn (string $name): bool => isset($known[self::fold($name)]) && ! (bool) ($known[self::fold($name)]['variations'] ?? false);
        $used = [];
        foreach ($out as $axis) {
            if (! $forbidden($axis)) {
                $used[self::fold($axis)] = true;
            }
        }
        foreach ($axes as $axis => $values) {
            $axis = (string) $axis;
            if (! $forbidden($axis)) {
                continue;
            }
            $kind = self::valuesKind((array) $values);
            $target = null;
            $wanted = $kind === 'color' ? ['couleur'] : ($kind === 'size' ? ['taille', 'dimensions', 'dimension'] : []);
            foreach ($wanted as $w) {
                foreach ($known as $f => $a) {
                    if (($f === $w || str_starts_with($f, $w.' ')) && (bool) ($a['variations'] ?? false) && ($a['mode'] ?? 'FREE_TEXT') !== 'SELECTION_ONLY' && ! isset($used[$f])) {
                        $target = (string) $a['name'];
                        break 2;
                    }
                }
            }
            if ($target === null) {
                foreach ([...self::FREE_AXIS_NAMES, ...array_map(static fn (int $n): string => 'Option '.$n, range(2, 9))] as $free) {
                    $f = self::fold($free);
                    if (! isset($used[$f]) && (! isset($known[$f]) || (bool) ($known[$f]['variations'] ?? false))) {
                        $target = $free;
                        break;
                    }
                }
            }
            $target ??= $axis;
            $out[$axis] = $target;
            $used[self::fold($target)] = true;
        }

        return $out;
    }

    /**
     * Nature des valeurs d'un axe : « size » (60 % au moins ressemblent à une taille : « 150 x 200 cm », « 90 cm »,
     * « EU Double », « XL »), « color » (60 % au moins contiennent une couleur), sinon null.
     *
     * @param  list<string>  $values
     */
    public static function valuesKind(array $values): ?string
    {
        $values = array_values(array_filter(array_map(static fn ($v): string => self::fold(trim((string) $v)), $values), static fn (string $v): bool => $v !== ''));
        if ($values === []) {
            return null;
        }
        $size = 0;
        $color = 0;
        foreach ($values as $v) {
            if (preg_match('/\d\s*x\s*\d|\d\s*(cm|mm|m)\b|^(eu|us|uk|au|lit)\b|\b(king|queen|twin|simple|double|single|xxs|xs|xl|xxl|xxxl)\b|^(s|m|l)$/u', $v) === 1) {
                $size++;
            }
            if (preg_match('/(?<![\p{L}])('.implode('|', self::COLOR_WORDS).')(s|es)?(?![\p{L}])/u', $v) === 1) {
                $color++;
            }
        }
        $n = count($values);
        if ($size / $n >= 0.6 && $size >= $color) {
            return 'size';
        }

        return $color / $n >= 0.6 ? 'color' : null;
    }

    private static function basePrice(mixed $price, mixed $salePrice): float
    {
        $p = $price !== null ? (float) $price : 0.0;
        if ($salePrice !== null && (float) $salePrice > 0 && (float) $salePrice < $p) {
            return (float) $salePrice;
        }

        return $p;
    }

    /** @return array<string, list<string>> */
    private function commonAspects(WebsiteProduct $product, string $brand): array
    {
        $aspects = ['Marque' => [$brand]];
        $n = 0;
        foreach ((array) ($product->specs ?? []) as $label => $value) {
            if (is_array($value) && isset($value['name'], $value['value'])) {
                [$label, $value] = [$value['name'], $value['value']];
            }
            $label = mb_substr(trim((string) $label), 0, 40);
            $value = is_scalar($value) ? mb_substr(trim(strip_tags((string) $value)), 0, 65) : '';
            if ($label === '' || $value === '' || is_numeric($label) || isset($aspects[$label])) {
                continue;
            }
            $aspects[$label] = [$value];
            if (++$n >= 30) {
                break;
            }
        }

        return $aspects;
    }

    /**
     * @param  array<string, list<string>>  $aspects
     * @param  list<array<string, mixed>>  $required
     * @param  list<string>  $problems
     * @return array<string, list<string>>
     */
    private function fillRequired(array $aspects, array $required, array &$problems, string $productName = ''): array
    {
        $lower = [];
        foreach (array_keys($aspects) as $k) {
            $lower[mb_strtolower($k)] = $k;
        }
        foreach ($required as $a) {
            $name = (string) ($a['name'] ?? '');
            if ($name === '' || ! ($a['required'] ?? true)) {
                continue;
            }
            if (isset($lower[mb_strtolower($name)])) {
                $existing = $lower[mb_strtolower($name)];
                if ($existing !== $name) {
                    $aspects[$name] = $aspects[$existing];
                    unset($aspects[$existing]);
                }

                continue;
            }
            $values = (array) ($a['values'] ?? []);
            $na = null;
            foreach ($values as $v) {
                if (in_array(mb_strtolower((string) $v), ['ne s\'applique pas', 'non applicable', 'sans marque'], true)) {
                    $na = (string) $v;
                    break;
                }
            }
            $fromTitle = self::valueFromTitle($productName, $values) ?? self::sizeFromTitle($name, $productName);
            if ($fromTitle !== null && (($a['mode'] ?? 'FREE_TEXT') !== 'SELECTION_ONLY' || in_array($fromTitle, $values, true))) {
                $aspects[$name] = [$fromTitle];
            } elseif (($a['mode'] ?? 'FREE_TEXT') !== 'SELECTION_ONLY') {
                $aspects[$name] = [$na ?? EbayConfig::DOES_NOT_APPLY];
            } elseif ($na !== null) {
                $aspects[$name] = [$na];
            } elseif (($generic = self::genericValue($values)) !== null) {
                $aspects[$name] = [$generic];
            } else {
                $problems[] = 'attribut obligatoire eBay sans valeur : '.$name;
            }
        }

        return $aspects;
    }

    /**
     * Valeur proposée par eBay pour un attribut et présente telle quelle dans le titre (mots entiers, sans accents ni
     * casse) ; la plus longue gagne (« Lit coffre » avant « Lit »). null si aucune.
     *
     * @param  list<string>  $values
     */
    public static function valueFromTitle(string $title, array $values): ?string
    {
        $t = ' '.self::fold($title).' ';
        $best = null;
        foreach ($values as $v) {
            $v = (string) $v;
            $f = trim(self::fold($v));
            if (mb_strlen($f) < 3) {
                continue;
            }
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($f, '/').'(?![\p{L}\p{N}])/u', $t) === 1 && ($best === null || mb_strlen($v) > mb_strlen($best))) {
                $best = $v;
            }
        }

        return $best;
    }

    /**
     * Valeur GÉNÉRIQUE d'une liste eBay, pour un attribut obligatoire en liste fermée que ni le titre ni « Ne s'applique
     * pas » ne remplissent : la plus neutre (« Unisexe adulte » pour « Département », puis « Mixte », « Universel »,
     * « Standard », « Autre »). null si la liste n'en propose aucune : l'attribut reste signalé.
     *
     * @param  list<string>  $values
     */
    public static function genericValue(array $values): ?string
    {
        $weights = ['unisexe' => 4, 'mixte' => 4, 'adulte' => 2, 'adultes' => 2, 'universel' => 3, 'universelle' => 3, 'standard' => 2, 'autre' => 1, 'autres' => 1];
        $best = null;
        $bestScore = 0;
        foreach ($values as $v) {
            $score = 0;
            foreach (preg_split('/[^\p{L}]+/u', self::fold((string) $v)) ?: [] as $w) {
                $score += $weights[$w] ?? 0;
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [(string) $v, $score];
            }
        }

        return $best;
    }

    /** Dimension du titre (« 140 x 190 cm ») pour un attribut de taille ou de dimensions ; null sinon. */
    public static function sizeFromTitle(string $aspectName, string $title): ?string
    {
        $n = self::fold($aspectName);
        if (! str_contains($n, 'taille') && ! str_contains($n, 'dimension')) {
            return null;
        }

        return preg_match('/(?<!\d)(\d{2,3})\s*[x×]\s*(\d{2,3})(?!\d)/u', $title, $m) === 1 ? $m[1].' x '.$m[2].' cm' : null;
    }

    private static function fold(string $s): string
    {
        $s = mb_strtolower($s);
        $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u', 'ç' => 'c', '×' => 'x']);

        return (string) preg_replace('/\s+/u', ' ', $s);
    }

    /**
     * @param  array<string, list<string>>  $aspects
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    private function inventoryItem(string $sku, string $title, string $description, array $aspects, array $images, string $brand, int $qty): array
    {
        $product = [
            'title' => $title,
            'description' => $description,
            'aspects' => $aspects,
            'imageUrls' => $images,
            'brand' => $brand,
            // Aucun EAN connu : libellé d'eBay France pour « pas d'identifiant » (exigé par certaines catégories,
            // refus 25002 « Le champ EAN n'a pas été renseigné » du 14/11/2026).
            'ean' => [EbayConfig::EAN_NOT_APPLICABLE],
        ];
        // Marque propre (Full Marketing) : eBay exige le couple marque + MPN (refus 25002 « BrandMPN » du 14/11/2026) ;
        // le MPN d'une marque propre est sa référence, donc notre SKU. « Sans marque » : pas de MPN.
        if ($brand !== EbayConfig::UNBRANDED) {
            $product['mpn'] = $sku;
        }

        return [
            'sku' => $sku,
            'locale' => EbayConfig::LOCALE,
            'condition' => 'NEW',
            'availability' => ['shipToLocationAvailability' => ['quantity' => $qty]],
            'product' => $product,
        ];
    }

    /** @return array<string, mixed> */
    private function offer(WebsiteEbayAccount $account, string $sku, string $categoryId, int $qty, float $price, string $currency, ?string $description): array
    {
        return array_filter([
            'sku' => $sku,
            'marketplaceId' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE),
            'format' => 'FIXED_PRICE',
            'availableQuantity' => $qty,
            'categoryId' => $categoryId,
            'listingDescription' => $description,
            'listingPolicies' => [
                'fulfillmentPolicyId' => (string) $account->fulfillment_policy_id,
                'paymentPolicyId' => (string) $account->payment_policy_id,
                'returnPolicyId' => (string) $account->return_policy_id,
            ],
            'merchantLocationKey' => (string) $account->merchant_location_key,
            'pricingSummary' => ['price' => ['value' => number_format($price, 2, '.', ''), 'currency' => $currency]],
        ], static fn ($v) => $v !== null);
    }
}
