<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;

/**
 * Client HTTP des API REST d'eBay (Identity, Account, Inventory, Taxonomy, Fulfillment) et de l'appel Trading
 * `GeteBayDetails` (liste des services de livraison). Aucune règle métier ici.
 *
 * Chaque appel rend la même forme : `['ok' => bool, 'status' => int, 'data' => array, 'error' => string]`.
 * `error` = les messages d'eBay mis bout à bout (c'est ce que lit le journal par produit).
 * 🔴 Jamais de jeton ni de secret dans un journal, une exception ou un retour.
 */
class EbayApiClient
{
    private const TIMEOUT = 40;

    /** Adresse de consentement à ouvrir dans le navigateur du marchand. */
    public function authorizationUrl(WebsiteEbayAccount $account, string $state): string
    {
        return EbayConfig::authBase($account).'/oauth2/authorize?'.http_build_query([
            'client_id' => (string) $account->client_id,
            'redirect_uri' => (string) $account->ru_name,
            'response_type' => 'code',
            'scope' => implode(' ', EbayConfig::SCOPES),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>, error: string} */
    public function exchangeCode(WebsiteEbayAccount $account, string $code): array
    {
        return $this->tokenRequest($account, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => (string) $account->ru_name,
        ]);
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>, error: string} */
    public function refresh(WebsiteEbayAccount $account, string $refreshToken): array
    {
        return $this->tokenRequest($account, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'scope' => implode(' ', EbayConfig::SCOPES),
        ]);
    }

    /**
     * Jeton d'APPLICATION (client credentials), pour la Taxonomy API. Gardé en cache moins de ses 2 h.
     */
    public function applicationToken(WebsiteEbayAccount $account): ?string
    {
        if (! $account->appConfigured()) {
            return null;
        }
        $key = 'ebay_app_token:'.sha1($account->environment.'|'.$account->client_id.'|'.$account->client_secret);
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $r = $this->tokenRequest($account, ['grant_type' => 'client_credentials', 'scope' => EbayConfig::APP_SCOPE]);
        $token = (string) ($r['data']['access_token'] ?? '');
        if (! $r['ok'] || $token === '') {
            return null;
        }
        Cache::put($key, $token, max(60, (int) ($r['data']['expires_in'] ?? 7200) - 300));

        return $token;
    }

    /**
     * Appel REST authentifié.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, scalar>  $query
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: string}
     */
    public function call(WebsiteEbayAccount $account, string $token, string $method, string $path, ?array $body = null, array $query = [], ?string $base = null): array
    {
        $url = ($base ?? EbayConfig::apiBase($account)).$path;
        try {
            $request = Http::timeout(self::TIMEOUT)
                ->withToken($token)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Language' => EbayConfig::CONTENT_LANGUAGE,
                    'Accept-Language' => EbayConfig::CONTENT_LANGUAGE,
                    'X-EBAY-C-MARKETPLACE-ID' => (string) ($account->marketplace_id ?: EbayConfig::MARKETPLACE),
                ]);
            $method = strtoupper($method);
            if ($query !== []) {
                $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
            $response = match ($method) {
                'GET' => $request->get($url),
                'DELETE' => $request->delete($url),
                'PUT' => $request->asJson()->put($url, $body ?? (object) []),
                default => $request->asJson()->post($url, $body ?? (object) []),
            };
        } catch (\Throwable $e) {
            Log::warning('[eBay] Appel en échec réseau', ['path' => $path, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'network: '.mb_substr($e->getMessage(), 0, 200)];
        }

        $json = $response->json();
        $data = is_array($json) ? $json : [];
        // 207 (Multi-Status) des appels bulk : la réponse porte un statut PAR ligne, lu par l'appelant.
        $ok = $response->successful();

        return ['ok' => $ok, 'status' => $response->status(), 'data' => $data, 'error' => $ok ? '' : self::errorText($data, (string) $response->body())];
    }

