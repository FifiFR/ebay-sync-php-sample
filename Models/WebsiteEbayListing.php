<?php

namespace Modules\CreateMyWebsite\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un SKU de la boutique sur eBay (produit simple ou déclinaison) : article d'inventaire, offre, annonce.
 *
 * `group_key` = groupe d'articles eBay des déclinaisons d'un même produit (null pour un produit simple).
 * Statuts : pending (jamais envoyé), sent (article et offre créés), published (annonce en ligne),
 * error (refusé, message d'eBay dans `last_error`), withdrawn (annonce retirée). Une ligne `error` qui garde son
 * `listing_id` est une annonce TOUJOURS EN LIGNE dont le dernier envoi a été refusé ({@see self::isLive()}).
 */
class WebsiteEbayListing extends Model
{
    use \Modules\CreateMyWebsite\Support\Database\UsesModuleTable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ERROR = 'error';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_SENT, self::STATUS_PUBLISHED, self::STATUS_ERROR, self::STATUS_WITHDRAWN];

    protected $fillable = [
        'website_id', 'website_product_id', 'website_product_variant_id', 'sku', 'group_key', 'offer_id', 'listing_id',
        'ebay_category_id', 'status', 'price', 'quantity', 'last_error', 'sent_at', 'published_at', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'float',
            'quantity' => 'integer',
            'sent_at' => 'datetime',
            'published_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(WebsiteProduct::class, 'website_product_id');
    }

    /** Annonce en ligne chez eBay, même si son dernier envoi a été refusé (statut `error`). */
    public function isLive(): bool
    {
        return $this->status === self::STATUS_PUBLISHED || ($this->status !== self::STATUS_WITHDRAWN && (string) $this->listing_id !== '');
    }

    /** Lignes à tenir à jour chez eBay : envoyées, publiées, ou en erreur mais toujours en ligne. */
    public function scopeOnEbay(Builder $query): Builder
    {
        return $query->where(static fn (Builder $q) => $q->whereIn('status', [self::STATUS_PUBLISHED, self::STATUS_SENT])
            ->orWhere(static fn (Builder $e) => $e->where('status', self::STATUS_ERROR)->whereNotNull('listing_id')));
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'sku' => $this->sku,
            'product_id' => (int) $this->website_product_id,
            'variant_id' => $this->website_product_variant_id !== null ? (int) $this->website_product_variant_id : null,
            'group_key' => $this->group_key,
            'status' => $this->status,
            'offer_id' => $this->offer_id,
            'listing_id' => $this->listing_id,
            'ebay_category_id' => $this->ebay_category_id,
            'price' => $this->price,
            'quantity' => $this->quantity,
            'last_error' => $this->last_error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'synced_at' => $this->synced_at?->toIso8601String(),
        ];
    }
}
