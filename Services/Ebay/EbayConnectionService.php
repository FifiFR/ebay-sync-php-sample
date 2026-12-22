<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\CreateMyWebsite\Models\Website;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;

/**
 * Compte eBay d'une boutique : réglages de l'application, consentement OAuth « authorization code », jeton
 * d'accès (2 h) rafraîchi tout seul par le jeton de rafraîchissement (environ 18 mois), déconnexion.
 *
 * Une boutique = un compte vendeur eBay. Source unique pour l'écran, le MCP, les tâches et le cron.
 */
class EbayConnectionService
{
    /**
     * Marge avant l'expiration du jeton d'accès (secondes).
     *
     * Le jeton d'accès (2 h) est renouvelé quand il lui reste moins de 45 min : un lot d'envoi peut durer 30 min
     * et repartait avec un jeton expiré en cours de route (erreur 1001,
     * des dizaines d'offres refusées sur une boutique le 17/11/2026).
     */
    private const REFRESH_MARGIN = 2700;

    public function __construct(private readonly EbayApiClient $client) {}

    public function account(Website $website): ?WebsiteEbayAccount
    {
        try {
            return WebsiteEbayAccount::query()->where('website_id', $website->id)->first();
        } catch (\Illuminate\Database\QueryException) {
            return null;
        }
    }

    public function accountOrNew(Website $website): WebsiteEbayAccount
    {
        return $this->account($website) ?? new WebsiteEbayAccount([
            'website_id' => (int) $website->id,
            'environment' => WebsiteEbayAccount::ENV_SANDBOX,
            'marketplace_id' => EbayConfig::MARKETPLACE,
            'currency' => EbayConfig::CURRENCY,
            'price_markup_percent' => 0,
            'price_basis' => WebsiteEbayAccount::BASIS_COST,
            'supplier_margin_percent' => WebsiteEbayAccount::DEFAULT_SUPPLIER_MARGIN,
            'ebay_fees_percent' => 0,
            'handling_time_days' => 3,
            'ship_from_country' => 'FR',
            'auto_sync' => true,
        ]);
    }

    /**
     * État lisible par l'écran et le MCP : jamais un secret ni un jeton.
     *
     * @return array<string, mixed>
     */
    public function status(Website $website): array
    {
        $account = $this->account($website);

        return [
            'website_id' => (int) $website->id,
            'callback_url' => EbayConfig::callbackUrl(),
            'configured' => $account !== null,
            'account' => ($account ?? $this->accountOrNew($website))->summary(),
        ];
    }

