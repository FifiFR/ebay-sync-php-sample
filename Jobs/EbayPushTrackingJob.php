<?php

namespace Modules\CreateMyWebsite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\CreateMyWebsite\Models\WebsiteOrder;
use Modules\CreateMyWebsite\Services\Ebay\EbayOrderSync;

/**
 * Renvoie à eBay le numéro de suivi d'une commande venue d'eBay, dès qu'elle en reçoit un. Le cron
 * `ebay:sync-orders` rattrape un envoi raté.
 */
class EbayPushTrackingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $orderId)
    {
        $this->onQueue('automations');
    }

    public function handle(EbayOrderSync $sync): void
    {
        $order = WebsiteOrder::query()->find($this->orderId);
        if ($order !== null) {
            $r = $sync->pushTracking($order);
            // Journal de logs de la boutique (12/12/2026) : le refus est déjà recopié par EbayJournal, ici la réussite.
            if (($r['ok'] ?? false) && ($r['sent'] ?? false)) {
                $J = \Modules\CreateMyWebsite\Services\Journal\ShopJournal::class;
                app($J)->record((int) $order->website_id, $J::DOMAIN_EBAY, 'ebay_tracking_pushed',
                    (string) __('journal_auto.job_ebay_tracking_pushed', ['order' => (string) $order->order_number]),
                    $J::LEVEL_DONE, ['order_id' => (int) $order->id, 'carrier' => (string) $order->tracking_carrier], 'job-ebay-push-tracking');
            }
        }
    }
}
