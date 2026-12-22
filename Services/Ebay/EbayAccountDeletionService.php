<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayLog;
use Modules\CreateMyWebsite\Models\WebsiteEbayOrder;

/**
 * eBay « Marketplace Account Deletion » : quand un compte eBay est supprimé, eBay prévient TOUTES les applications
 * abonnées (des milliers de notifications par jour, presque toutes sans rapport avec CMW). CMW efface alors ce qu'il
 * garde de ce compte :
 *
 *  - acheteur : commandes eBay importées dont `website_ebay_orders.buyer_username` = le pseudo supprimé. E-mail,
 *    nom, téléphone et adresse de la commande CMW sont vidés (le pays reste, pour la comptabilité) ;
 *  - vendeur connecté : jetons, pseudo et date de connexion du compte eBay de la boutique effacés, pseudo retiré
 *    du journal de la boutique.
 *
 * Tri en deux temps : {@see self::hasData()} (deux requêtes indexées, faites par le contrôleur) écarte le bruit ;
 * seul un pseudo connu part en file ({@see \Modules\CreateMyWebsite\Jobs\EbayAccountDeletionJob}), où la signature
 * `X-EBAY-SIGNATURE` est vérifiée AVANT tout effacement (clé publique eBay lue par la Notification API avec le jeton
 * d'application d'une boutique, en cache 1 jour).
 *
 * 🔴 Le pseudo supprimé n'est écrit ni dans le journal de la boutique ni dans les logs.
 */
class EbayAccountDeletionService
{
    public const TOPIC = 'MARKETPLACE_ACCOUNT_DELETION';

    /** Corps d'une notification au-delà duquel on refuse (eBay en envoie moins de 1 Ko). */
    public const MAX_BODY = 65536;

    public function __construct(private readonly EbayApiClient $client) {}

    /** Pseudo eBay d'une notification de suppression de compte, ou null (corps illisible, autre sujet). */
    public static function usernameOf(string $raw): ?string
    {
        $payload = json_decode($raw, true);
        if (! is_array($payload) || (string) ($payload['metadata']['topic'] ?? '') !== self::TOPIC) {
            return null;
        }
        $username = trim((string) ($payload['notification']['data']['username'] ?? ''));

        return $username !== '' ? mb_substr($username, 0, 120) : null;
    }

