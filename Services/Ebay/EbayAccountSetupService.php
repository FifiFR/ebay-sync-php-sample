<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;

/**
 * Prépare le compte eBay d'une boutique pour la vente (Account API + Inventory API) :
 *
 *  1. inscription aux politiques de vente (`SELLING_POLICY_MANAGEMENT`), sans effet si déjà faite ;
 *  2. politique de PAIEMENT (paiement immédiat, paiements gérés par eBay) ;
 *  3. politique de RETOUR : 14 jours, frais de retour à la charge de l'acheteur, remboursement ;
 *  4. politique de LIVRAISON : gratuite, délai de préparation réglable, service de livraison choisi (sinon le
 *     premier service national valable que donne eBay) ;
 *  5. EMPLACEMENT D'INVENTAIRE (`merchantLocationKey`, obligatoire au publishOffer), pays d'expédition réglable.
 *
 * Une politique existante du même nom est RELUE puis réutilisée (et mise à jour pour la livraison) : relancer
 * la préparation ne crée jamais de doublon chez eBay. Idempotent.
 */
class EbayAccountSetupService
{
    public function __construct(
        private readonly EbayApiClient $client,
        private readonly EbayConnectionService $connections,
    ) {}

    /**
     * @return array{ok: bool, error: string, steps: list<array{step: string, ok: bool, message: string}>}
     */
    public function setup(Website $website): array
    {
        $account = $this->connections->account($website);
        $token = $account !== null ? $this->connections->accessToken($account) : null;
        if ($account === null || $token === null) {
            return ['ok' => false, 'error' => 'not_connected', 'steps' => []];
        }

        $steps = [];
        $optIn = $this->client->call($account, $token, 'POST', '/sell/account/v1/program/opt_in', ['programType' => 'SELLING_POLICY_MANAGEMENT']);
        // Déjà inscrit : eBay répond une erreur « déjà inscrit », ce n'en est pas une.
        $steps[] = ['step' => 'opt_in', 'ok' => true, 'message' => $optIn['ok'] ? 'ok' : $optIn['error']];

        $name = $this->policyName($website);
        $base = [
            'name' => $name,
            'marketplaceId' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE),
            'categoryTypes' => [['name' => 'ALL_EXCLUDING_MOTORS_VEHICLES']],
        ];

        $payment = $this->ensurePolicy($account, $token, 'payment_policy', 'paymentPolicyId', $name, $base + ['immediatePay' => true], false);
        $steps[] = ['step' => 'payment_policy', 'ok' => $payment['id'] !== null, 'message' => $payment['message']];

        $return = $this->ensurePolicy($account, $token, 'return_policy', 'returnPolicyId', $name, $base + [
            'returnsAccepted' => true,
            'returnPeriod' => ['value' => 14, 'unit' => 'DAY'],
            'returnShippingCostPayer' => 'BUYER',
            'refundMethod' => 'MONEY_BACK',
        ], false);
        $steps[] = ['step' => 'return_policy', 'ok' => $return['id'] !== null, 'message' => $return['message']];

        $service = $this->shippingServiceCode($account, $token);
        $fulfillment = ['id' => null, 'message' => 'aucun service de livraison eBay disponible'];
        if ($service !== null) {
            $fulfillment = $this->ensurePolicy($account, $token, 'fulfillment_policy', 'fulfillmentPolicyId', $name, $base + [
                'handlingTime' => ['value' => max(0, (int) $account->handling_time_days), 'unit' => 'DAY'],
                // Obligatoire sur eBay France (erreur 20403 « Global shipping field is null » sinon).
                'globalShipping' => false,
                'shippingOptions' => [[
                    'optionType' => 'DOMESTIC',
                    'costType' => 'FLAT_RATE',
                    'shippingServices' => [[
                        'sortOrder' => 1,
                        'shippingServiceCode' => $service,
                        'freeShipping' => true,
                        'shippingCost' => ['value' => '0.00', 'currency' => (string) ($account->currency ?: EbayConfig::CURRENCY)],
                    ]],
                ]],
            ], true);
        }
        $steps[] = ['step' => 'fulfillment_policy', 'ok' => $fulfillment['id'] !== null, 'message' => $fulfillment['message']];

        $location = $this->ensureLocation($website, $account, $token);
        $steps[] = ['step' => 'location', 'ok' => $location['key'] !== null, 'message' => $location['message']];

        $account->forceFill([
            'payment_policy_id' => $payment['id'] ?? $account->payment_policy_id,
            'return_policy_id' => $return['id'] ?? $account->return_policy_id,
            'fulfillment_policy_id' => $fulfillment['id'] ?? $account->fulfillment_policy_id,
            'merchant_location_key' => $location['key'] ?? $account->merchant_location_key,
            'shipping_service_code' => $account->shipping_service_code ?: $service,
        ]);
        $ok = $payment['id'] !== null && $return['id'] !== null && $fulfillment['id'] !== null && $location['key'] !== null;
        $failed = array_values(array_filter($steps, static fn (array $s): bool => ! $s['ok']));
        $error = $ok ? '' : implode(' | ', array_map(static fn (array $s): string => $s['step'].': '.$s['message'], $failed));
        $account->forceFill(['setup_at' => $ok ? now() : null, 'error' => $ok ? null : mb_substr($error, 0, 500)])->save();

        EbayJournal::write((int) $website->id, 'setup', $ok ? 'success' : 'error', $ok
            ? 'Compte eBay prêt : politiques de paiement, de retour (14 jours, frais acheteur), de livraison gratuite ('.$service.', '.(int) $account->handling_time_days.' j) et emplacement '.$account->merchant_location_key.'.'
            : 'Préparation du compte eBay incomplète : '.$error);

