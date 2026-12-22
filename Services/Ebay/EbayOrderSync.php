<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Modules\CreateMyWebsite\Jobs\PushOrderToFulfillmentJob;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayListing;
use Modules\CreateMyWebsite\Models\WebsiteEbayOrder;
use Modules\CreateMyWebsite\Models\WebsiteOrder;
use Modules\CreateMyWebsite\Models\WebsiteProduct;
use Modules\CreateMyWebsite\Models\WebsiteProductVariant;

/**
 * Commandes eBay (Fulfillment API) : relevé, création dans les commandes CMW de la boutique, renvoi du suivi.
 *
 *  - Relevé : commandes modifiées depuis le dernier passage (30 jours au premier), PAYÉES et non annulées.
 *  - Création : commande CMW `completed` (payée chez eBay), `sales_channel = ebay`, lignes rattachées au produit
 *    et à la déclinaison par le SKU eBay ({@see EbayListingBuilder::sku()}). Elle entre ensuite dans la même
 *    chaîne fournisseur que les commandes de la boutique (commande automatique AliExpress, Alibaba, agent…)
 *    si la boutique l'a allumée. Bac à sable eBay = commande de TEST : jamais commandée chez un fournisseur.
 *  - Silence : l'e-mail « votre colis est expédié » de CMW ne part pas à l'acheteur eBay (`shipping_confirmation_sent_at`
 *    posé à la création) : c'est eBay qui le prévient quand le suivi lui est transmis.
 *  - Suivi : dès que la commande CMW reçoit un numéro de suivi, il part chez eBay (`shipping_fulfillment`).
 *  - Annulation chez eBay d'une commande pas encore expédiée : la commande CMW passe `cancelled`.
 */
class EbayOrderSync
{
    /** Codes transporteur eBay connus, par mot présent dans le transporteur de la commande CMW. */
    private const CARRIERS = [
        'colissimo' => 'Colissimo', 'chronopost' => 'Chronopost', 'la poste' => 'LaPoste', 'laposte' => 'LaPoste',
        'mondial' => 'MondialRelay', 'relais colis' => 'RelaisColis', 'dpd' => 'DPD', 'gls' => 'GLS', 'ups' => 'UPS',
        'dhl' => 'DHL', 'fedex' => 'FedEx', 'tnt' => 'TNT', 'colis prive' => 'ColisPrive', 'colis privé' => 'ColisPrive',
        'yun' => 'YunExpress', 'cainiao' => 'Cainiao', '4px' => '4PX', 'yanwen' => 'Yanwen', 'china post' => 'ChinaPost',
        'ems' => 'EMS', 'postnl' => 'PostNL', 'bpost' => 'Bpost', 'hermes' => 'Hermes', 'evri' => 'Evri',
    ];

    public function __construct(
        private readonly EbayApiClient $client,
        private readonly EbayConnectionService $connections,
    ) {}

    /**
     * Relève les commandes eBay d'une boutique et crée les nouvelles. Puis renvoie les suivis en attente.
     *
     * @return array{ok: bool, error: string, fetched: int, created: int, cancelled: int, tracking_sent: int, skipped: int}
     */
    public function sync(Website $website, ?int $days = null): array
    {
        $out = ['ok' => false, 'error' => '', 'fetched' => 0, 'created' => 0, 'cancelled' => 0, 'tracking_sent' => 0, 'skipped' => 0];
        $account = $this->connections->account($website);
        $token = $account !== null ? $this->connections->accessToken($account) : null;
        if ($account === null || $token === null) {
            $out['error'] = 'not_connected';

            return $out;
        }

        $from = $days !== null
            ? now()->subDays(max(1, min(90, $days)))
            : ($account->orders_synced_at !== null ? Carbon::instance($account->orders_synced_at)->subHours(2) : now()->subDays(30));
        $filter = 'lastmodifieddate:['.$from->copy()->utc()->format('Y-m-d\TH:i:s.v\Z').'..]';
        $offset = 0;
        $startedAt = now();
        do {
            $r = $this->client->call($account, $token, 'GET', '/sell/fulfillment/v1/order', null, ['filter' => $filter, 'limit' => 50, 'offset' => $offset]);
            if (! $r['ok']) {
                $out['error'] = $r['error'];
                EbayJournal::write((int) $website->id, 'orders', 'error', 'Relevé des commandes eBay refusé : '.$r['error']);

                return $out;
            }
            $orders = array_values(array_filter((array) ($r['data']['orders'] ?? []), 'is_array'));
            foreach ($orders as $order) {
                $out['fetched']++;
                $res = $this->apply($website, $account, $order);
                $out[$res] = ($out[$res] ?? 0) + 1;
            }
            $offset += 50;
            $total = (int) ($r['data']['total'] ?? 0);
        } while ($orders !== [] && $offset < $total && $offset < 2000);

        $account->forceFill(['orders_synced_at' => $startedAt])->save();
        $out['tracking_sent'] = $this->pushPendingTracking($website);
        $out['ok'] = true;
        unset($out['unchanged']);

        return $out;
    }

