<?php

namespace Modules\CreateMyWebsite\Services\Ebay;

use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;

/**
 * Constantes de l'application « eBay Sync » : adresses des API eBay selon l'environnement, scopes, marché.
 *
 * Une boutique = un compte eBay = une application eBay (clés de la boutique, {@see WebsiteEbayAccount}) :
 * le marchand colle ses clés « Sandbox » pour essayer, puis ses clés « Production ». Rien n'est lu dans `.env`.
 *
 * 🔴 L'URI de retour OAuth n'est PAS une adresse chez eBay : c'est le RuName (nom d'URL de redirection eBay),
 * auquel le marchand associe, dans son compte développeur eBay, l'adresse FIXE {@see self::callbackUrl()}
 * (« Your auth accepted URL » et « Your auth declined URL »).
 */
final class EbayConfig
{
    public const MARKETPLACE = 'EBAY_FR';

    public const CURRENCY = 'EUR';

    public const CONTENT_LANGUAGE = 'fr-FR';

    public const LOCALE = 'fr_FR';

    /** Identifiant du site eBay France pour l'API Trading (GeteBayDetails). */
    public const TRADING_SITE_ID = '71';

    /** Taille des lots des appels « bulk » de l'Inventory API (plafond eBay). */
    public const BULK_SIZE = 25;

    /** Titre d'une annonce eBay : 80 caractères au plus. */
    public const TITLE_MAX = 80;

    /** Photos d'une annonce : 24 au plus. */
    public const IMAGES_MAX = 24;

    /** Valeur des identifiants absents (EAN, MPN) sur eBay France. */
    public const DOES_NOT_APPLY = 'Ne s\'applique pas';

    public const UNBRANDED = 'Sans marque';

    /**
     * EAN absent sur eBay France : libellé local de « Does not apply » (« Ne s'applique pas » y est refusé dans l'EAN,
     * erreur 25002 du 14/11/2026).
     */
    public const EAN_NOT_APPLICABLE = 'Non applicable';

    /**
     * Scopes demandés au vendeur. `api_scope` sert la Taxonomy API (lecture), `commerce.identity.readonly`
     * le nom du compte affiché à l'écran.
     *
     * @var list<string>
     */
    public const SCOPES = [
        'https://api.ebay.com/oauth/api_scope',
        'https://api.ebay.com/oauth/api_scope/sell.inventory',
        'https://api.ebay.com/oauth/api_scope/sell.account',
        'https://api.ebay.com/oauth/api_scope/sell.fulfillment',
        'https://api.ebay.com/oauth/api_scope/commerce.identity.readonly',
    ];

    /** Scope du jeton d'application (client credentials), pour la Taxonomy API. */
    public const APP_SCOPE = 'https://api.ebay.com/oauth/api_scope';

    public static function apiBase(WebsiteEbayAccount $account): string
    {
        return $account->isSandbox() ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com';
    }

    /** L'API Identity vit sous `apiz`. */
    public static function identityBase(WebsiteEbayAccount $account): string
    {
        return $account->isSandbox() ? 'https://apiz.sandbox.ebay.com' : 'https://apiz.ebay.com';
    }

    public static function authBase(WebsiteEbayAccount $account): string
    {
        return $account->isSandbox() ? 'https://auth.sandbox.ebay.com' : 'https://auth.ebay.com';
    }

    public static function tokenUrl(WebsiteEbayAccount $account): string
    {
        return self::apiBase($account).'/identity/v1/oauth2/token';
    }

    /** Chemin du point d'entrée « Marketplace Account Deletion » (routes/ebay-api.php, groupe `api`). */
    public const ACCOUNT_DELETION_PATH = '/api/ebay/account-deletion';

    /**
     * Adresse EXACTE à déclarer chez eBay (Alerts & Notifications > Marketplace Account Deletion). Bâtie sur
     * `app.url` et jamais sur la requête : elle entre dans le calcul de `challengeResponse`, un schéma http derrière
     * le proxy ou un hôte différent ferait échouer la validation d'eBay.
     */
    public static function accountDeletionUrl(): string
    {
        return rtrim((string) config('app.url'), '/').self::ACCOUNT_DELETION_PATH;
    }

    /**
     * Jeton de vérification à déclarer chez eBay avec l'adresse : 43 caractères [A-Za-z0-9_-] (eBay : 32 à 80).
     * Aucun secret nouveau : dérivé de façon déterministe de `app.key`, propre à chaque instance.
     */
    public static function accountDeletionToken(): string
    {
        $raw = hash_hmac('sha256', 'ebay-account-deletion', (string) config('app.key'), true);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** Réponse au défi d'eBay : hex(sha256(challengeCode + verificationToken + endpoint)), dans cet ordre. */
    public static function challengeResponse(string $challengeCode): string
    {
        return hash('sha256', $challengeCode.self::accountDeletionToken().self::accountDeletionUrl());
    }

    /** Adresse de retour OAuth, HORS langue, à déclarer sur le RuName dans le compte développeur eBay. */
    public static function callbackUrl(): string
    {
        try {
            return route('ebay.oauth.callback');
        } catch (\Throwable) {
            return rtrim((string) config('app.url'), '/').'/oauth/ebay/callback';
        }
    }
}
