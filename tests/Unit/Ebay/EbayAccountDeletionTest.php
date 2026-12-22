<?php

namespace Modules\CreateMyWebsite\Tests\Unit\Ebay;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\QueueingDispatcher;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Testing\Fakes\BusFake;
use Modules\CreateMyWebsite\Http\Controllers\EbayAccountDeletionController;
use Modules\CreateMyWebsite\Jobs\EbayAccountDeletionJob;
use Modules\CreateMyWebsite\Models\WebsiteEbayAccount;
use Modules\CreateMyWebsite\Models\WebsiteEbayLog;
use Modules\CreateMyWebsite\Models\WebsiteEbayOrder;
use Modules\CreateMyWebsite\Models\WebsiteOrder;
use Modules\CreateMyWebsite\Services\Ebay\EbayAccountDeletionService;
use Modules\CreateMyWebsite\Services\Ebay\EbayApiClient;
use Modules\CreateMyWebsite\Services\Ebay\EbayConfig;
use Modules\CreateMyWebsite\Services\Ebay\EbayOrderSync;
use Modules\CreateMyWebsite\Support\Tables;
use PHPUnit\Framework\TestCase;

/**
 * eBay « Marketplace Account Deletion » : réponse au défi (calcul attendu recalculé ici), jeton au format eBay,
 * notification signée (vraie clé EC, signature SHA1withECDSA, clé publique servie par un eBay simulé), effacement
 * des données de l'acheteur et du vendeur, refus d'une signature fausse, bruit écarté sans mise en file.
 */
final class EbayAccountDeletionTest extends TestCase
{
    private const APP_URL = 'https://create-my-website.test';

    private HttpFactory $http;

    private BusFake $bus;

    private string $privateKey = '';

    private string $publicPem = '';