    /**
     * Enregistre les réglages. Un champ absent ne change pas ; `client_secret` vide ne l'efface pas
     * (`clear_client_secret` le fait). Changer d'environnement ou de client_id oublie la connexion et les
     * politiques : ce n'est plus le même compte eBay.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveSettings(Website $website, array $input): WebsiteEbayAccount
    {
        $account = $this->accountOrNew($website);
        $changesAccount = false;

        if (array_key_exists('environment', $input) && $input['environment'] !== null) {
            $env = (string) $input['environment'];
            if (! in_array($env, [WebsiteEbayAccount::ENV_SANDBOX, WebsiteEbayAccount::ENV_PRODUCTION], true)) {
                throw new InvalidArgumentException('environment: sandbox ou production.');
            }
            $changesAccount = $changesAccount || ($account->exists && $account->environment !== $env);
            $account->environment = $env;
        }
        if (array_key_exists('client_id', $input) && $input['client_id'] !== null) {
            $id = trim((string) $input['client_id']);
            if (mb_strlen($id) > 200) {
                throw new InvalidArgumentException('client_id: 200 caractères au plus.');
            }
            $changesAccount = $changesAccount || ($account->exists && (string) $account->client_id !== $id);
            $account->client_id = $id;
        }
        if (! empty($input['clear_client_secret'])) {
            $account->client_secret = null;
        } elseif (isset($input['client_secret']) && trim((string) $input['client_secret']) !== '') {
            $account->client_secret = trim((string) $input['client_secret']);
        }
        if (array_key_exists('ru_name', $input) && $input['ru_name'] !== null) {
            $account->ru_name = mb_substr(trim((string) $input['ru_name']), 0, 200);
        }
        if (array_key_exists('price_markup_percent', $input) && $input['price_markup_percent'] !== null) {
            $m = (float) $input['price_markup_percent'];
            if ($m < 0 || $m > 300) {
                throw new InvalidArgumentException('price_markup_percent: de 0 à 300.');
            }
            $account->price_markup_percent = round($m, 2);
        }
        if (array_key_exists('price_basis', $input) && $input['price_basis'] !== null && $input['price_basis'] !== '') {
            $basis = (string) $input['price_basis'];
            if (! in_array($basis, WebsiteEbayAccount::BASES, true)) {
                throw new InvalidArgumentException('price_basis: cost (coût fournisseur + marge) ou shop (prix de la boutique + majoration).');
            }
            $account->price_basis = $basis;
        }
        if (array_key_exists('supplier_margin_percent', $input) && $input['supplier_margin_percent'] !== null && $input['supplier_margin_percent'] !== '') {
            $m = (float) $input['supplier_margin_percent'];
            if ($m < 0 || $m > 300) {
                throw new InvalidArgumentException('supplier_margin_percent: de 0 à 300.');
            }
            $account->supplier_margin_percent = round($m, 2);
        }
        if (array_key_exists('ebay_fees_percent', $input) && $input['ebay_fees_percent'] !== null && $input['ebay_fees_percent'] !== '') {
            $f = (float) $input['ebay_fees_percent'];
            if ($f < 0 || $f > WebsiteEbayAccount::FEES_MAX) {
                throw new InvalidArgumentException('ebay_fees_percent: de 0 à 50.');
            }
            $account->ebay_fees_percent = round($f, 2);
        }
        // Plafond de quantité par SKU : 0 = tout le stock CMW (NULL en base).
        if (array_key_exists('max_quantity_per_sku', $input) && $input['max_quantity_per_sku'] !== null && $input['max_quantity_per_sku'] !== '') {
            $q = (int) $input['max_quantity_per_sku'];
            if ($q < 0 || $q > WebsiteEbayAccount::MAX_QUANTITY_CAP) {
                throw new InvalidArgumentException('max_quantity_per_sku: de 0 (tout le stock) à '.WebsiteEbayAccount::MAX_QUANTITY_CAP.'.');
            }
            $account->max_quantity_per_sku = $q > 0 ? $q : null;
        }
        // Prix minimum eBay (€ TTC) : vide ou 0 = aucun seuil (NULL en base). Voir EbaySelection.
        $minPriceChanged = false;
        if (array_key_exists('min_price', $input) && $input['min_price'] !== null) {
            $raw = is_string($input['min_price']) ? str_replace(',', '.', trim($input['min_price'])) : $input['min_price'];
            if ($raw !== '' && ! is_numeric($raw)) {
                throw new InvalidArgumentException('min_price: un montant en euros, de 0 (aucun seuil) à '.WebsiteEbayAccount::MIN_PRICE_CAP.'.');
            }
            $mp = $raw === '' ? 0.0 : (float) $raw;
            if ($mp < 0 || $mp > WebsiteEbayAccount::MIN_PRICE_CAP) {
                throw new InvalidArgumentException('min_price: de 0 (aucun seuil) à '.WebsiteEbayAccount::MIN_PRICE_CAP.' €.');
            }
            $new = $mp > 0 ? round($mp, 2) : null;
            $minPriceChanged = $account->minPrice() !== $new;
            $account->min_price = $new;
        }
        $policyChanged = false;
        if (array_key_exists('handling_time_days', $input) && $input['handling_time_days'] !== null) {
            $h = (int) $input['handling_time_days'];
            if ($h < 0 || $h > 30) {
                throw new InvalidArgumentException('handling_time_days: de 0 à 30.');
            }
            $policyChanged = $policyChanged || (int) $account->handling_time_days !== $h;
            $account->handling_time_days = $h;
        }
        if (array_key_exists('shipping_service_code', $input) && $input['shipping_service_code'] !== null) {
            $code = mb_substr(trim((string) $input['shipping_service_code']), 0, 120);
            $policyChanged = $policyChanged || (string) $account->shipping_service_code !== $code;
            $account->shipping_service_code = $code !== '' ? $code : null;
        }
        $locationChanged = false;
        if (array_key_exists('ship_from_country', $input) && $input['ship_from_country'] !== null) {
            $c = strtoupper(trim((string) $input['ship_from_country']));
            if (preg_match('/^[A-Z]{2}$/', $c) !== 1) {
                throw new InvalidArgumentException('ship_from_country: code pays ISO à 2 lettres (FR, CN…).');
            }
            $locationChanged = $locationChanged || (string) $account->ship_from_country !== $c;
            $account->ship_from_country = $c;
        }
        foreach (['ship_from_postal_code' => 20, 'ship_from_city' => 120] as $field => $max) {
            if (array_key_exists($field, $input) && $input[$field] !== null) {
                $v = mb_substr(trim((string) $input[$field]), 0, $max);
                $locationChanged = $locationChanged || (string) $account->{$field} !== $v;
                $account->{$field} = $v !== '' ? $v : null;
            }
        }
        if (array_key_exists('auto_sync', $input) && $input['auto_sync'] !== null) {
            $account->auto_sync = (bool) $input['auto_sync'];
        }

        if ($changesAccount) {
            $account->forceFill([
                'access_token' => null, 'refresh_token' => null, 'access_expires_at' => null, 'refresh_expires_at' => null,
                'ebay_username' => null, 'connected_at' => null, 'scopes' => null,
                'payment_policy_id' => null, 'return_policy_id' => null, 'fulfillment_policy_id' => null,
                'merchant_location_key' => null, 'setup_at' => null,
            ]);
        }
        // La politique de livraison et l'emplacement se refont au prochain « Préparer le compte » ou envoi.
        if ($policyChanged) {
            $account->setup_at = null;
        }
        if ($locationChanged) {
            $account->merchant_location_key = null;
            $account->setup_at = null;
        }
        $account->website_id = (int) $website->id;
        $account->save();

        // Seuil changé, synchro automatique allumée : les annonces que le seuil retire désormais sont retirées, et celles
        // qu'il laisse repasser sont republiées, sans attendre « Tout envoyer ».
        if ($minPriceChanged && (bool) $account->auto_sync && $account->isConnected()) {
            try {
                $ids = EbaySelection::reconcileIds($website, $account);
                if ($ids !== []) {
                    \Modules\CreateMyWebsite\Jobs\EbaySyncCatalogJob::dispatchChunks((int) $website->id, $ids);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[eBay] Renvoi après changement du prix minimum impossible', ['website_id' => $website->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $account;
    }

    /** @return array{url: string, state: string} */
    public function authorizationUrl(WebsiteEbayAccount $account): array
    {
        if (! $account->appConfigured()) {
            throw new InvalidArgumentException('app_not_configured');
        }
        $state = Str::random(40);

        return ['url' => $this->client->authorizationUrl($account, $state), 'state' => $state];
    }

