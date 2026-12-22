<?php

namespace Modules\CreateMyWebsite\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Le compte vendeur eBay d'une boutique (application « eBay Sync »), une ligne par boutique.
 *
 * Porte les clés de l'application eBay de la boutique (client_id, client_secret, RuName, bac à sable ou
 * production), les jetons OAuth du compte vendeur, les politiques eBay créées pour elle, l'emplacement
 * d'inventaire et les réglages de vente (majoration, délai de préparation, pays d'expédition).
 *
 * 🔴 Secret et jetons chiffrés ET masqués : ils ne sortent ni en JSON, ni par le MCP, ni dans le journal.
 * Un écran ou un outil ne lit que {@see self::summary()} (états `*_configured`).
 */
class WebsiteEbayAccount extends Model
{
    use \Modules\CreateMyWebsite\Support\Database\UsesModuleTable;

    public const ENV_SANDBOX = 'sandbox';

    public const ENV_PRODUCTION = 'production';

    /** Base du prix eBay : coût fournisseur HT + marge (défaut des nouveaux comptes). */
    public const BASIS_COST = 'cost';

    /** Base du prix eBay : prix de la boutique + majoration (l'ancien mode ; `price_basis` NULL = ce mode). */
    public const BASIS_SHOP = 'shop';

    public const BASES = [self::BASIS_COST, self::BASIS_SHOP];

    /** Marge par défaut sur le coût fournisseur HT (%). */
    public const DEFAULT_SUPPLIER_MARGIN = 20.0;

    /** Frais eBay à couvrir : 0 à 50 % (le diviseur 1 − frais ne doit jamais approcher 0). */
    public const FEES_MAX = 50.0;

    protected $fillable = [
        'website_id', 'environment', 'client_id', 'client_secret', 'ru_name',
        'connected_by_user_id', 'ebay_username', 'access_token', 'refresh_token', 'access_expires_at',
        'refresh_expires_at', 'scopes', 'connected_at', 'marketplace_id', 'currency', 'price_markup_percent',
        'price_basis', 'supplier_margin_percent', 'ebay_fees_percent', 'handling_time_days', 'shipping_service_code', 'ship_from_country', 'ship_from_postal_code', 'ship_from_city',
        'merchant_location_key', 'payment_policy_id', 'return_policy_id', 'fulfillment_policy_id', 'setup_at',
        'auto_sync', 'catalog_sent_at', 'orders_synced_at', 'error',
        'max_quantity_per_sku',
        // Prix minimum eBay (22/11/2026) : sous ce prix, le produit ne part pas sur eBay.
        'min_price',
    ];

    protected $hidden = ['client_secret', 'access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'setup_at' => 'datetime',
            'catalog_sent_at' => 'datetime',
            'orders_synced_at' => 'datetime',
            'price_markup_percent' => 'float',
            'supplier_margin_percent' => 'float',
            'ebay_fees_percent' => 'float',
            'handling_time_days' => 'integer',
            'max_quantity_per_sku' => 'integer',
            'min_price' => 'float',
            'auto_sync' => 'boolean',
        ];
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function isSandbox(): bool
    {
        return $this->environment !== self::ENV_PRODUCTION;
    }

    /** Base du prix eBay ; NULL (comptes créés avant le 13/11/2026) = prix de la boutique, l'ancien comportement. */
    public function priceBasis(): string
    {
        return $this->price_basis === self::BASIS_COST ? self::BASIS_COST : self::BASIS_SHOP;
    }

    /** Plus grande quantité acceptée pour le plafond par SKU. */
    public const MAX_QUANTITY_CAP = 1000;

    /**
     * Plafond de la quantité envoyée à eBay pour chaque SKU (produit simple ou déclinaison), ou NULL = tout le stock
     * CMW. Sert à tenir sous la limite de vente d'un compte eBay neuf (prix x quantité des annonces, erreur 25002).
     */
    public function maxQuantityPerSku(): ?int
    {
        $cap = (int) ($this->max_quantity_per_sku ?? 0);

        return $cap > 0 ? min(self::MAX_QUANTITY_CAP, $cap) : null;
    }

