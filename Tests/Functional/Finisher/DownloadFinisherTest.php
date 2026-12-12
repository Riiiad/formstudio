<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rzt\Formstudio\Finisher\DownloadFinisher;
use Rzt\Formstudio\Middleware\FormSubmissionMiddleware;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SignedDownloadService;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class DownloadFinisherTest extends AbstractFinisherTestCase
{
    #[Test]
    public function publicFalFileResolvesToItsPublicUrl(): void
    {
        $result = $this->createFinisher([5 => $this->file('whitepaper.pdf', true, 'fileadmin/docs/whitepaper.pdf')])
            ->execute(['type' => 'download', 'fileUrl' => 't3://file?uid=5'], ['uid' => 1, 'title' => 'Form'], [], $this->request());

        self::assertTrue($result['ready']);
        self::assertSame('/fileadmin/docs/whitepaper.pdf', $result['download']['url']);
        self::assertSame('whitepaper.pdf', $result['download']['fileName']);
        self::assertSame('Download whitepaper.pdf', $result['download']['buttonLabel']);
        self::assertFalse($result['download']['autoDownload']);
        self::assertArrayNotHasKey('thankYouHtml', $result);
    }

    #[Test]
    public function allFileReferenceNotationsAreResolved(): void
    {
        $finisher = $this->createFinisher([7 => $this->file('a.pdf', true, '/fileadmin/a.pdf')]);

        foreach (['t3://file?uid=7', 'T3://FILE?uid=7', 'sys_file_7', 'file:7'] as $reference) {
            $result = $finisher->execute(['type' => 'download', 'fileUrl' => $reference], ['uid' => 1], [], $this->request());
            self::assertTrue($result['ready'], $reference);
            self::assertSame('/fileadmin/a.pdf', $result['download']['url'], $reference);
        }
    }

    #[Test]
    public function absolutePublicUrlsOfStoragesWithExternalDomainAreKept(): void
    {
        $result = $this->createFinisher([8 => $this->file('cdn.pdf', true, 'https://cdn.example.org/cdn.pdf')])
            ->execute(['type' => 'download', 'fileUrl' => 'file:8'], ['uid' => 1], [], $this->request());

        self::assertSame('https://cdn.example.org/cdn.pdf', $result['download']['url']);
    }

    #[Test]
    public function missingUnknownOrNonExistingFalFilesAreNotReady(): void
    {
        $finisher = $this->createFinisher([9 => $this->file('gone.pdf', true, '/fileadmin/gone.pdf', exists: false)]);

        foreach (['t3://file?uid=9', 't3://file?uid=404', 't3://file?uid=0'] as $reference) {
            $result = $finisher->execute(['type' => 'download', 'fileUrl' => $reference], ['uid' => 1], [], $this->request());
            self::assertFalse($result['ready'], $reference);
        }
        self::assertSame(
            ['ready' => false, 'reason' => 'Missing fileUrl'],
            $finisher->execute(['type' => 'download'], ['uid' => 1], [], $this->request())
        );
    }

    #[Test]
    public function privateStorageFilesAreDeliveredThroughASignedEndpointUrlNeverTheirStorageUrl(): void
    {
        $finisher = $this->createFinisher([11 => $this->file('contract.pdf', false, null)]);

        $result = $finisher->execute(['type' => 'download', 'fileUrl' => 't3://file?uid=11'], ['uid' => 1], [], $this->request());

        self::assertTrue($result['ready']);
        $url = $result['download']['url'];
        self::assertStringStartsWith('/_formstudio/download?file=11&exp=', $url);
        self::assertSame('contract.pdf', $result['download']['fileName']);

        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('11', $query['file']);
        self::assertEqualsWithDelta(time() + SignedDownloadService::DEFAULT_TTL_SECONDS, (int)$query['exp'], 5);
        $signer = $this->get(SignedDownloadService::class);
        self::assertTrue($signer->validateDownloadSignature(11, (int)$query['exp'], (string)$query['sig']));
    }

    #[Test]
    public function signedUrlKeepsTheLanguageBasePath(): void
    {
        $finisher = $this->createFinisher([11 => $this->file('contract.pdf', false, null)]);
        $de = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'Deutsch']);

        $result = $finisher->execute(
            ['type' => 'download', 'fileUrl' => 't3://file?uid=11'],
            ['uid' => 1],
            [],
            $this->request()->withAttribute('language', $de)
        );

        self::assertStringStartsWith('/de/_formstudio/download?file=11&exp=', $result['download']['url']);
        self::assertSame('contract.pdf herunterladen', $result['download']['buttonLabel']);
    }

    #[Test]
    public function signedFlagForcesSignedDeliveryEvenForPublicStorage(): void
    {
        $finisher = $this->createFinisher([5 => $this->file('a.pdf', true, '/fileadmin/a.pdf')]);

        foreach (['signed', 'forceSigned'] as $flag) {
            $result = $finisher->execute(['type' => 'download', 'fileUrl' => 'file:5', $flag => true], ['uid' => 1], [], $this->request());
            self::assertStringStartsWith('/_formstudio/download?file=5&exp=', $result['download']['url'], $flag);
        }
    }

    #[Test]
    public function privateFileWithoutSigningServiceFailsClosed(): void
    {
        $finisher = new DownloadFinisher(
            $this->resourceFactory([11 => $this->file('contract.pdf', false, null)]),
            $this->get(SchemaSanitizer::class),
            $this->get(ValidationTranslator::class),
            null,
            null
        );

        $result = $finisher->execute(['type' => 'download', 'fileUrl' => 't3://file?uid=11'], ['uid' => 1], [], $this->request());

        self::assertFalse($result['ready']);
    }

    #[Test]
    public function signatureValidationRejectsTamperedAndExpiredLinks(): void
    {
        $signer = $this->get(SignedDownloadService::class);
        $now = time();
        $url = $signer->createSignedDownloadUrl(11, '', 900, $now);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
        $exp = (int)$query['exp'];
        $sig = (string)$query['sig'];

        self::assertTrue($signer->validateDownloadSignature(11, $exp, $sig, $now));
        self::assertFalse($signer->validateDownloadSignature(12, $exp, $sig, $now), 'Signature is bound to the file uid.');
        self::assertFalse($signer->validateDownloadSignature(11, $exp + 3600, $sig, $now), 'Signature is bound to the expiry.');
        self::assertFalse($signer->validateDownloadSignature(11, $exp, $sig . 'x', $now));
        self::assertFalse($signer->validateDownloadSignature(11, $exp, strrev($sig), $now));
        self::assertFalse($signer->validateDownloadSignature(11, $exp, '', $now));
        self::assertFalse($signer->validateDownloadSignature(11, $exp, $sig, $exp + 1), 'Expired links are rejected.');
        self::assertFalse($signer->validateDownloadSignature(0, $exp, $sig, $now));
    }

    #[Test]
    public function downloadEndpointStreamsValidSignedLinksAndRejectsTamperedOrExpiredOnes(): void
    {
        $file = self::createStub(File::class);
        $file->method('exists')->willReturn(true);
        $file->method('getName')->willReturn('Vertrag "final" (1).pdf');
        $file->method('getMimeType')->willReturn('application/pdf');
        $file->method('getContents')->willReturn("%PDF-1.4\nprivate\n%%EOF\n");
        $controller = $this->createController(
            $this->createRunner([]),
            $this->resourceFactory([11 => $file])
        );
        $middleware = new FormSubmissionMiddleware($controller);
        $fallback = self::createStub(RequestHandlerInterface::class);
        $signer = $this->get(SignedDownloadService::class);
        $get = static fn(array $query): ServerRequestInterface => (new ServerRequest('https://example.org/_formstudio/download', 'GET', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.9']))
            ->withQueryParams($query);

        // valid
        parse_str((string)parse_url($signer->createSignedDownloadUrl(11), PHP_URL_QUERY), $valid);
        $ok = $middleware->process($get($valid), $fallback);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('application/pdf', $ok->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $ok->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', $ok->getHeaderLine('Cache-Control'));
        self::assertSame('attachment; filename="Vertrag__final___1_.pdf"', $ok->getHeaderLine('Content-Disposition'));
        self::assertSame("%PDF-1.4\nprivate\n%%EOF\n", (string)$ok->getBody());

        // tampered file uid, expiry and signature
        foreach ([['file' => '12'], ['exp' => (string)((int)$valid['exp'] + 600)], ['sig' => 'forged'], ['sig' => '']] as $override) {
            $response = $middleware->process($get($override + $valid), $fallback);
            self::assertSame(403, $response->getStatusCode(), (string)json_encode($override));
            self::assertStringNotContainsString('%PDF', (string)$response->getBody());
        }

        // expired (signed in the past)
        parse_str((string)parse_url($signer->createSignedDownloadUrl(11, '', 900, time() - 5000), PHP_URL_QUERY), $expired);
        self::assertSame(403, $middleware->process($get($expired), $fallback)->getStatusCode());

        // missing parameters
        self::assertSame(403, $middleware->process($get([]), $fallback)->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeFileUrls(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,<script>alert(1)</script>'],
            'vbscript' => ['vbscript:msgbox(1)'],
            'protocol relative' => ['//evil.com/file.pdf'],
            'path traversal' => ['/fileadmin/../typo3conf/LocalConfiguration.php'],
            'nested traversal' => ['/fileadmin/a/../../etc/passwd'],
            'plain http' => ['http://example.com/file.pdf'],
            'outside fileadmin' => ['/etc/passwd'],
            'bare fileadmin' => ['/fileadmin/'],
            'relative without slash' => ['fileadmin/a.pdf'],
            'backslash' => ['/fileadmin/a\\b.pdf'],
            'control character' => ["/fileadmin/a\r\nb.pdf"],
            'null byte' => ["/fileadmin/a\0.pdf"],
            'ftp' => ['ftp://example.com/a.pdf'],
        ];
    }

    #[Test]
    #[DataProvider('unsafeFileUrls')]
    public function unsafeFileUrlsAreRejected(string $fileUrl): void
    {
        $result = $this->createFinisher([])->execute(['type' => 'download', 'fileUrl' => $fileUrl], ['uid' => 1], [], $this->request());

        self::assertSame(['ready' => false, 'reason' => 'File reference could not be resolved or is not allowed'], $result);
    }

    #[Test]
    public function safeRelativeFileadminPathsAndHttpsUrlsAreAccepted(): void
    {
        $finisher = $this->createFinisher([]);

        $relative = $finisher->execute(['type' => 'download', 'fileUrl' => '/fileadmin/checklists/dry-food.pdf'], ['uid' => 1], [], $this->request());
        self::assertSame('/fileadmin/checklists/dry-food.pdf', $relative['download']['url']);
        self::assertSame('dry-food.pdf', $relative['download']['fileName']);

        $https = $finisher->execute(['type' => 'download', 'fileUrl' => 'https://cdn.example.org/files/guide.pdf?v=2'], ['uid' => 1], [], $this->request());
        self::assertSame('https://cdn.example.org/files/guide.pdf?v=2', $https['download']['url']);
        self::assertSame('guide.pdf', $https['download']['fileName']);
    }

    #[Test]
    public function configuredFileNameButtonLabelAndAutoDownloadAreApplied(): void
    {
        $result = $this->createFinisher([])->execute(
            [
                'type' => 'download',
                'fileUrl' => '/fileadmin/a.pdf',
                'fileName' => 'Your guide.pdf',
                'buttonLabel' => 'Get it, {first_name}',
                'autoDownload' => true,
            ],
            ['uid' => 1],
            ['first_name' => 'Ada'],
            $this->request()
        );

        self::assertSame('Your guide.pdf', $result['download']['fileName']);
        self::assertSame('Get it, Ada', $result['download']['buttonLabel']);
        self::assertTrue($result['download']['autoDownload']);
    }

    #[Test]
    public function messageHtmlPlaceholdersAreHtmlEscapedBeforeInterpolation(): void
    {
        $result = $this->createFinisher([])->execute(
            [
                'type' => 'download',
                'fileUrl' => '/fileadmin/a.pdf',
                'messageHtml' => '<p>Hello {first_name} from {company.name}, thanks for {form_title} on {page_title}. {unknown}</p>',
            ],
            ['uid' => 1, 'title' => 'Q&A <Form>', '_submissionPageTitle' => 'Page "One"'],
            ['first_name' => '<img src=x onerror=alert(1)>', 'company' => ['name' => '<script>alert(2)</script>']],
            $this->request()
        );

        $html = $result['thankYouHtml'];
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('onerror=alert', str_replace('&lt;img src=x onerror=alert(1)&gt;', '', $html));
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $html);
        self::assertStringContainsString('Q&amp;A &lt;Form&gt;', $html);
        self::assertStringContainsString('{unknown}', $html);
    }

    #[Test]
    public function messageHtmlIsSanitizedAgainstScriptsEventHandlersAndUnsafeLinks(): void
    {
        $result = $this->createFinisher([])->execute(
            [
                'type' => 'download',
                'fileUrl' => '/fileadmin/a.pdf',
                'messageHtml' => '<p onclick="steal()">Thanks <strong>a lot</strong><script>alert(1)</script>'
                    . '<a href="javascript:alert(2)" onmouseover="x()">bad</a> <a href="https://example.org/ok">ok</a>'
                    . '<iframe src="https://evil.test"></iframe><img src="x" onerror="alert(3)"></p>',
            ],
            ['uid' => 1],
            [],
            $this->request()
        );

        $html = $result['thankYouHtml'];
        self::assertStringContainsString('<strong>a lot</strong>', $html);
        self::assertStringContainsString('https://example.org/ok', $html);
        foreach (['<script', 'alert(1)', 'onclick', 'steal()', 'javascript:', 'onmouseover', '<iframe', 'onerror', '<img'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $html, $forbidden);
        }
    }

    #[Test]
    public function emptyOrWhitespaceMessageHtmlProducesNoThankYouHtml(): void
    {
        $result = $this->createFinisher([])->execute(
            ['type' => 'download', 'fileUrl' => '/fileadmin/a.pdf', 'messageHtml' => '  <script>x</script> '],
            ['uid' => 1],
            [],
            $this->request()
        );

        self::assertArrayNotHasKey('thankYouHtml', $result);
    }

    #[Test]
    public function publicSubmissionResponseExposesDownloadsAndThankYouHtmlOnly(): void
    {
        $schema = [['$formkit' => 'text', 'name' => 'first_name', 'label' => 'First name']];
        $formUid = $this->createForm($schema, [[
            'type' => 'download',
            'fileUrl' => 't3://file?uid=11',
            'messageHtml' => '<p>Thanks {first_name}</p>',
            'autoDownload' => true,
        ]]);
        $controller = $this->createController(
            $this->createRunner([$this->createFinisher([11 => $this->file('secret.pdf', false, null)])]),
            $this->resourceFactory([11 => $this->file('secret.pdf', false, null)])
        );

        $response = $this->submit($controller, $formUid, ['first_name' => '<b>Ada</b>']);

        self::assertSame(200, $response['status']);
        self::assertSame(['submitted', 'redirectUrl', 'thankYouHtml', 'downloads'], array_keys($response['body']));
        self::assertCount(1, $response['body']['downloads']);
        $download = $response['body']['downloads'][0];
        self::assertSame(['url', 'fileName', 'buttonLabel', 'autoDownload'], array_keys($download));
        self::assertStringStartsWith('/_formstudio/download?file=11&exp=', $download['url']);
        self::assertTrue($download['autoDownload']);
        self::assertStringContainsString('Thanks &lt;b&gt;Ada&lt;/b&gt;', (string)$response['body']['thankYouHtml']);
    }

    /**
     * @param array<int, File> $files
     */
    private function createFinisher(array $files = []): DownloadFinisher
    {
        $resourceFactory = $this->resourceFactory($files);

        return new DownloadFinisher(
            $resourceFactory,
            $this->get(SchemaSanitizer::class),
            $this->get(ValidationTranslator::class),
            null,
            $this->get(SignedDownloadService::class)
        );
    }

    /**
     * @param array<int, File> $files
     */
    private function resourceFactory(array $files): ResourceFactory
    {
        $factory = self::createStub(ResourceFactory::class);
        $factory->method('getFileObject')->willReturnCallback(
            static fn(int $uid): File => $files[$uid] ?? throw new \RuntimeException('File ' . $uid . ' not found')
        );

        return $factory;
    }

    private function file(string $name, bool $publicStorage, ?string $publicUrl, bool $exists = true): File
    {
        $storage = self::createStub(ResourceStorage::class);
        $storage->method('isPublic')->willReturn($publicStorage);

        $file = self::createStub(File::class);
        $file->method('exists')->willReturn($exists);
        $file->method('getName')->willReturn($name);
        $file->method('getStorage')->willReturn($storage);
        $file->method('getPublicUrl')->willReturn($publicStorage ? $publicUrl : null);

        return $file;
    }

    private function request(): ServerRequestInterface
    {
        return (new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.42']))
            ->withAttribute('site', $this->createSite());
    }
}