    /** CMW garde-t-il quelque chose de ce compte eBay (commande achetée ou compte vendeur connecté) ? */
    public function hasData(string $username): bool
    {
        try {
            return WebsiteEbayOrder::query()->where('buyer_username', $username)->exists()
                || WebsiteEbayAccount::query()->where('ebay_username', $username)->exists();
        } catch (\Throwable $e) {
            // Colonne absente (migration pas encore passée) : on ne garde rien de lisible par pseudo.
            Log::warning('[eBay] Suppression de compte : recherche impossible', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }

    /**
     * Traite une notification : signature vérifiée, puis effacement.
     *
     * @return array{status: 'ignored'|'no_match'|'bad_signature'|'unverifiable'|'purged', orders: int, sellers: int}
     */
    public function handle(string $raw, string $signatureHeader): array
    {
        $out = ['status' => 'ignored', 'orders' => 0, 'sellers' => 0];
        $username = self::usernameOf($raw);
        if ($username === null) {
            return $out;
        }
        if (! $this->hasData($username)) {
            $out['status'] = 'no_match';

            return $out;
        }
        $check = $this->verify($raw, $signatureHeader);
        if ($check !== 'ok') {
            Log::warning('[eBay] Suppression de compte : notification non appliquée', ['reason' => $check]);
            $out['status'] = $check;

            return $out;
        }

        return ['status' => 'purged'] + $this->purge($username);
    }

    /**
     * Efface les données personnelles d'un compte eBay. Idempotent.
     *
     * @return array{orders: int, sellers: int}
     */
    public function purge(string $username): array
    {
        $orders = 0;
        $sellers = 0;
        $perShop = [];

        foreach (WebsiteEbayOrder::query()->where('buyer_username', $username)->get() as $link) {
            $order = $link->order;
            if ($order !== null) {
                $order->forceFill([
                    'customer_email' => '',
                    'shipping_address' => self::blankAddress($order->shipping_address),
                    'billing_address' => self::blankAddress($order->billing_address),
                ])->saveQuietly();
            }
            $link->forceFill(['buyer_username' => null])->saveQuietly();
            $orders++;
            $perShop[(int) $link->website_id]['orders'] = ($perShop[(int) $link->website_id]['orders'] ?? 0) + 1;
        }

        foreach (WebsiteEbayAccount::query()->where('ebay_username', $username)->get() as $account) {
            $account->forceFill([
                'ebay_username' => null, 'access_token' => null, 'refresh_token' => null, 'access_expires_at' => null,
                'refresh_expires_at' => null, 'connected_at' => null, 'connected_by_user_id' => null,
                'error' => 'Compte eBay supprimé chez eBay : connexion effacée.',
            ])->saveQuietly();
            $this->scrubJournal((int) $account->website_id, $username);
            $sellers++;
            $perShop[(int) $account->website_id]['seller'] = true;
        }

        foreach ($perShop as $websiteId => $done) {
            $parts = [];
            if (($done['orders'] ?? 0) > 0) {
                $parts[] = 'données personnelles effacées de '.$done['orders'].' commande(s) eBay';
            }
            if ($done['seller'] ?? false) {
                $parts[] = 'connexion du compte vendeur effacée';
            }
            EbayJournal::write($websiteId, 'privacy', 'warning', 'Compte eBay supprimé chez eBay : '.implode(', ', $parts).'.');
        }
        Log::info('[eBay] Suppression de compte appliquée', ['orders' => $orders, 'sellers' => $sellers]);

        return ['orders' => $orders, 'sellers' => $sellers];
    }

    /**
     * Vérifie `X-EBAY-SIGNATURE` (base64 d'un JSON {alg, kid, signature, digest}) sur le corps BRUT.
     *
     * @return 'ok'|'bad_signature'|'unverifiable'
     */
    public function verify(string $raw, string $header): string
    {
        $decoded = json_decode((string) base64_decode(trim($header), true), true);
        $kid = is_array($decoded) ? trim((string) ($decoded['kid'] ?? '')) : '';
        $signature = is_array($decoded) ? base64_decode((string) ($decoded['signature'] ?? ''), true) : false;
        if ($kid === '' || $signature === false || $signature === '') {
            return 'bad_signature';
        }
        $pem = $this->publicKey($kid);
        if ($pem === null) {
            return 'unverifiable';
        }
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return 'unverifiable';
        }
        $algo = strtoupper((string) ($decoded['digest'] ?? 'SHA1')) === 'SHA256' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        return openssl_verify($raw, $signature, $key, $algo) === 1 ? 'ok' : 'bad_signature';
    }

    /** Clé publique eBay (PEM) d'un `kid`, par la Notification API, en cache 1 jour. Null si aucune boutique ne peut la lire. */
    public function publicKey(string $kid): ?string
    {
        $cacheKey = 'ebay_notification_key:'.sha1($kid);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $accounts = WebsiteEbayAccount::query()->whereNotNull('client_id')->get()
            ->filter(static fn (WebsiteEbayAccount $a): bool => $a->appConfigured())
            ->sortBy(static fn (WebsiteEbayAccount $a): int => $a->isSandbox() ? 1 : 0)
            ->values();
        foreach ($accounts as $account) {
            $token = $this->client->applicationToken($account);
            if ($token === null) {
                continue;
            }
            $r = $this->client->call($account, $token, 'GET', '/commerce/notification/v1/public_key/'.rawurlencode($kid));
            $pem = $r['ok'] ? self::pem((string) ($r['data']['key'] ?? '')) : null;
            if ($pem !== null) {
                Cache::put($cacheKey, $pem, 86400);

                return $pem;
            }
        }

        return null;
    }

    /** Remet en forme PEM la clé rendue par eBay (une seule ligne, marqueurs collés). */
    public static function pem(string $key): ?string
    {
        $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $key) ?? '';
        if ($body === '' || base64_decode($body, true) === false) {
            return null;
        }

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split($body, 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    /**
     * Adresse vidée : seul le pays reste.
     *
     * @return array<string, mixed>
     */
    public static function blankAddress(mixed $address): array
    {
        $country = is_array($address) ? (string) ($address['country'] ?? '') : '';

        return [
            'name' => '', 'first_name' => '', 'last_name' => '', 'phone' => '', 'line1' => '', 'line2' => null,
            'postal_code' => '', 'city' => '', 'state' => null, 'country' => $country, 'instructions' => null,
        ];
    }

    private function scrubJournal(int $websiteId, string $username): void
    {
        try {
            WebsiteEbayLog::query()->where('website_id', $websiteId)->where('message', 'like', '%'.addcslashes($username, '%_\\').'%')
                ->get()->each(static function (WebsiteEbayLog $log) use ($username): void {
                    $log->forceFill(['message' => str_replace($username, '[compte eBay supprimé]', (string) $log->message)])->saveQuietly();
                });
        } catch (\Throwable) {
        }
    }
}