    /** Plus grand prix minimum eBay accepté (€). */
    public const MIN_PRICE_CAP = 100000;

    /**
     * Prix minimum eBay de la boutique (€ TTC), ou NULL = aucun seuil. Un produit dont la déclinaison la plus chère a
     * un prix eBay calculé sous ce seuil ne part pas sur eBay ({@see \Modules\CreateMyWebsite\Services\Ebay\EbaySelection}).
     */
    public function minPrice(): ?float
    {
        $v = (float) ($this->min_price ?? 0);

        return $v > 0 ? round(min((float) self::MIN_PRICE_CAP, $v), 2) : null;
    }

    public function supplierMarginPercent(): float
    {
        return $this->supplier_margin_percent !== null ? max(0.0, (float) $this->supplier_margin_percent) : self::DEFAULT_SUPPLIER_MARGIN;
    }

    public function ebayFeesPercent(): float
    {
        return min(self::FEES_MAX, max(0.0, (float) ($this->ebay_fees_percent ?? 0)));
    }

    /** Les trois clés de l'application eBay sont posées. */
    public function appConfigured(): bool
    {
        return trim((string) $this->client_id) !== ''
            && trim((string) ($this->client_secret ?? '')) !== ''
            && trim((string) $this->ru_name) !== '';
    }

    /** Compte vendeur connecté : un jeton de rafraîchissement présent et pas expiré. */
    public function isConnected(): bool
    {
        if (trim((string) ($this->refresh_token ?? '')) === '') {
            return false;
        }

        return $this->refresh_expires_at === null || $this->refresh_expires_at->isFuture();
    }

    /** Politiques et emplacement d'inventaire prêts : sans eux, eBay refuse toute publication. */
    public function isSetUp(): bool
    {
        return trim((string) $this->merchant_location_key) !== ''
            && trim((string) $this->payment_policy_id) !== ''
            && trim((string) $this->return_policy_id) !== ''
            && trim((string) $this->fulfillment_policy_id) !== '';
    }

    /** Ce que lit un écran ou un outil : jamais un secret ni un jeton. @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'environment' => $this->environment,
            'client_id_configured' => trim((string) $this->client_id) !== '',
            'client_secret_configured' => trim((string) ($this->client_secret ?? '')) !== '',
            'ru_name_configured' => trim((string) $this->ru_name) !== '',
            'app_configured' => $this->appConfigured(),
            'connected' => $this->isConnected(),
            'ebay_username' => $this->ebay_username,
            'connected_at' => $this->connected_at?->toIso8601String(),
            'refresh_expires_at' => $this->refresh_expires_at?->toIso8601String(),
            'marketplace_id' => $this->marketplace_id,
            'currency' => $this->currency,
            'price_basis' => $this->priceBasis(),
            'supplier_margin_percent' => $this->supplierMarginPercent(),
            'ebay_fees_percent' => $this->ebayFeesPercent(),
            'price_markup_percent' => (float) $this->price_markup_percent,
            'handling_time_days' => (int) $this->handling_time_days,
            'max_quantity_per_sku' => $this->maxQuantityPerSku(),
            'min_price' => $this->minPrice(),
            'shipping_service_code' => $this->shipping_service_code,
            'ship_from_country' => $this->ship_from_country,
            'ship_from_postal_code' => $this->ship_from_postal_code,
            'ship_from_city' => $this->ship_from_city,
            'set_up' => $this->isSetUp(),
            'setup_at' => $this->setup_at?->toIso8601String(),
            'policies' => [
                'payment_policy_id' => $this->payment_policy_id,
                'return_policy_id' => $this->return_policy_id,
                'fulfillment_policy_id' => $this->fulfillment_policy_id,
                'merchant_location_key' => $this->merchant_location_key,
            ],
            'auto_sync' => (bool) $this->auto_sync,
            'catalog_sent_at' => $this->catalog_sent_at?->toIso8601String(),
            'orders_synced_at' => $this->orders_synced_at?->toIso8601String(),
            'error' => $this->error,
        ];
    }
}
