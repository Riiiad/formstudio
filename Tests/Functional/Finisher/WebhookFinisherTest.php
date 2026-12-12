<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Finisher\WebhookFinisher;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;

/**
 * The outgoing HTTP client is the real TYPO3 RequestFactory / GuzzleClientFactory, but its
 * transport handler is replaced via TYPO3_CONF_VARS[HTTP][handler], so no network is used.
 */
final class WebhookFinisherTest extends AbstractFinisherTestCase
{
    private const PUBLIC_URL = 'https://93.184.216.34/hook';

    /** @var list<array{request: RequestInterface, options: array<string, mixed>}> */
    private array $sent = [];

    /** @var \Closure(RequestInterface, int): ResponseInterface */
    private \Closure $responder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sent = [];
        $this->responder = static fn(): ResponseInterface => new Response(200, [], 'ok');
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = HandlerStack::create(
            function (RequestInterface $request, array $options) {
                $this->sent[] = ['request' => $request, 'options' => $options];
                return Create::promiseFor(($this->responder)($request, count($this->sent)));
            }
        );
    }

    #[Test]
    public function postsJsonPayloadWithHmacSignatureHeader(): void
    {
        $result = $this->execute(
            ['url' => self::PUBLIC_URL, 'secret' => 's3cr3t'],
            ['uid' => 9, 'identifier' => 'contact', 'title' => 'Contact'],
            ['name' => 'Ada', 'wizard' => ['step_1' => ['email' => 'ada@example.org']]]
        );

        self::assertSame(['dispatched' => true, 'statusCode' => 200, 'attempts' => 1], $result);
        self::assertCount(1, $this->sent);
        $request = $this->sent[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(self::PUBLIC_URL, (string)$request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame('TYPO3-FormKit-Webhook/1.1', $request->getHeaderLine('User-Agent'));

        $body = (string)$request->getBody();
        self::assertSame(hash_hmac('sha256', $body, 's3cr3t'), $request->getHeaderLine('X-FormKit-Signature'));
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('contact', $decoded['formIdentifier']);
        self::assertSame(9, $decoded['formUid']);
        self::assertEqualsWithDelta(time(), $decoded['timestamp'], 5);
        self::assertSame(['name' => 'Ada', 'wizard' => ['step_1' => ['email' => 'ada@example.org']]], $decoded['data']);
    }

    #[Test]
    public function signatureDependsOnTheSecretAndIsOmittedWithoutOne(): void
    {
        $this->execute(['url' => self::PUBLIC_URL, 'secret' => 'one'], ['uid' => 1], ['a' => 'b']);
        $this->execute(['url' => self::PUBLIC_URL, 'secret' => 'two'], ['uid' => 1], ['a' => 'b']);
        $this->execute(['url' => self::PUBLIC_URL], ['uid' => 1], ['a' => 'b']);

        $first = $this->sent[0]['request'];
        $second = $this->sent[1]['request'];
        $third = $this->sent[2]['request'];
        self::assertSame(hash_hmac('sha256', (string)$first->getBody(), 'one'), $first->getHeaderLine('X-FormKit-Signature'));
        self::assertSame(hash_hmac('sha256', (string)$second->getBody(), 'two'), $second->getHeaderLine('X-FormKit-Signature'));
        self::assertFalse($third->hasHeader('X-FormKit-Signature'));
    }

    #[Test]
    public function internalUnderscoreKeysAreNotSentToTheWebhook(): void
    {
        $this->execute(
            ['url' => self::PUBLIC_URL],
            ['uid' => 1, 'identifier' => 'x'],
            ['name' => 'Ada', '_csrfToken' => 'tok', 'group' => ['_hidden' => 1, 'shown' => 2]]
        );

        $data = json_decode((string)$this->sent[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
        self::assertSame(['name' => 'Ada', 'group' => ['shown' => 2]], $data);
    }

    #[Test]
    public function customHeadersAreSanitizedAndCannotOverrideContentTypeOrSignature(): void
    {
        $this->execute(
            [
                'url' => self::PUBLIC_URL,
                'secret' => 'k',
                'customHeaders' => json_encode([
                    'X-Api-Key' => "abc\r\nInjected: yes",
                    'Content-Type' => 'text/plain',
                    "X-Bad\nName" => 'v',
                    'X-Empty' => '',
                ], JSON_THROW_ON_ERROR),
            ],
            ['uid' => 1],
            ['a' => 'b']
        );

        $request = $this->sent[0]['request'];
        self::assertSame('abcInjected: yes', $request->getHeaderLine('X-Api-Key'));
        self::assertFalse($request->hasHeader('Injected'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame('v', $request->getHeaderLine('X-BadName'));
        self::assertFalse($request->hasHeader('X-Empty'));
    }

    #[Test]
    public function plainHttpIsRejectedByDefaultWithoutAnyRequest(): void
    {
        $result = $this->execute(['url' => 'http://93.184.216.34/hook'], ['uid' => 1], ['a' => 'b']);

        self::assertSame(['dispatched' => false, 'reason' => 'Webhook URL scheme is not allowed'], $result);
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function plainHttpCanBeEnabledViaSiteSettingOrConstructorFlagForDevelopment(): void
    {
        $siteRequest = $this->requestWithSettings(['formstudio' => ['security' => ['webhookRequireHttps' => false]]]);
        $viaSetting = $this->execute(['url' => 'http://93.184.216.34/hook'], ['uid' => 1], ['a' => 'b'], $siteRequest);
        self::assertTrue($viaSetting['dispatched']);

        $viaFlag = $this->createFinisher(allowHttp: true)->execute(
            ['url' => 'http://93.184.216.34/hook'],
            ['uid' => 1],
            ['a' => 'b'],
            $this->requestWithSettings([])
        );
        self::assertTrue($viaFlag['dispatched']);
        self::assertCount(2, $this->sent);

        // Even with http enabled, private targets stay blocked
        $stillBlocked = $this->execute(['url' => 'http://127.0.0.1/hook'], ['uid' => 1], ['a' => 'b'], $siteRequest);
        self::assertFalse($stillBlocked['dispatched']);
        self::assertCount(2, $this->sent);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blockedHosts(): array
    {
        return [
            'loopback v4' => ['https://127.0.0.1/hook'],
            'loopback v4 other' => ['https://127.1.2.3/hook'],
            'loopback v6' => ['https://[::1]/hook'],
            'unspecified v4' => ['https://0.0.0.0/hook'],
            'unspecified v6' => ['https://[::]/hook'],
            'rfc1918 10/8' => ['https://10.0.0.5/hook'],
            'rfc1918 172.16/12' => ['https://172.16.0.1/hook'],
            'rfc1918 192.168/16' => ['https://192.168.1.1/hook'],
            'link-local metadata' => ['https://169.254.169.254/latest/meta-data'],
            'link-local v6' => ['https://[fe80::1]/hook'],
            'unique-local v6' => ['https://[fc00::1]/hook'],
            'cgnat low' => ['https://100.64.0.1/hook'],
            'cgnat high' => ['https://100.127.255.254/hook'],
            'multicast v4' => ['https://224.0.0.1/hook'],
            'multicast v6' => ['https://[ff02::1]/hook'],
            'v4-mapped public is conservatively blocked' => ['https://[::ffff:93.184.216.34]/hook'],
            'reserved 240/4' => ['https://240.0.0.1/hook'],
            'v4-mapped loopback' => ['https://[::ffff:127.0.0.1]/hook'],
            'v4-mapped loopback hex' => ['https://[::ffff:7f00:1]/hook'],
            'v4-mapped private' => ['https://[::ffff:10.0.0.1]/hook'],
            'v4-mapped metadata' => ['https://[::ffff:169.254.169.254]/hook'],
            'v4-mapped cgnat' => ['https://[::ffff:100.64.0.1]/hook'],
            'localhost' => ['https://localhost/hook'],
            'localhost uppercase' => ['https://LOCALHOST/hook'],
            'localhost trailing dot' => ['https://localhost./hook'],
            'localhost subdomain' => ['https://app.localhost/hook'],
            'dot local' => ['https://printer.local/hook'],
            'dot internal' => ['https://db.internal/hook'],
            'userinfo trick' => ['https://example.com@127.0.0.1/hook'],
        ];
    }

    #[Test]
    #[DataProvider('blockedHosts')]
    public function privateLoopbackLinkLocalCgnatAndMappedTargetsAreBlocked(string $url): void
    {
        $result = $this->createFinisher(dns: static fn(): array => ['93.184.216.34'])->execute(
            ['url' => $url],
            ['uid' => 1],
            ['a' => 'b'],
            $this->requestWithSettings([])
        );

        self::assertFalse($result['dispatched']);
        self::assertStringStartsWith('Webhook target', (string)$result['reason']);
        self::assertSame([], $this->sent, 'No HTTP request may leave for a blocked target.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedHosts(): array
    {
        return [
            'public v4' => ['https://93.184.216.34/hook'],
            'public v6' => ['https://[2606:2800:220:1:248:1893:25c8:1946]/hook'],
            'just outside cgnat' => ['https://100.128.0.1/hook'],
            'just below cgnat' => ['https://100.63.255.255/hook'],
        ];
    }

    #[Test]
    #[DataProvider('allowedHosts')]
    public function publicIpLiteralTargetsAreAllowed(string $url): void
    {
        $result = $this->execute(['url' => $url], ['uid' => 1], ['a' => 'b']);

        self::assertTrue($result['dispatched']);
        self::assertCount(1, $this->sent);
    }

    #[Test]
    public function hostnamesAreResolvedAndMustResolveOnlyToPublicAddresses(): void
    {
        $resolved = [];
        $dns = static function (string $host) use (&$resolved): array {
            $resolved[] = $host;
            return match ($host) {
                'good.example.org' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
                'rebind.example.org' => ['93.184.216.34', '10.0.0.7'],
                'internal.example.org' => ['192.168.0.10'],
                'mapped.example.org' => ['::ffff:127.0.0.1'],
                default => [],
            };
        };
        $finisher = $this->createFinisher(dns: $dns);
        $request = $this->requestWithSettings([]);
        $run = static fn(string $host): array => $finisher->execute(['url' => 'https://' . $host . '/hook'], ['uid' => 1], ['a' => 'b'], $request);

        self::assertTrue($run('good.example.org')['dispatched']);
        self::assertSame('Webhook target host resolves to a restricted IP', $run('rebind.example.org')['reason']);
        self::assertSame('Webhook target host resolves to a restricted IP', $run('internal.example.org')['reason']);
        self::assertSame('Webhook target host resolves to a restricted IP', $run('mapped.example.org')['reason']);
        self::assertSame('Webhook target host could not be resolved', $run('nxdomain.example.org')['reason']);
        self::assertCount(1, $this->sent);
        self::assertContains('good.example.org', $resolved);
    }

    #[Test]
    public function allowedHostsSiteSettingRestrictsTargetsToListedHostsAndTheirSubdomains(): void
    {
        $finisher = $this->createFinisher(dns: static fn(): array => ['93.184.216.34']);
        $request = $this->requestWithSettings(['formstudio' => ['security' => ['webhookAllowedHosts' => ['hooks.example.org', '*.partner.test']]]]);
        $run = static fn(string $url): array => $finisher->execute(['url' => $url], ['uid' => 1], ['a' => 'b'], $request);

        self::assertTrue($run('https://hooks.example.org/in')['dispatched']);
        self::assertTrue($run('https://eu.hooks.example.org/in')['dispatched']);
        self::assertTrue($run('https://partner.test/in')['dispatched']);
        self::assertTrue($run('https://api.partner.test/in')['dispatched']);
        $sentBeforeBlocked = count($this->sent);

        foreach (['https://evilhooks.example.org/in', 'https://hooks.example.org.evil.test/in', 'https://other.example.org/in', 'https://93.184.216.34/in'] as $blocked) {
            $result = $run($blocked);
            self::assertFalse($result['dispatched'], $blocked);
            self::assertSame('Webhook target host is not in allowlist', $result['reason'], $blocked);
        }
        self::assertCount($sentBeforeBlocked, $this->sent);
    }

    #[Test]
    public function allowedHostsAcceptACommaSeparatedStringAndStillBlockPrivateIps(): void
    {
        $finisher = $this->createFinisher(dns: static fn(): array => ['93.184.216.34']);
        $request = $this->requestWithSettings(['formstudio' => ['security' => ['webhookAllowedHosts' => ' Hooks.Example.org. , other.test ']]]);

        self::assertTrue($finisher->execute(['url' => 'https://hooks.example.org/x'], ['uid' => 1], [], $request)['dispatched']);
        self::assertTrue($finisher->execute(['url' => 'https://other.test/x'], ['uid' => 1], [], $request)['dispatched']);

        $privateAllowListed = $this->createFinisher()->execute(
            ['url' => 'https://127.0.0.1/x'],
            ['uid' => 1],
            [],
            $this->requestWithSettings(['formstudio' => ['security' => ['webhookAllowedHosts' => ['127.0.0.1']]]])
        );
        self::assertFalse($privateAllowListed['dispatched'], 'An allow-list entry must never unlock a private IP.');
    }

    #[Test]
    public function redirectsAreNotFollowed(): void
    {
        $this->responder = static fn(): ResponseInterface => new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data']);

        $result = $this->execute(['url' => self::PUBLIC_URL], ['uid' => 1], ['a' => 'b']);

        self::assertCount(1, $this->sent, 'The Location target must never be requested.');
        self::assertFalse($this->sent[0]['options']['allow_redirects']);
        self::assertSame(302, $result['statusCode']);
        self::assertSame(1, $result['attempts']);
    }

    #[Test]
    public function timeoutDefaultsToTenSecondsAndIsClampedToOneToThirty(): void
    {
        foreach ([[null, 10], [5, 5], ['7', 7], [0, 1], [-4, 1], [100, 30], ['abc', 10]] as [$configured, $expected]) {
            $this->sent = [];
            $config = ['url' => self::PUBLIC_URL];
            if ($configured !== null) {
                $config['timeout'] = $configured;
            }
            $this->execute($config, ['uid' => 1], ['a' => 'b']);
            self::assertSame($expected, $this->sent[0]['options']['timeout'], 'timeout ' . var_export($configured, true));
        }
    }

    #[Test]
    public function transientServerErrorsAreRetriedUpToMaxRetriesAndThenReportedGenerically(): void
    {
        $this->responder = static fn(): ResponseInterface => new Response(503, [], 'upstream secret details');

        $default = $this->execute(['url' => self::PUBLIC_URL], ['uid' => 1], ['a' => 'b']);
        self::assertFalse($default['dispatched']);
        self::assertSame(3, $default['attempts'], 'Default is 2 retries = 3 attempts.');
        self::assertCount(3, $this->sent);
        self::assertSame('HTTP 503 from webhook endpoint', $default['reason']);
        self::assertStringNotContainsString('upstream secret details', (string)json_encode($default));

        foreach ([[0, 1], [1, 2], [99, 6], [-3, 1]] as [$maxRetries, $attempts]) {
            $this->sent = [];
            $result = $this->execute(['url' => self::PUBLIC_URL, 'maxRetries' => $maxRetries], ['uid' => 1], ['a' => 'b']);
            self::assertSame($attempts, $result['attempts'], 'maxRetries ' . $maxRetries);
            self::assertCount($attempts, $this->sent);
        }
    }

    #[Test]
    public function clientErrorsAreNotRetried(): void
    {
        $this->responder = static fn(): ResponseInterface => new Response(404, [], 'nope');

        $result = $this->execute(['url' => self::PUBLIC_URL], ['uid' => 1], ['a' => 'b']);

        self::assertCount(1, $this->sent, 'A permanent 4xx must not be retried.');
        self::assertSame(1, $result['attempts']);
        self::assertSame(404, $result['statusCode']);
    }

    #[Test]
    public function retrySucceedsWhenALaterAttemptReturnsSuccess(): void
    {
        $this->responder = static fn(RequestInterface $r, int $call): ResponseInterface => new Response($call < 3 ? 500 : 204);

        $result = $this->execute(['url' => self::PUBLIC_URL], ['uid' => 1], ['a' => 'b']);

        self::assertSame(['dispatched' => true, 'statusCode' => 204, 'attempts' => 3], $result);
    }

    #[Test]
    public function transportErrorsAreRetriedLoggedAndDoNotLeakExceptionDetails(): void
    {
        $this->responder = static function (): ResponseInterface {
            throw new \RuntimeException('connect() to 10.1.2.3:5432 refused (secret internal topology)');
        };
        $logger = $this->createLogger();

        $result = $this->createFinisher(logger: $logger)->execute(
            ['url' => self::PUBLIC_URL, 'maxRetries' => 1],
            ['uid' => 4],
            ['a' => 'b'],
            $this->requestWithSettings([])
        );

        self::assertSame(['dispatched' => false, 'statusCode' => 0, 'attempts' => 2, 'reason' => 'Webhook delivery failed'], $result);
        self::assertStringNotContainsString('10.1.2.3', (string)json_encode($result));
        self::assertTrue($logger->has('error', 'Webhook delivery failed'));
    }

    #[Test]
    public function blockedTargetsAreLoggedAsWarnings(): void
    {
        $logger = $this->createLogger();

        $this->createFinisher(logger: $logger)->execute(['url' => 'https://127.0.0.1/x'], ['uid' => 4], [], $this->requestWithSettings([]));

        self::assertTrue($logger->has('warning', 'blocked by security policy'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidUrls(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'not a url' => ['not a url'],
            'javascript' => ['javascript:alert(1)'],
            'ftp' => ['ftp://93.184.216.34/x'],
            'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://93.184.216.34/_x'],
            'array' => [['https://93.184.216.34']],
        ];
    }

    #[Test]
    #[DataProvider('invalidUrls')]
    public function invalidOrNonHttpUrlsNeverDispatch(mixed $url): void
    {
        $config = $url === null ? [] : ['url' => $url];

        $result = $this->execute($config, ['uid' => 1], ['a' => 'b']);

        self::assertFalse($result['dispatched']);
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function webhookFailuresNeverLeakIntoThePublicSubmissionResponse(): void
    {
        $this->responder = static function (): ResponseInterface {
            throw new \RuntimeException('internal 10.9.8.7 connection refused');
        };
        $schema = [['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required']];
        $formUid = $this->createForm($schema, [
            ['type' => 'webhook', 'url' => self::PUBLIC_URL, 'secret' => 'topsecret', 'maxRetries' => 0],
            ['type' => 'webhook', 'url' => 'https://127.0.0.1/blocked'],
        ]);
        $controller = $this->createController($this->createRunner([$this->createFinisher()]));

        $response = $this->submit($controller, $formUid, ['name' => 'Ada']);

        self::assertSame(200, $response['status']);
        self::assertSame(['submitted', 'redirectUrl', 'thankYouHtml', 'downloads'], array_keys($response['body']));
        $json = (string)json_encode($response['body']);
        foreach (['10.9.8.7', 'topsecret', '127.0.0.1', 'webhook', 'refused', 'blocked'] as $needle) {
            self::assertStringNotContainsString($needle, $json);
        }
        self::assertCount(1, $this->sent, 'Only the allowed target is contacted.');
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $formRecord
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function execute(array $config, array $formRecord, array $payload, ?ServerRequestInterface $request = null): array
    {
        return $this->createFinisher()->execute(
            ['type' => 'webhook'] + $config,
            $formRecord,
            $payload,
            $request ?? $this->requestWithSettings([])
        );
    }

    /**
     * @param (\Closure(string): list<string>)|null $dns
     */
    private function createFinisher(?\Closure $dns = null, bool $allowHttp = false, ?object $logger = null): WebhookFinisher
    {
        return new WebhookFinisher(
            requestFactory: new RequestFactory(new GuzzleClientFactory()),
            dnsResolver: $dns ?? static fn(): array => [],
            allowHttp: $allowHttp,
            settingsService: new FormstudioSettingsService(),
            logger: $logger instanceof LoggerInterface ? $logger : null,
        );
    }

    /**
     * @param array<string, mixed> $settingsTree
     */
    private function requestWithSettings(array $settingsTree): ServerRequestInterface
    {
        return (new ServerRequest('https://example.org/_formstudio/submit', 'POST'))
            ->withAttribute('site', $this->createSite($settingsTree));
    }
}