    /**
     * Échange le code du retour eBay et range les jetons de la boutique.
     *
     * @return array{ok: bool, error?: string}
     */
    public function exchangeCode(Website $website, User $user, string $code): array
    {
        $account = $this->account($website);
        if ($account === null || ! $account->appConfigured()) {
            return ['ok' => false, 'error' => 'app_not_configured'];
        }
        $r = $this->client->exchangeCode($account, $code);
        if (! $r['ok']) {
            $account->forceFill(['error' => mb_substr('connexion: '.$r['error'], 0, 500)])->save();
            EbayJournal::write((int) $website->id, 'connect', 'error', 'Connexion refusée par eBay : '.$r['error']);

            return ['ok' => false, 'error' => $r['error']];
        }
        $this->storeTokens($account, $r['data']);
        $account->forceFill(['connected_by_user_id' => $user->id, 'connected_at' => now(), 'error' => null, 'scopes' => mb_substr(implode(' ', EbayConfig::SCOPES), 0, 1000)]);
        $account->save();

        $identity = $this->client->call($account, (string) $account->access_token, 'GET', '/commerce/identity/v1/user/', null, [], EbayConfig::identityBase($account));
        if ($identity['ok'] && ($identity['data']['username'] ?? '') !== '') {
            $account->forceFill(['ebay_username' => mb_substr((string) $identity['data']['username'], 0, 120)])->save();
        }
        EbayJournal::write((int) $website->id, 'connect', 'success', 'Compte eBay connecté'.($account->ebay_username ? ' : '.$account->ebay_username : '').' ('.$account->environment.').');

        return ['ok' => true];
    }

    /** Jeton d'accès valable (rafraîchi au besoin), ou null : connexion absente, expirée ou révoquée. */
    public function accessToken(WebsiteEbayAccount $account): ?string
    {
        if (! $account->isConnected() || ! $account->appConfigured()) {
            return null;
        }
        $access = trim((string) ($account->access_token ?? ''));
        if ($access !== '' && $account->access_expires_at !== null && $account->access_expires_at->getTimestamp() - self::REFRESH_MARGIN > now()->getTimestamp()) {
            return $access;
        }
        $r = $this->client->refresh($account, (string) $account->refresh_token);
        if (! $r['ok']) {
            $account->forceFill(['error' => mb_substr('rafraîchissement: '.$r['error'], 0, 500)]);
            if (str_starts_with($r['error'], 'invalid_grant')) {
                $account->forceFill(['refresh_token' => null, 'access_token' => null]);
            }
            $account->save();

            return null;
        }
        $this->storeTokens($account, $r['data']);
        $account->forceFill(['error' => null])->save();

        return (string) $account->access_token;
    }

    /** Oublie les jetons (eBay ne propose pas de révocation par API : le vendeur retire l'accès dans son compte). */
    public function disconnect(Website $website): void
    {
        $account = $this->account($website);
        if ($account === null) {
            return;
        }
        $account->forceFill([
            'access_token' => null, 'refresh_token' => null, 'access_expires_at' => null, 'refresh_expires_at' => null,
            'connected_at' => null,
        ])->save();
        EbayJournal::write((int) $website->id, 'connect', 'info', 'Compte eBay déconnecté.');
    }

    /** @param  array<string, mixed>  $data */
    private function storeTokens(WebsiteEbayAccount $account, array $data): void
    {
        $now = CarbonImmutable::now();
        $account->forceFill([
            'access_token' => (string) ($data['access_token'] ?? ''),
            'access_expires_at' => $now->addSeconds(max(60, (int) ($data['expires_in'] ?? 7200))),
        ]);
        // Un rafraîchissement ne rend pas de nouveau jeton de rafraîchissement : on garde l'ancien et son échéance.
        if (isset($data['refresh_token']) && (string) $data['refresh_token'] !== '') {
            $account->forceFill([
                'refresh_token' => (string) $data['refresh_token'],
                'refresh_expires_at' => $now->addSeconds(max(60, (int) ($data['refresh_token_expires_in'] ?? 47304000))),
            ]);
        }
    }
}