    /**
     * Une commande eBay : créée, annulée, ignorée ou inchangée.
     *
     * @param  array<string, mixed>  $o
     * @return 'created'|'cancelled'|'skipped'|'unchanged'
     */
    public function apply(Website $website, WebsiteEbayAccount $account, array $o): string
    {
        $ebayId = trim((string) ($o['orderId'] ?? ''));
        if ($ebayId === '') {
            return 'skipped';
        }
        $cancelled = in_array((string) ($o['cancelStatus']['cancelState'] ?? ''), ['CANCELED', 'CANCELLED'], true);
        $existing = WebsiteEbayOrder::query()->where('website_id', $website->id)->where('ebay_order_id', $ebayId)->first();
        if ($existing !== null) {
            $existing->forceFill(['ebay_status' => (string) ($o['orderFulfillmentStatus'] ?? $existing->ebay_status)]);
            // Rattrapage des commandes importées avant la colonne (suppression de compte eBay).
            if ($existing->buyer_username === null && self::buyerUsername($o) !== null) {
                $existing->forceFill(['buyer_username' => self::buyerUsername($o)]);
            }
            $existing->save();
            $cmw = $existing->order;
            if ($cancelled && $cmw !== null && in_array((string) $cmw->status, ['pending', 'completed', WebsiteOrder::STATUS_PROCESSING], true) && trim((string) $cmw->tracking_number) === '') {
                $cmw->forceFill(['status' => 'cancelled'])->save();
                EbayJournal::write((int) $website->id, 'orders', 'warning', 'Commande eBay '.$ebayId.' annulée chez eBay : commande '.$cmw->order_number.' passée en annulée.');

                return 'cancelled';
            }

            return 'unchanged';
        }
        if ($cancelled || (string) ($o['orderPaymentStatus'] ?? '') !== 'PAID') {
            return 'skipped';
        }

        $lines = [];
        $lineIds = [];
        foreach ((array) ($o['lineItems'] ?? []) as $li) {
            if (! is_array($li)) {
                continue;
            }
            $lines[] = $this->line($website, $li);
            $lineIds[] = ['id' => (string) ($li['lineItemId'] ?? ''), 'quantity' => (int) ($li['quantity'] ?? 1)];
        }
        $ship = (array) ($o['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] ?? []);
        $addr = (array) ($ship['contactAddress'] ?? []);
        $fullName = trim((string) ($ship['fullName'] ?? ''));
        [$first, $last] = str_contains($fullName, ' ') ? [strstr($fullName, ' ', true), trim((string) strstr($fullName, ' '))] : [$fullName, ''];
        $shipping = [
            'name' => $fullName,
            'first_name' => $first,
            'last_name' => $last,
            'phone' => (string) ($ship['primaryPhone']['phoneNumber'] ?? ''),
            'line1' => (string) ($addr['addressLine1'] ?? ''),
            'line2' => ($addr['addressLine2'] ?? '') !== '' ? (string) $addr['addressLine2'] : null,
            'postal_code' => (string) ($addr['postalCode'] ?? ''),
            'city' => (string) ($addr['city'] ?? ''),
            'state' => ($addr['stateOrProvince'] ?? '') !== '' ? (string) $addr['stateOrProvince'] : null,
            'country' => strtoupper((string) ($addr['countryCode'] ?? 'FR')),
            'instructions' => null,
        ];
        $pricing = (array) ($o['pricingSummary'] ?? []);
        $currency = strtoupper((string) ($pricing['total']['currency'] ?? $account->currency ?? EbayConfig::CURRENCY));
        $isTest = $account->isSandbox();
        $email = trim((string) ($ship['email'] ?? $o['buyer']['buyerRegistrationAddress']['email'] ?? ''));

        try {
            $lines = app(\Modules\CreateMyWebsite\Services\Ecommerce\OrderCostService::class)->freezeOnLines($lines);
        } catch (\Throwable $e) {
            report($e);
        }

        $attributes = [
            'website_id' => (int) $website->id,
            'status' => 'completed',
            'is_test' => $isTest,
            'customer_email' => $email,
            'shipping_address' => $shipping,
            'billing_address' => $shipping,
            'currency' => $currency,
            'market_locale' => 'fr-fr',
            'subtotal' => (float) ($pricing['priceSubtotal']['value'] ?? 0),
            'tax_amount' => (float) ($pricing['tax']['value'] ?? 0),
            'shipping_amount' => (float) ($pricing['deliveryCost']['value'] ?? 0),
            'discount_amount' => abs((float) ($pricing['priceDiscount']['value'] ?? 0)),
            'total' => (float) ($pricing['total']['value'] ?? 0),
            'line_items' => $lines,
            'shipping_method_label' => 'eBay',
            // L'acheteur eBay est prévenu par eBay quand le suivi lui est transmis : CMW ne lui écrit pas.
            'shipping_confirmation_sent_at' => now(),
            'sales_channel' => 'ebay',
        ];

        $order = \Modules\CreateMyWebsite\Support\Orders\OrderNumbering::create(
            $website,
            $isTest,
            static fn (string $number): WebsiteOrder => WebsiteOrder::query()->create($attributes + ['order_number' => $number]),
        );
        WebsiteEbayOrder::query()->create([
            'website_id' => (int) $website->id,
            'ebay_order_id' => $ebayId,
            'website_order_id' => (int) $order->id,
            'ebay_status' => (string) ($o['orderFulfillmentStatus'] ?? ''),
            'line_item_ids' => $lineIds,
            'buyer_username' => self::buyerUsername($o),
        ]);
        EbayJournal::write((int) $website->id, 'orders', 'success', 'Commande eBay '.$ebayId.' importée : commande '.$order->order_number.' ('.number_format((float) $order->total, 2, ',', ' ').' '.$currency.($isTest ? ', bac à sable : commande de test' : '').').');

        // Même chaîne fournisseur que les commandes de la boutique (la tâche ignore les commandes de test).
        try {
            if (app(\Modules\CreateMyWebsite\Services\Fulfillment\FulfillmentGatewayManager::class)->autoPushEnabled($website)) {
                PushOrderToFulfillmentJob::dispatch((int) $order->id);
            }
        } catch (\Throwable $e) {
            Log::warning('[eBay] Commande automatique non planifiée', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
        \Modules\CreateMyWebsite\Services\Notifications\UserNotifier::safely(
            fn ($notifier) => $notifier->sendToWebsiteOwner($website, \Modules\CreateMyWebsite\Notifications\AppNotification::newOrder($order))
        );

        return 'created';
    }

    /**
     * Renvoie à eBay le suivi d'une commande CMW venue d'eBay, s'il est nouveau.
     *
     * @return array{ok: bool, error: string, sent: bool}
     */
    public function pushTracking(WebsiteOrder $order): array
    {
        $link = WebsiteEbayOrder::query()->where('website_order_id', $order->id)->first();
        $tracking = trim((string) $order->tracking_number);
        if ($link === null || $tracking === '' || $link->tracking_number_sent === $tracking) {
            return ['ok' => true, 'error' => '', 'sent' => false];
        }
        $website = $order->website;
        $account = $website !== null ? $this->connections->account($website) : null;
        $token = $account !== null ? $this->connections->accessToken($account) : null;
        if ($website === null || $account === null || $token === null) {
            return ['ok' => false, 'error' => 'not_connected', 'sent' => false];
        }
        $lineItems = array_values(array_filter(array_map(static fn ($l): ?array => is_array($l) && ($l['id'] ?? '') !== '' ? ['lineItemId' => (string) $l['id'], 'quantity' => max(1, (int) ($l['quantity'] ?? 1))] : null, (array) $link->line_item_ids)));
        $r = $this->client->call($account, $token, 'POST', '/sell/fulfillment/v1/order/'.rawurlencode((string) $link->ebay_order_id).'/shipping_fulfillment', [
            'lineItems' => $lineItems,
            'shippedDate' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'shippingCarrierCode' => self::carrierCode((string) $order->tracking_carrier),
            'trackingNumber' => mb_substr(preg_replace('/\s+/', '', $tracking) ?? $tracking, 0, 100),
        ]);
        if (! $r['ok']) {
            $link->forceFill(['error' => mb_substr($r['error'], 0, 500)])->save();
            EbayJournal::write((int) $website->id, 'tracking', 'error', 'Suivi de la commande '.$order->order_number.' refusé par eBay : '.$r['error']);

            return ['ok' => false, 'error' => $r['error'], 'sent' => false];
        }
        $link->forceFill(['tracking_number_sent' => $tracking, 'tracking_sent_at' => now(), 'error' => null])->save();
        EbayJournal::write((int) $website->id, 'tracking', 'success', 'Suivi '.$tracking.' ('.self::carrierCode((string) $order->tracking_carrier).') transmis à eBay pour la commande '.$order->order_number.'.');

        return ['ok' => true, 'error' => '', 'sent' => true];
    }

    /** Renvoie les suivis pas encore transmis d'une boutique. Rend le nombre transmis. */
    public function pushPendingTracking(Website $website): int
    {
        $sent = 0;
        $links = WebsiteEbayOrder::query()->where('website_id', $website->id)->whereNotNull('website_order_id')
            ->where('created_at', '>=', now()->subDays(90))->get();
        foreach ($links as $link) {
            $order = $link->order;
            if ($order === null || trim((string) $order->tracking_number) === '' || $link->tracking_number_sent === trim((string) $order->tracking_number)) {
                continue;
            }
            $sent += $this->pushTracking($order)['sent'] ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Pseudo eBay de l'acheteur (`buyer.username`), ou null.
     *
     * @param  array<string, mixed>  $o
     */
    public static function buyerUsername(array $o): ?string
    {
        $u = trim((string) ($o['buyer']['username'] ?? ''));

        return $u !== '' ? mb_substr($u, 0, 120) : null;
    }

    public static function carrierCode(string $carrier): string
    {
        $c = mb_strtolower(trim($carrier));
        if ($c === '') {
            return 'Other';
        }
        foreach (self::CARRIERS as $needle => $code) {
            if (str_contains($c, $needle)) {
                return $code;
            }
        }

        return 'Other';
    }

    /**
     * Ligne de commande CMW d'une ligne eBay, rattachée au produit et à la déclinaison par le SKU.
     *
     * @param  array<string, mixed>  $li
     * @return array<string, mixed>
     */
    private function line(Website $website, array $li): array
    {
        $sku = trim((string) ($li['sku'] ?? ''));
        $listing = $sku !== '' ? WebsiteEbayListing::query()->where('website_id', $website->id)->where('sku', $sku)->first() : null;
        $product = $listing !== null ? WebsiteProduct::query()->where('website_id', $website->id)->find($listing->website_product_id) : null;
        $variant = $listing?->website_product_variant_id !== null ? WebsiteProductVariant::query()->find($listing->website_product_variant_id) : null;
        $qty = max(1, (int) ($li['quantity'] ?? 1));
        $lineTotal = (float) ($li['lineItemCost']['value'] ?? $li['total']['value'] ?? 0);
        $label = $variant !== null ? implode(' / ', array_map(static fn ($v): string => (string) $v, array_values((array) ($variant->options ?? [])))) : null;

        return array_filter([
            'type' => 'product',
            'product_id' => $product?->id,
            'variant_id' => $variant?->id,
            'name' => $product !== null ? (string) $product->name : (string) ($li['title'] ?? $sku),
            'variant_label' => $label ?: null,
            'variant_label_source' => $label ?: null,
            'source_country' => $product?->source_country,
            'unit_price' => round($lineTotal / $qty, 2),
            'quantity' => $qty,
            'line_total' => $lineTotal,
            'ebay_sku' => $sku !== '' ? $sku : null,
            'ebay_line_item_id' => (string) ($li['lineItemId'] ?? '') ?: null,
        ], static fn ($v) => $v !== null);
    }
}
