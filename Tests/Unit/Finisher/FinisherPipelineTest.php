<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Finisher;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Rzt\Formstudio\Event\AfterFormSubmissionEvent;
use Rzt\Formstudio\Event\BeforeFinisherExecutionEvent;
use Rzt\Formstudio\Finisher\DownloadFinisher;
use Rzt\Formstudio\Finisher\EmailFinisher;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\Finisher\RedirectFinisher;
use Rzt\Formstudio\Finisher\WebhookFinisher;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

final class FinisherPipelineTest extends TestCase
{
    #[Test]
    public function redirectFinisherResolvesTypoLinkAndExternalTargets(): void
    {
        $finisher = new RedirectFinisher();
        $request = new ServerRequest('https://example.com/_formstudio/submit', 'POST');

        self::assertTrue($finisher->supports('redirect'));
        self::assertFalse($finisher->supports('email'));

        $emptyResult = $finisher->execute(['type' => 'redirect', 'target' => ''], [], [], $request);
        self::assertNull($emptyResult['redirectUrl']);

        $typoLinkResult = $finisher->execute(
            ['type' => 'redirect', 'target' => 't3://page?uid=42'],
            ['uid' => 1, 'identifier' => 'contact'],
            ['name' => 'Ada'],
            $request
        );
        self::assertSame('/?id=42', $typoLinkResult['redirectUrl']);

        $externalResult = $finisher->execute(
            ['type' => 'redirect', 'target' => 'https://typo3.org/thank-you'],
            ['uid' => 1, 'identifier' => 'contact'],
            ['name' => 'Ada'],
            $request
        );
        self::assertSame('https://typo3.org/thank-you', $externalResult['redirectUrl']);
    }

    #[Test]
    public function webhookFinisherSignsPayloadWithHmacSha256AndHandlesInvalidUrls(): void
    {
        $capturedUrl = '';
        $capturedMethod = '';
        $capturedOptions = [];

        $responseMock = self::createStub(ResponseInterface::class);
        $responseMock->method('getStatusCode')->willReturn(202);

        $requestFactoryMock = $this->createMock(RequestFactory::class);
        $requestFactoryMock
            ->expects($this->once())
            ->method('request')
            ->willReturnCallback(static function (string $url, string $method, array $options) use (
                &$capturedUrl,
                &$capturedMethod,
                &$capturedOptions,
                $responseMock
            ): ResponseInterface {
                $capturedUrl = $url;
                $capturedMethod = $method;
                $capturedOptions = $options;
                return $responseMock;
            });

        $finisher = new WebhookFinisher(
            $requestFactoryMock,
            dnsResolver: static fn(string $host): array => ['93.184.216.34']
        );
        $request = new ServerRequest('https://example.com/_formstudio/submit', 'POST');

        // Invalid URL should not trigger HTTP request
        $invalidResult = $finisher->execute(
            ['type' => 'webhook', 'url' => 'not-a-valid-url'],
            ['uid' => 5, 'identifier' => 'lead-form'],
            ['email' => 'lead@example.com'],
            $request
        );
        self::assertFalse($invalidResult['dispatched']);

        // Valid URL with secret should sign body with HMAC-SHA256
        $validResult = $finisher->execute(
            [
                'type' => 'webhook',
                'url' => 'https://hooks.example.com/formkit',
                'secret' => 'top-secret-webhook-key',
            ],
            ['uid' => 5, 'identifier' => 'lead-form'],
            ['email' => 'lead@example.com'],
            $request
        );

        self::assertTrue($validResult['dispatched']);
        self::assertSame(202, $validResult['statusCode']);
        self::assertSame('https://hooks.example.com/formkit', $capturedUrl);
        self::assertSame('POST', $capturedMethod);

        $body = (string)($capturedOptions['body'] ?? '');
        $headers = is_array($capturedOptions['headers'] ?? null) ? $capturedOptions['headers'] : [];
        self::assertSame(
            hash_hmac('sha256', $body, 'top-secret-webhook-key'),
            $headers['X-FormKit-Signature'] ?? null
        );
    }

