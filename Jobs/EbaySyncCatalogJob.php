<?php

namespace Modules\CreateMyWebsite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Services\Ebay\EbayCatalogSync;
use Modules\CreateMyWebsite\Services\Ebay\EbayJournal;

/**
 * Envoi d'un lot de produits sur eBay (`full` : articles, offres, publication ou retrait) ou de leur prix et
 * stock seuls (`price_qty`). « Tout envoyer » découpe le catalogue en lots de {@see self::CHUNK} produits, un
 * job chacun, pour rester sous le délai d'une tâche. Pas de nouvel essai automatique : le journal dit ce qui a
 * été refusé, et le marchand relance.
 */
class EbaySyncCatalogJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const CHUNK = 20;

    public int $tries = 1;

    public int $timeout = 900;

    /** @param  list<int>  $productIds */
    public function __construct(public int $websiteId, public array $productIds, public string $mode = 'full')
    {
        $this->onQueue('product-bulk');
    }

    /**
     * Planifie l'envoi de produits par lots. Rend le nombre de lots.
     *
     * @param  list<int>  $productIds
     */
    public static function dispatchChunks(int $websiteId, array $productIds, string $mode = 'full'): int
    {
        $chunks = array_chunk(array_values(array_unique(array_map('intval', $productIds))), self::CHUNK);
        foreach ($chunks as $i => $chunk) {
            self::dispatch($websiteId, $chunk, $mode)->delay(now()->addSeconds($i * 5));
        }

        return count($chunks);
    }

    public function handle(EbayCatalogSync $sync): void
    {
        $website = Website::query()->find($this->websiteId);
        if ($website === null || $this->productIds === []) {
            return;
        }
        $r = $this->mode === 'price_qty'
            ? $sync->syncPriceQuantity($website, $this->productIds)
            : $sync->sync($website, $this->productIds);
        if (! $r['ok']) {
            EbayJournal::write((int) $website->id, 'sync', 'error', 'Envoi eBay interrompu : '.$r['error']);
            Log::warning('[eBay] Envoi interrompu', ['website_id' => $website->id, 'error' => mb_substr((string) $r['error'], 0, 200)]);

            return;
        }
        // Journal de logs de la boutique (11/12/2026) : une ligne de synthèse par lot envoyé.
        $this->mode === 'price_qty'
            ? EbayJournal::pass((int) $website->id, 'price_qty', [
                'ebay_updated' => (int) ($r['updated'] ?? 0), 'ebay_withdrawn' => (int) ($r['withdrawn'] ?? 0), 'ebay_failed' => (int) ($r['failed'] ?? 0),
            ], ['product_ids' => $this->productIds] + $r)
            : EbayJournal::pass((int) $website->id, 'catalog', [
                'ebay_published' => (int) ($r['published'] ?? 0), 'ebay_sent' => (int) ($r['sent'] ?? 0),
                'ebay_withdrawn' => (int) ($r['withdrawn'] ?? 0), 'ebay_failed' => (int) ($r['failed'] ?? 0),
            ], ['product_ids' => $this->productIds] + $r);
    }
}
