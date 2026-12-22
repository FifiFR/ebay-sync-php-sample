<?php

namespace Modules\CreateMyWebsite\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal de l'application eBay Sync, par produit : envoyé, publié, refusé (avec le message d'eBay), retiré,
 * prix et stock, commande importée, suivi renvoyé. Jamais de jeton ni de secret dans un message.
 */
class WebsiteEbayLog extends Model
{
    use \Modules\CreateMyWebsite\Support\Database\UsesModuleTable;

    public const UPDATED_AT = null;

    protected $fillable = ['website_id', 'website_product_id', 'sku', 'action', 'level', 'message'];

    /** @return array<string, mixed> */
    public function summary(): array
    {
        return [
            'at' => $this->created_at?->toIso8601String(),
            'product_id' => $this->website_product_id !== null ? (int) $this->website_product_id : null,
            'sku' => $this->sku,
            'action' => $this->action,
            'level' => $this->level,
            'message' => $this->message,
        ];
    }
}