        return ['ok' => $ok, 'error' => $error, 'steps' => $steps];
    }

    /** Prépare le compte s'il ne l'est pas encore. */
    public function ensureReady(Website $website, WebsiteEbayAccount $account): bool
    {
        if ($account->isSetUp() && $account->setup_at !== null) {
            return true;
        }

        return $this->setup($website)['ok'];
    }

    /**
     * Services de livraison nationaux du site eBay France.
     *
     * @return array{ok: bool, error: string, services: list<array{code: string, label: string, carrier: string}>}
     */
    public function shippingServices(Website $website): array
    {
        $account = $this->connections->account($website);
        $token = $account !== null ? $this->connections->accessToken($account) : null;
        if ($account === null || $token === null) {
            return ['ok' => false, 'error' => 'not_connected', 'services' => []];
        }

        return $this->client->shippingServices($account, $token);
    }

    private function policyName(Website $website): string
    {
        return mb_substr('CMW '.((int) $website->id).' '.trim((string) $website->name), 0, 64);
    }

    private function shippingServiceCode(WebsiteEbayAccount $account, string $token): ?string
    {
        $code = trim((string) $account->shipping_service_code);
        if ($code !== '') {
            return $code;
        }
        $list = $this->client->shippingServices($account, $token);

        return $list['services'][0]['code'] ?? null;
    }

    /**
     * Relit les politiques du marché, réutilise celle du même nom (mise à jour si `$update`), sinon la crée.
     *
     * @param  array<string, mixed>  $body
     * @return array{id: string|null, message: string}
     */
    private function ensurePolicy(WebsiteEbayAccount $account, string $token, string $resource, string $idField, string $name, array $body, bool $update): array
    {
        $marketplace = (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE);
        $list = $this->client->call($account, $token, 'GET', '/sell/account/v1/'.$resource, null, ['marketplace_id' => $marketplace]);
        $plural = match ($resource) {
            'payment_policy' => 'paymentPolicies',
            'return_policy' => 'returnPolicies',
            default => 'fulfillmentPolicies',
        };
        foreach ((array) ($list['data'][$plural] ?? []) as $policy) {
            if (is_array($policy) && (string) ($policy['name'] ?? '') === $name && ($policy[$idField] ?? '') !== '') {
                $id = (string) $policy[$idField];
                if ($update) {
                    $u = $this->client->call($account, $token, 'PUT', '/sell/account/v1/'.$resource.'/'.rawurlencode($id), $body);
                    // 20403 « identiques à celles présentes dans le système » : rien à changer, la politique est bonne.
                    if (! $u['ok'] && ! str_contains((string) $u['error'], '20403')) {
                        return ['id' => null, 'message' => $u['error']];
                    }
                }

                return ['id' => $id, 'message' => 'ok'];
            }
        }
        $created = $this->client->call($account, $token, 'POST', '/sell/account/v1/'.$resource, $body);
        $id = (string) ($created['data'][$idField] ?? '');
        // 20403 : une politique au contenu identique existe déjà sous un autre nom : on la réutilise.
        if (! $created['ok'] && str_contains((string) $created['error'], '20403')) {
            foreach ((array) ($list['data'][$plural] ?? []) as $policy) {
                if (is_array($policy) && ($policy[$idField] ?? '') !== '') {
                    return ['id' => (string) $policy[$idField], 'message' => 'ok (politique existante "'.($policy['name'] ?? '').'" réutilisée)'];
                }
            }
        }

        return $created['ok'] && $id !== '' ? ['id' => $id, 'message' => 'ok'] : ['id' => null, 'message' => $created['error']];
    }

    /**
     * Emplacement d'inventaire de la boutique. Sa clé porte l'empreinte de l'adresse : changer de pays
     * d'expédition crée un nouvel emplacement au lieu de modifier un emplacement déjà lié à des offres.
     *
     * @return array{key: string|null, message: string}
     */
    private function ensureLocation(Website $website, WebsiteEbayAccount $account, string $token): array
    {
        $country = strtoupper((string) ($account->ship_from_country ?: 'FR'));
        $postal = trim((string) $account->ship_from_postal_code);
        $city = trim((string) $account->ship_from_city);
        if ($postal === '' && $city === '') {
            return ['key' => null, 'message' => 'code postal ou ville d\'expédition manquant'];
        }
        $key = 'cmw-'.((int) $website->id).'-'.substr(sha1($country.'|'.$postal.'|'.$city), 0, 8);
        if ($account->merchant_location_key === $key) {
            return ['key' => $key, 'message' => 'ok'];
        }
        $existing = $this->client->call($account, $token, 'GET', '/sell/inventory/v1/location/'.rawurlencode($key));
        if ($existing['ok']) {
            return ['key' => $key, 'message' => 'ok'];
        }
        $address = array_filter(['country' => $country, 'postalCode' => $postal ?: null, 'city' => $city ?: null]);
        $created = $this->client->call($account, $token, 'POST', '/sell/inventory/v1/location/'.rawurlencode($key), [
            'location' => ['address' => $address],
            'locationTypes' => ['WAREHOUSE'],
            'name' => mb_substr(trim((string) $website->name) ?: 'Boutique', 0, 100),
            'merchantLocationStatus' => 'ENABLED',
        ]);

        return $created['ok'] ? ['key' => $key, 'message' => 'ok'] : ['key' => null, 'message' => $created['error']];
    }
}
