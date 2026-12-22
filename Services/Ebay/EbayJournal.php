<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Modules\CreateMyWebsite\Models\WebsiteEbayLog;
use Modules\CreateMyWebsite\Services\Journal\JournalPass;
use Modules\CreateMyWebsite\Services\Journal\ShopJournal;

/**
 * Écrit le journal de l'application eBay Sync (écran, outil `ebay_product_status`). Une écriture ratée ne
 * casse jamais l'envoi : le journal est un témoin, pas une étape.
 */
final class EbayJournal
{
    /** Lignes gardées par boutique : au-delà, les plus anciennes partent. */
    public const KEEP = 5000;

    public static function write(int $websiteId, string $action, string $level, string $message, ?int $productId = null, ?string $sku = null): void
    {
        try {
            WebsiteEbayLog::query()->create([
                'website_id' => $websiteId,
                'website_product_id' => $productId,
                'sku' => $sku !== null ? mb_substr($sku, 0, 50) : null,
                'action' => mb_substr($action, 0, 30),
                'level' => in_array($level, ['info', 'success', 'error', 'warning'], true) ? $level : 'info',
                'message' => mb_substr($message, 0, 2000),
            ]);
        } catch (\Throwable) {
            // Table absente (migration pas encore passée) : rien.
        }

        // Journal de logs de la boutique (11/12/2026) : les ERREURS eBay y sont recopiées une à une (le reste du
        // journal eBay, ligne par ligne, reste ici ; la boutique en reçoit une synthèse par passage, {@see self::pass()}).
        if ($level === 'error') {
            app(ShopJournal::class)->record(
                $websiteId,
                ShopJournal::DOMAIN_EBAY,
                'ebay_'.mb_substr($action, 0, 30).'_error',
                (string) __('journal.ebay_error', ['message' => mb_substr($message, 0, 400)]),
                ShopJournal::LEVEL_ERROR,
                array_filter(['product_id' => $productId, 'sku' => $sku, 'action' => $action], static fn ($v): bool => $v !== null),
                'ebay:'.$action,
            );
        }
    }

    /**
     * SYNTHÈSE D'UN PASSAGE eBay au journal de la boutique (envoi du catalogue, prix et stock, commandes) : une ligne,
     * compteurs nuls omis, rien si tout est nul. Voir {@see JournalPass}.
     *
     * @param  array<string, int>  $parts
     * @param  array<string, mixed>  $details
     */
    public static function pass(int $websiteId, string $title, array $parts, array $details = [], ?string $source = null): void
    {
        JournalPass::record($websiteId, ShopJournal::DOMAIN_EBAY, 'ebay_'.$title.'_pass', 'ebay_'.$title, $parts, $details, $source ?? 'ebay:'.$title);
    }

    /** Retire les lignes au-delà de {@see self::KEEP} pour une boutique. */
    public static function prune(int $websiteId): void
    {
        try {
            $cut = WebsiteEbayLog::query()->where('website_id', $websiteId)->orderByDesc('id')->skip(self::KEEP)->value('id');
            if ($cut !== null) {
                WebsiteEbayLog::query()->where('website_id', $websiteId)->where('id', '<=', $cut)->delete();
            }
        } catch (\Throwable) {
        }
    }
}
