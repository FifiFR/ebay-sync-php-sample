<?php

namespace Modules\CreateMyWebsite\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Une commande eBay rapatriée : son identifiant eBay, la commande CMW créée, les lignes eBay (pour renvoyer
 * le suivi), le numéro de suivi déjà transmis à eBay et le pseudo eBay de l'acheteur (`buyer_username`, lu par
 * {@see \Modules\CreateMyWebsite\Services\Ebay\EbayAccountDeletionService} quand eBay signale un compte supprimé).
 */
class WebsiteEbayOrder extends Model
{
    use \Modules\CreateMyWebsite\Support\Database\UsesModuleTable;

    protected $fillable = [
        'website_id', 'ebay_order_id', 'website_order_id', 'ebay_status', 'line_item_ids',
        'tracking_number_sent', 'tracking_sent_at', 'error', 'buyer_username',
    ];

    protected function casts(): array
    {
        return ['line_item_ids' => 'array', 'tracking_sent_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(WebsiteOrder::class, 'website_order_id');
    }
}