    #[Test]
    public function finisherRunnerDispatchesEventsAndSupportsPayloadMutationAndAbort(): void
    {
        $redirectFinisher = new RedirectFinisher();
        $request = new ServerRequest('https://example.com/_formstudio/submit', 'POST');

        // 1. Test normal execution with payload/result mutation via PSR-14 events
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof BeforeFinisherExecutionEvent) {
                    $payload = $event->getPayload();
                    $payload['mutatedByEvent'] = true;
                    $event->setPayload($payload);
                }
                if ($event instanceof AfterFormSubmissionEvent) {
                    $results = $event->getFinisherResults();
                    $results['afterEventHook'] = ['processed' => true, 'hadMutation' => $event->getPayload()['mutatedByEvent'] ?? false];
                    $event->setFinisherResults($results);
                }
                return $event;
            }
        };

        $runner = new FinisherRunner([$redirectFinisher], $dispatcher);
        $results = $runner->run(
            ['uid' => 1, 'identifier' => 'contact'],
            ['email' => 'user@example.com'],
            [['type' => 'redirect', 'target' => '/success']],
            $request
        );

        self::assertSame('/success', $results['redirect_0']['redirectUrl'] ?? null);
        self::assertTrue($results['afterEventHook']['processed'] ?? false);
        self::assertTrue($results['afterEventHook']['hadMutation'] ?? false);

        // 2. Test aborting finisher execution via BeforeFinisherExecutionEvent
        $abortingDispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof BeforeFinisherExecutionEvent) {
                    $event->setAborted(true);
                }
                return $event;
            }
        };

        $abortingRunner = new FinisherRunner([$redirectFinisher], $abortingDispatcher);
        $abortedResults = $abortingRunner->run(
            ['uid' => 1, 'identifier' => 'contact'],
            ['email' => 'user@example.com'],
            [['type' => 'redirect', 'target' => '/success']],
            $request
        );

        self::assertSame(['aborted' => true], $abortedResults);
    }

    #[Test]
    public function webhookFinisherRetriesTransientServerErrorsAndPassesCustomHeaders(): void
    {
        $callCount = 0;
        $capturedHeaders = [];

        $response503 = self::createStub(ResponseInterface::class);
        $response503->method('getStatusCode')->willReturn(503);

        $response200 = self::createStub(ResponseInterface::class);
        $response200->method('getStatusCode')->willReturn(200);

        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory
            ->expects($this->exactly(2))
            ->method('request')
            ->willReturnCallback(static function (string $url, string $method, array $options) use (
                &$callCount,
                &$capturedHeaders,
                $response503,
                $response200
            ): ResponseInterface {
                $callCount++;
                $capturedHeaders = is_array($options['headers'] ?? null) ? $options['headers'] : [];
                return $callCount === 1 ? $response503 : $response200;
            });

        $finisher = new WebhookFinisher(
            $requestFactory,
            dnsResolver: static fn(string $host): array => ['93.184.216.34']
        );
        $request = new ServerRequest('https://example.com/_formstudio/submit', 'POST');

        $result = $finisher->execute(
            [
                'type' => 'webhook',
                'url' => 'https://hooks.example.com/retry',
                'maxRetries' => 2,
                'timeout' => 8,
                'customHeaders' => '{"X-Api-Key":"secret-123"}',
            ],
            ['uid' => 2, 'identifier' => 'leads'],
            ['email' => 'lead@example.org'],
            $request
        );

        self::assertTrue($result['dispatched']);
        self::assertSame(200, $result['statusCode']);
        self::assertSame(2, $result['attempts']);
        self::assertSame('secret-123', $capturedHeaders['X-Api-Key'] ?? null);
    }

    #[Test]
    public function emailFinisherResolvesDynamicPlaceholdersAndPreventsHeaderInjection(): void
    {
        $finisher = new EmailFinisher(self::createStub(MailerInterface::class));
        $payload = [
            'full_name' => "Jane\r\nBcc: evil@attacker.tld",
            'email_address' => 'jane@example.org',
            'address' => ['city' => 'Rheintal'],
        ];

        $subject = $finisher->resolvePlaceholders(
            'Thank you {full_name} from {address.city} ({form_title})',
            $payload,
            'Contact Form'
        );
        self::assertStringNotContainsString("\r", $subject);
        self::assertStringNotContainsString("\n", $subject);
        self::assertStringContainsString('Rheintal', $subject);
        self::assertStringContainsString('Contact Form', $subject);

        $recipient = $finisher->resolvePlaceholders('{email_address}', $payload, 'Contact Form');
        self::assertSame('jane@example.org', $recipient);
    }

    #[Test]
    public function redirectFinisherResolvesSpeakingUrlsViaSiteFinderAndPreservesFragments(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router
            ->expects($this->once())
            ->method('generateUri')
            ->with('40', ['ref' => 'form'], 'confirmed')
            ->willReturn(new Uri('https://rvu.example.org/application-received?ref=form#confirmed'));

        $site = self::createStub(Site::class);
        $site->method('getRouter')->willReturn($router);

        $siteFinder = self::createStub(SiteFinder::class);
        $siteFinder->method('getSiteByPageId')->willReturn($site);

        $finisher = new RedirectFinisher($siteFinder);
        $request = new ServerRequest('https://rvu.example.org/_formstudio/submit', 'POST');

        $result = $finisher->execute(
            ['type' => 'redirect', 'target' => 't3://page?uid=40&ref=form#confirmed'],
            ['uid' => 1],
            [],
            $request
        );

        self::assertSame('https://rvu.example.org/application-received?ref=form#confirmed', $result['redirectUrl']);
    }

    #[Test]
    public function downloadFinisherResolvesFalFilesRelativePathsAndRejectsUnsafeUrls(): void
    {
        $publicStorage = self::createStub(ResourceStorage::class);
        $publicStorage->method('isPublic')->willReturn(true);

        $fileMock = self::createStub(File::class);
        $fileMock->method('exists')->willReturn(true);
        $fileMock->method('getStorage')->willReturn($publicStorage);
        $fileMock->method('getPublicUrl')->willReturn('fileadmin/checklists/trockenfutter.pdf');
        $fileMock->method('getName')->willReturn('trockenfutter.pdf');

        $resourceFactory = $this->createMock(ResourceFactory::class);
        $resourceFactory
            ->expects($this->once())
            ->method('getFileObject')
            ->with(12)
            ->willReturn($fileMock);

        $finisher = new DownloadFinisher($resourceFactory);
        $request = new ServerRequest('https://example.org/_formstudio/submit', 'POST');

        self::assertTrue($finisher->supports('download'));

        // FAL t3://file?uid=12 resolution + defaults autoDownload to false
        $falResult = $finisher->execute(
            [
                'type' => 'download',
                'fileUrl' => 't3://file?uid=12',
                'buttonLabel' => 'Checkliste Trockenfutter (PDF)',
                'messageHtml' => '<p>Danke {email}!</p>',
            ],
            ['uid' => 1, 'title' => 'Checkliste'],
            ['email' => 'buyer@example.org'],
            $request
        );
        self::assertTrue($falResult['ready']);
        self::assertSame('/fileadmin/checklists/trockenfutter.pdf', $falResult['download']['url']);
        self::assertSame('trockenfutter.pdf', $falResult['download']['fileName']);
        self::assertSame('Checkliste Trockenfutter (PDF)', $falResult['download']['buttonLabel']);
        self::assertFalse($falResult['download']['autoDownload']);
        self::assertSame('<p>Danke buyer@example.org!</p>', $falResult['thankYouHtml']);

        // Safe relative path
        $relResult = $finisher->execute(
            [
                'type' => 'download',
                'fileUrl' => '/fileadmin/checklists/snacks.pdf',
                'autoDownload' => true,
            ],
            ['uid' => 1, 'title' => 'Checkliste'],
            [],
            $request
        );
        self::assertTrue($relResult['ready']);
        self::assertSame('/fileadmin/checklists/snacks.pdf', $relResult['download']['url']);
        self::assertTrue($relResult['download']['autoDownload']);

        // Unsafe URLs must be rejected
        $xssResult = $finisher->execute(['type' => 'download', 'fileUrl' => 'javascript:alert(1)'], [], [], $request);
        self::assertFalse($xssResult['ready']);

        $traversalResult = $finisher->execute(['type' => 'download', 'fileUrl' => '/fileadmin/../../etc/passwd'], [], [], $request);
        self::assertFalse($traversalResult['ready']);
    }

    #[Test]
    public function finisherRunnerEvaluatesConditionsAndSkipsNonMatchingFinishers(): void
    {
        $downloadFinisher = new DownloadFinisher();
        $passthroughDispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };

        $runner = new FinisherRunner([$downloadFinisher], $passthroughDispatcher);
        $request = new ServerRequest('https://example.org/_formstudio/submit', 'POST');

        $results = $runner->run(
            ['uid' => 1, 'identifier' => 'checkliste'],
            ['product_area' => 'snacks', 'email' => 'lead@example.org'],
            [
                [
                    'type' => 'download',
                    'fileUrl' => '/fileadmin/checkliste-trockenfutter.pdf',
                    'condition' => "\$value.product_area == 'trockenfutter'",
                ],
                [
                    'type' => 'download',
                    'fileUrl' => '/fileadmin/checkliste-snacks.pdf',
                    'condition' => "\$value.product_area == 'snacks'",
                ],
            ],
            $request
        );

        self::assertTrue($results['download_0']['skipped'] ?? false);
        self::assertTrue($results['download_1']['ready'] ?? false);
        self::assertSame('/fileadmin/checkliste-snacks.pdf', $results['download_1']['download']['url'] ?? null);
    }

    #[Test]
    public function webhookFinisherBlocksSsrfAndDisablesRedirectsAndStripsInternalKeys(): void
    {
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects($this->never())->method('request');

        $finisher = new WebhookFinisher(
            $requestFactory,
            dnsResolver: static fn(string $host): array => $host === 'rebind.example.com' ? ['10.0.0.5'] : ['93.184.216.34']
        );
        $request = new ServerRequest('https://example.com/_formstudio/submit', 'POST');

        foreach ([
            'http://hooks.example.com/insecure',
            'https://localhost/admin',
            'https://127.0.0.1/internal',
            'https://169.254.169.254/latest/meta-data/',
            'https://10.0.0.1/secret',
            'https://192.168.1.10/secret',
            'https://100.64.0.1/cgnat',
            'https://[::1]/loopback',
            'https://rebind.example.com/hook',
        ] as $blockedUrl) {
            $res = $finisher->execute(['type' => 'webhook', 'url' => $blockedUrl], ['uid' => 1], ['a' => 'b'], $request);
            self::assertFalse($res['dispatched'], 'Expected SSRF URL to be blocked: ' . $blockedUrl);
        }

        // Verify allow_redirects=false and internal _ keys stripped on valid public HTTPS endpoint
        $capturedOptions = [];
        $okResponse = self::createStub(ResponseInterface::class);
        $okResponse->method('getStatusCode')->willReturn(200);
        $allowFactory = $this->createMock(RequestFactory::class);
        $allowFactory->expects($this->once())->method('request')
            ->willReturnCallback(static function (string $url, string $method, array $options) use (&$capturedOptions, $okResponse): ResponseInterface {
                $capturedOptions = $options;
                return $okResponse;
            });

        $validFinisher = new WebhookFinisher(
            $allowFactory,
            dnsResolver: static fn(string $host): array => ['93.184.216.34']
        );
        $okRes = $validFinisher->execute(
            ['type' => 'webhook', 'url' => 'https://hooks.example.com/safe'],
            ['uid' => 1, 'identifier' => 'safe'],
            ['name' => 'Ada', '__confirmation_review' => ['__summary_view' => null]],
            $request
        );
        self::assertTrue($okRes['dispatched']);
        self::assertFalse($capturedOptions['allow_redirects'] ?? true);
        $decodedBody = json_decode((string)($capturedOptions['body'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('name', $decodedBody['data']);
        self::assertArrayNotHasKey('__confirmation_review', $decodedBody['data']);
    }

    #[Test]
    public function redirectAndDownloadFinishersBlockXssAndFailClosedOnMalformedFinisherConditions(): void
    {
        $request = new ServerRequest('https://example.org/_formstudio/submit', 'POST');

        // RedirectFinisher blocks javascript:, data:, protocol-relative //
        $redirectFinisher = new RedirectFinisher();
        foreach (['javascript:alert(1)', 'data:text/html,<h1>x</h1>', '//evil.com/phish', "/\evil.com"] as $unsafe) {
            $res = $redirectFinisher->execute(['type' => 'redirect', 'target' => $unsafe], [], [], $request);
            self::assertNull($res['redirectUrl'], 'Expected unsafe redirect to be rejected: ' . $unsafe);
        }

        // DownloadFinisher escapes user payload XSS in messageHtml and rejects non-public FAL storage & /typo3 paths
        $privateStorage = self::createStub(ResourceStorage::class);
        $privateStorage->method('isPublic')->willReturn(false);
        $privateFile = self::createStub(File::class);
        $privateFile->method('exists')->willReturn(true);
        $privateFile->method('getStorage')->willReturn($privateStorage);
        $privateFile->method('getPublicUrl')->willReturn('/private/secret.pdf');
        $resourceFactory = self::createStub(ResourceFactory::class);
        $resourceFactory->method('getFileObject')->willReturn($privateFile);

        $downloadFinisher = new DownloadFinisher($resourceFactory);
        self::assertFalse($downloadFinisher->execute(['type' => 'download', 'fileUrl' => 't3://file?uid=99'], [], [], $request)['ready']);
        self::assertFalse($downloadFinisher->execute(['type' => 'download', 'fileUrl' => '/typo3/index.php'], [], [], $request)['ready']);

        $xssDownload = $downloadFinisher->execute(
            [
                'type' => 'download',
                'fileUrl' => '/fileadmin/checklists/safe.pdf',
                'messageHtml' => '<p>Hello {first_name}!</p><script>alert(1)</script>',
            ],
            ['uid' => 1, 'title' => 'Safe'],
            ['first_name' => '<img src=x onerror=alert(2)>'],
            $request
        );
        self::assertTrue($xssDownload['ready']);
        self::assertStringNotContainsString('<script>', $xssDownload['thankYouHtml']);
        self::assertStringNotContainsString('<img', $xssDownload['thankYouHtml']);
        self::assertStringContainsString('&lt;img', $xssDownload['thankYouHtml']);

        // FinisherRunner fails CLOSED on unrecognized condition expressions
        $passthroughDispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $runner = new FinisherRunner([$redirectFinisher], $passthroughDispatcher);
        $runnerResults = $runner->run(
            ['uid' => 1],
            ['role' => 'guest'],
            [
                ['type' => 'redirect', 'target' => '/vip', 'condition' => '$value.items.includes("vip")'],
            ],
            $request
        );
        self::assertTrue($runnerResults['redirect_0']['skipped'] ?? false);
    }

    #[Test]
    public function emailFinisherStripsAddressDelimitersWhenRequested(): void
    {
        $finisher = new EmailFinisher(self::createStub(MailerInterface::class));
        $resolved = $finisher->resolvePlaceholders(
            '{cc_field}',
            ['cc_field' => 'victim1@example.org, victim2@example.org; victim3@example.org'],
            'Contact',
            '',
            true
        );

        self::assertStringNotContainsString(',', $resolved);
        self::assertStringNotContainsString(';', $resolved);
        self::assertFalse(filter_var($resolved, FILTER_VALIDATE_EMAIL));
    }
}
