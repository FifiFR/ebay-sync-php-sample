<?php

namespace Modules\CreateMyWebsite\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Services\Ebay\EbayOrderSync;
use Throwable;

/**
 * Application eBay Sync, toutes les 15 minutes : relève les commandes eBay de chaque boutique connectée, crée les
 * nouvelles dans ses commandes CMW (source eBay) et renvoie à eBay les numéros de suivi pas encore transmis.
 */
class SyncEbayOrdersCommand extends Command
{
    protected $signature = 'ebay:sync-orders {--website= : Une seule boutique (id)} {--days= : Relire les N derniers jours (1 à 90)}';

    protected $description = 'eBay Sync : relève les commandes eBay et renvoie les suivis.';

    public function handle(EbayOrderSync $sync): int
    {
        if (! Schema::hasTable((new WebsiteEbayAccount)->getTable())) {
            return self::SUCCESS;
        }
        $accounts = WebsiteEbayAccount::query()
            ->whereNotNull('refresh_token')
            ->when($this->option('website'), fn ($q) => $q->where('website_id', (int) $this->option('website')))
            ->get();

        foreach ($accounts as $account) {
            if (! $account->isConnected()) {
                continue;
            }
            $website = Website::query()->find($account->website_id);
            if (! $website instanceof Website) {
                continue;
            }
            try {
                $r = $sync->sync($website, $this->option('days') !== null ? (int) $this->option('days') : null);
                $this->line(sprintf('Boutique %d : %s, %d lues, %d créées, %d annulées, %d suivis transmis%s',
                    $website->id, $r['ok'] ? 'ok' : 'échec', $r['fetched'], $r['created'], $r['cancelled'], $r['tracking_sent'],
                    $r['error'] !== '' ? ' ('.mb_substr($r['error'], 0, 150).')' : ''));
                // Journal de logs de la boutique (11/12/2026) : synthèse du passage, seulement s'il a changé quelque chose.
                \Modules\CreateMyWebsite\Services\Ebay\EbayJournal::pass((int) $website->id, 'orders', [
                    'ebay_orders_created' => (int) $r['created'], 'ebay_orders_cancelled' => (int) $r['cancelled'], 'ebay_tracking_sent' => (int) $r['tracking_sent'],
                ], $r, 'ebay:sync-orders');
            } catch (Throwable $e) {
                $this->error('Boutique '.$website->id.' : '.mb_substr($e->getMessage(), 0, 200));
            }
        }

        return self::SUCCESS;
    }
}