    protected function setUp(): void
    {
        parent::setUp();

        $app = new Container;
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('date', new DateFactory);
        $app->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $app->instance('config', new \Illuminate\Config\Repository(['app' => ['url' => self::APP_URL, 'key' => 'base64:'.base64_encode(str_repeat('k', 32))]]));
        $this->http = new HttpFactory;
        $app->instance(HttpFactory::class, $this->http);
        $app->instance('log', new \Psr\Log\NullLogger);
        $app->instance('cache', new CacheRepository(new ArrayStore));
        $app->instance(ResponseFactoryContract::class, new ResponseFactory($this->createMock(ViewFactory::class), $this->createMock(Redirector::class)));
        $this->bus = new BusFake($this->createMock(QueueingDispatcher::class));
        $app->instance(BusDispatcher::class, $this->bus);

        $capsule = new Capsule($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->bind('db.schema', static fn () => $capsule->getConnection()->getSchemaBuilder());

        $capsule->getConnection()->getSchemaBuilder()->create(Tables::name('website_orders'), static function ($t): void {
            $t->id();
            $t->unsignedBigInteger('website_id');
            $t->string('order_number')->nullable();
            $t->string('customer_email')->nullable();
            $t->text('shipping_address')->nullable();
            $t->text('billing_address')->nullable();
            $t->timestamps();
        });
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_100000_create_my_website_ebay_sync.php')->up();
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_200000_create_my_website_ebay_buyer_username.php')->up();
        (require dirname(__DIR__, 3).'/Database/Migrations/2026_11_13_200000_create_my_website_ebay_buyer_username.php')->up(); // idempotente

        // Clé EC jetable, faite à chaque test. PHP Windows n'a pas d'openssl.cnf par défaut : celui livré avec PHP.
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        $key = openssl_pkey_new($options) ?: (is_file($cnf) ? openssl_pkey_new($options + ['config' => $cnf]) : false);
        $this->assertNotFalse($key, 'openssl_pkey_new');
        openssl_pkey_export($key, $this->privateKey, null, is_file($cnf) ? ['config' => $cnf] : []);
        $this->publicPem = (string) openssl_pkey_get_details($key)['key'];
        Carbon::setTestNow('2026-11-13 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Model::clearBootedModels();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_defi_calcul_et_format_du_jeton(): void
    {
        $token = EbayConfig::accountDeletionToken();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32,80}$/', $token);
        $this->assertSame($token, EbayConfig::accountDeletionToken());
        $this->assertSame(self::APP_URL.'/api/ebay/account-deletion', EbayConfig::accountDeletionUrl());

        $expected = hash('sha256', 'test123'.$token.self::APP_URL.'/api/ebay/account-deletion');
        $this->assertSame($expected, EbayConfig::challengeResponse('test123'));

        $response = (new EbayAccountDeletionController)->challenge(Request::create('/api/ebay/account-deletion?challenge_code=test123', 'GET'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertSame(['challengeResponse' => $expected], json_decode((string) $response->getContent(), true));

        $this->assertSame(400, (new EbayAccountDeletionController)->challenge(Request::create('/api/ebay/account-deletion', 'GET'))->getStatusCode());

        // Une autre clé d'instance donne un autre jeton.
        app('config')->set('app.key', 'base64:'.base64_encode(str_repeat('z', 32)));
        $this->assertNotSame($token, EbayConfig::accountDeletionToken());
    }

    public function test_pseudo_inconnu_204_sans_mise_en_file(): void
    {
        $response = $this->notify($this->payload('inconnu'));
        $this->assertSame(204, $response->getStatusCode());
        $this->bus->assertNothingDispatched();
        $this->assertSame(400, $this->notify('pas du json')->getStatusCode());
    }

    public function test_acheteur_et_vendeur_effaces_apres_signature_verifiee(): void
    {
        $this->seed();
        $body = $this->payload('acheteur1');
        $this->assertSame(204, $this->notify($body, $this->sign($body))->getStatusCode());
        $this->bus->assertDispatched(EbayAccountDeletionJob::class);

        $this->fakeEbay();
        $service = new EbayAccountDeletionService(new EbayApiClient);
        $r = $service->handle($body, $this->sign($body));
        $this->assertSame(['status' => 'purged', 'orders' => 1, 'sellers' => 0], $r);
        $order = WebsiteOrder::query()->find(1);
        $this->assertSame('', $order->customer_email);
        $this->assertSame('', $order->shipping_address['name']);
        $this->assertSame('', $order->shipping_address['line1']);
        $this->assertSame('', $order->shipping_address['phone']);
        $this->assertSame('FR', $order->shipping_address['country']);
        $this->assertSame('', $order->billing_address['city']);
        $this->assertNull(WebsiteEbayOrder::query()->first()->buyer_username);
        // L'autre commande n'est pas touchée.
        $this->assertSame('autre@example.test', WebsiteOrder::query()->find(2)->customer_email);
        $this->assertSame(1, WebsiteEbayLog::query()->where('action', 'privacy')->count());

        // Vendeur connecté : jetons et pseudo effacés, pseudo retiré du journal.
        $seller = $this->payload('vendeur1');
        $this->assertSame(['status' => 'purged', 'orders' => 0, 'sellers' => 1], $service->handle($seller, $this->sign($seller)));
        $account = WebsiteEbayAccount::query()->first();
        $this->assertNull($account->ebay_username);
        $this->assertNull($account->refresh_token);
        $this->assertNull($account->access_token);
        $this->assertFalse($account->isConnected());
        $this->assertSame(0, WebsiteEbayLog::query()->where('message', 'like', '%vendeur1%')->count());

        // Rejouée : plus rien à effacer.
        $this->assertSame('no_match', $service->handle($body, $this->sign($body))['status']);
    }

    public function test_signature_fausse_rien_n_est_efface(): void
    {
        $this->seed();
        $this->fakeEbay();
        $service = new EbayAccountDeletionService(new EbayApiClient);
        $body = $this->payload('acheteur1');
        $forged = $this->sign($this->payload('quelquun'));

        $this->assertSame('bad_signature', $service->handle($body, $forged)['status']);
        $this->assertSame('bad_signature', $service->handle($body, '')['status']);
        $this->assertSame('acheteur@example.test', WebsiteOrder::query()->find(1)->customer_email);
        $this->assertSame('acheteur1', WebsiteEbayOrder::query()->first()->buyer_username);
    }

    public function test_pseudo_acheteur_lu_sur_la_commande_ebay(): void
    {
        $this->assertSame('acheteur1', EbayOrderSync::buyerUsername(['buyer' => ['username' => ' acheteur1 ']]));
        $this->assertNull(EbayOrderSync::buyerUsername([]));
        $this->assertNull(EbayAccountDeletionService::usernameOf('{"metadata":{"topic":"AUTRE"}}'));
        $this->assertNotNull(EbayAccountDeletionService::pem("-----BEGIN PUBLIC KEY-----MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE-----END PUBLIC KEY-----"));
    }

    private function seed(): void
    {
        WebsiteEbayAccount::query()->create([
            'website_id' => 9001, 'environment' => 'production', 'client_id' => 'App-ID', 'client_secret' => 'secret', 'ru_name' => 'Ru',
            'ebay_username' => 'vendeur1', 'access_token' => 'ACCESS', 'refresh_token' => 'REFRESH',
            'access_expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addYear(), 'connected_at' => now(),
        ]);
        WebsiteEbayLog::query()->create(['website_id' => 9001, 'action' => 'connect', 'level' => 'success', 'message' => 'Compte eBay connecté : vendeur1 (production).']);
        $address = ['name' => 'Acheteur Fictif', 'first_name' => 'Acheteur', 'last_name' => 'Fictif', 'phone' => '0000000000', 'line1' => '1 rue Exemple', 'line2' => null, 'postal_code' => '00000', 'city' => 'Exempleville', 'state' => null, 'country' => 'FR', 'instructions' => null];
        Capsule::table(Tables::name('website_orders'))->insert([
            ['id' => 1, 'website_id' => 9001, 'order_number' => 'A1', 'customer_email' => 'acheteur@example.test', 'shipping_address' => json_encode($address), 'billing_address' => json_encode($address)],
            ['id' => 2, 'website_id' => 9001, 'order_number' => 'A2', 'customer_email' => 'autre@example.test', 'shipping_address' => json_encode($address), 'billing_address' => json_encode($address)],
        ]);
        WebsiteEbayOrder::query()->create(['website_id' => 9001, 'ebay_order_id' => 'E-1', 'website_order_id' => 1, 'buyer_username' => 'acheteur1']);
        WebsiteEbayOrder::query()->create(['website_id' => 9001, 'ebay_order_id' => 'E-2', 'website_order_id' => 2, 'buyer_username' => 'autre']);
    }

    private function payload(string $username): string
    {
        return (string) json_encode([
            'metadata' => ['topic' => 'MARKETPLACE_ACCOUNT_DELETION', 'schemaVersion' => '1.0', 'deprecated' => false],
            'notification' => [
                'notificationId' => 'n-'.$username, 'eventDate' => '2026-11-13T10:00:00.000Z', 'publishDate' => '2026-11-13T10:00:00.000Z', 'publishAttemptCount' => 1,
                'data' => ['username' => $username, 'userId' => 'U-'.$username, 'eiasToken' => 'EIAS-FICTIF'],
            ],
        ]);
    }

    private function sign(string $body): string
    {
        openssl_sign($body, $signature, $this->privateKey, OPENSSL_ALGO_SHA1);

        return base64_encode((string) json_encode(['alg' => 'ECDSA', 'kid' => 'kid-1', 'signature' => base64_encode($signature), 'digest' => 'SHA1']));
    }

    private function notify(string $body, string $signature = ''): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/api/ebay/account-deletion', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_EBAY_SIGNATURE' => $signature], $body);

        return (new EbayAccountDeletionController)->notify($request, new EbayAccountDeletionService(new EbayApiClient));
    }

    /** eBay simulé : jeton d'application, clé publique (une ligne, marqueurs collés, comme eBay la rend). */
    private function fakeEbay(): void
    {
        $oneLine = str_replace("\n", '', $this->publicPem);
        $this->http->fake(function (HttpRequest $request) use ($oneLine) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/identity/v1/oauth2/token') => HttpFactory::response(['access_token' => 'APP', 'expires_in' => 7200], 200),
                str_ends_with($path, '/commerce/notification/v1/public_key/kid-1') => HttpFactory::response(['algorithm' => 'ECDSA', 'digest' => 'SHA1', 'key' => $oneLine], 200),
                default => HttpFactory::response(['errors' => [['message' => 'inattendu '.$path]]], 500),
            };
        });
    }
}