    /**
     * Services de livraison du site eBay France (Trading `GeteBayDetails`, `ShippingServiceDetails`) :
     * seuls ceux valables à la mise en vente, nationaux.
     *
     * @return array{ok: bool, error: string, services: list<array{code: string, label: string, carrier: string}>}
     */
    public function shippingServices(WebsiteEbayAccount $account, string $token): array
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><GeteBayDetailsRequest xmlns="urn:ebay:apis:eBLBaseComponents">'
            .'<DetailName>ShippingServiceDetails</DetailName></GeteBayDetailsRequest>';
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->withHeaders([
                    'X-EBAY-API-CALL-NAME' => 'GeteBayDetails',
                    'X-EBAY-API-SITEID' => EbayConfig::TRADING_SITE_ID,
                    'X-EBAY-API-COMPATIBILITY-LEVEL' => '1271',
                    'X-EBAY-API-IAF-TOKEN' => $token,
                    'Content-Type' => 'text/xml',
                ])
                ->withBody($xml, 'text/xml')
                ->post(EbayConfig::apiBase($account).'/ws/api.dll');
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'network: '.mb_substr($e->getMessage(), 0, 200), 'services' => []];
        }

        return self::parseShippingServices((string) $response->body());
    }

    /**
     * @return array{ok: bool, error: string, services: list<array{code: string, label: string, carrier: string}>}
     */
    public static function parseShippingServices(string $body): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($body);
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            return ['ok' => false, 'error' => 'réponse illisible', 'services' => []];
        }
        $ack = (string) ($doc->Ack ?? '');
        if ($ack !== 'Success' && $ack !== 'Warning') {
            $msg = (string) ($doc->Errors->LongMessage ?? $doc->Errors->ShortMessage ?? 'erreur eBay');

            return ['ok' => false, 'error' => mb_substr($msg, 0, 300), 'services' => []];
        }
        $out = [];
        foreach ($doc->ShippingServiceDetails ?? [] as $s) {
            if ((string) ($s->ValidForSellingFlow ?? 'false') !== 'true' || (string) ($s->InternationalService ?? 'false') === 'true') {
                continue;
            }
            $code = trim((string) ($s->ShippingService ?? ''));
            if ($code === '') {
                continue;
            }
            $out[] = ['code' => $code, 'label' => trim((string) ($s->Description ?? $code)), 'carrier' => trim((string) ($s->ShippingCarrier ?? ''))];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return ['ok' => true, 'error' => '', 'services' => $out];
    }

    /** Refus d'un compte vendeur que eBay n'a pas encore vérifié : l'action est chez le vendeur, pas dans l'annonce. */
    public const KYC_MESSAGE = 'Compte vendeur eBay pas encore vérifié : eBay bloque toute mise en vente tant que la vérification d\'identité vendeur (KYC / DSA) n\'est pas terminée. À faire sur ebay.fr (Mon eBay > Compte), puis renvoyer.';

    /**
     * Messages d'erreur d'une réponse eBay, en une ligne (REST `errors[]` ou OAuth `error_description`).
     *
     * @param  array<string, mixed>  $data
     */
    public static function errorText(array $data, string $raw = ''): string
    {
        $parts = [];
        foreach ((array) ($data['errors'] ?? []) as $err) {
            if (! is_array($err)) {
                continue;
            }
            // Compte vendeur pas encore vérifié par eBay (DSA / KYC) : rien à corriger dans l'annonce, c'est au
            // vendeur d'agir sur eBay. Constaté le 14/11/2026 sur une boutique (25019, KYC_DSAReq_EUB2C_SYI).
            foreach ((array) ($err['parameters'] ?? []) as $p) {
                if (is_array($p) && str_starts_with((string) ($p['value'] ?? ''), 'KYC_')) {
                    $parts[] = self::KYC_MESSAGE.' ('.$p['value'].')';
                }
            }
            $msg = trim((string) ($err['longMessage'] ?? $err['message'] ?? ''));
            if ($msg === '') {
                continue;
            }
            $params = [];
            foreach ((array) ($err['parameters'] ?? []) as $p) {
                if (is_array($p) && isset($p['name'], $p['value'])) {
                    $params[] = $p['name'].'='.$p['value'];
                }
            }
            $parts[] = (isset($err['errorId']) ? '['.$err['errorId'].'] ' : '').$msg.($params !== [] ? ' ('.implode(', ', $params).')' : '');
        }
        if ($parts === [] && isset($data['error'])) {
            $parts[] = trim((string) $data['error'].' '.(string) ($data['error_description'] ?? ''));
        }
        if ($parts === []) {
            $parts[] = mb_substr(trim(strip_tags($raw)), 0, 300) ?: 'erreur eBay sans message';
        }

        return mb_substr(implode(' | ', array_unique($parts)), 0, 1000);
    }

    /**
     * @param  array<string, string>  $form
     * @return array{ok: bool, status: int, data: array<string, mixed>, error: string}
     */
    private function tokenRequest(WebsiteEbayAccount $account, array $form): array
    {
        if (! $account->appConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'app_not_configured'];
        }
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->asForm()
                ->withBasicAuth((string) $account->client_id, (string) $account->client_secret)
                ->post(EbayConfig::tokenUrl($account), $form);
        } catch (\Throwable $e) {
            Log::warning('[eBay] Jeton OAuth : échec réseau', ['grant' => $form['grant_type'] ?? '', 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'network'];
        }
        $json = $response->json();
        $data = is_array($json) ? $json : [];
        if ($response->successful() && isset($data['access_token'])) {
            return ['ok' => true, 'status' => $response->status(), 'data' => $data, 'error' => ''];
        }

        return ['ok' => false, 'status' => $response->status(), 'data' => [], 'error' => (string) ($data['error'] ?? 'token_error').(isset($data['error_description']) ? ': '.mb_substr((string) $data['error_description'], 0, 200) : '')];
    }
}
