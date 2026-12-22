<?php

namespace Modules\CreateMyWebsite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\CreateMyWebsite\Services\Ebay\EbayAccountDeletionService;

/**
 * Notification eBay « Marketplace Account Deletion » qui concerne un compte connu de CMW : signature vérifiée puis
 * données personnelles effacées ({@see EbayAccountDeletionService::handle()}). Clé publique d'eBay injoignable :
 * nouvel essai 15 min plus tard, 3 fois au plus.
 */
class EbayAccountDeletionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public string $raw, public string $signature)
    {
        $this->onQueue('automations');
    }

    public function handle(EbayAccountDeletionService $service): void
    {
        $r = $service->handle($this->raw, $this->signature);
        if ($r['status'] === 'unverifiable' && $this->attempts() < $this->tries) {
            $this->release(900);
        }
    }
}
