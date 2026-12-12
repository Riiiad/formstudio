<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\DatabaseFinisher;
use Rzt\Formstudio\Finisher\RedirectFinisher;
use Rzt\Formstudio\Security\SchemaSanitizer;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class RedirectFinisherTest extends AbstractFinisherTestCase
{
    #[Test]
    public function relativePathIsReturnedUnchanged(): void
    {
        self::assertSame('/thank-you?ref=form#top', $this->redirect('/thank-you?ref=form#top'));
    }

    #[Test]
    public function httpsAndHttpUrlsAreAllowed(): void
    {
        self::assertSame('https://www.example.com/done', $this->redirect('https://www.example.com/done'));
        self::assertSame('http://www.example.com/done', $this->redirect('http://www.example.com/done'));
    }

    #[Test]
    public function targetIsTrimmed(): void
    {
        self::assertSame('/thanks', $this->redirect("  /thanks \n"));
    }

    #[Test]
    public function missingOrEmptyTargetYieldsNullRedirect(): void
    {
        $finisher = $this->createFinisher();
        self::assertSame(['redirectUrl' => null], $finisher->execute(['type' => 'redirect'], [], [], $this->request()));
        self::assertSame(['redirectUrl' => null], $finisher->execute(['type' => 'redirect', 'target' => '   '], [], [], $this->request()));
        self::assertSame(['redirectUrl' => null], $finisher->execute(['type' => 'redirect', 'target' => ['/x']], [], [], $this->request()));
    }

    #[Test]
    public function typo3PageLinkIsResolvedInTheDefaultSiteLanguage(): void
    {
        $request = $this->request(new SiteLanguage(0, 'en-US', new Uri('/'), ['title' => 'English']));

        self::assertSame('/page-88', $this->redirect('t3://page?uid=88', $request));
    }

    #[Test]
    public function typo3PageLinkIsResolvedInTheCurrentNonDefaultSiteLanguage(): void
    {
        $de = new SiteLanguage(1, 'de-DE', new Uri('/de/'), [
            'title' => 'Deutsch',
            'fallbackType' => 'fallback',
            'fallbacks' => '0',
        ]);
        $fr = new SiteLanguage(2, 'fr-FR', new Uri('/fr/'), ['title' => 'Francais']);

        self::assertSame('/de/page-88', $this->redirect('t3://page?uid=88', $this->request($de)));
        self::assertSame('/fr/page-88', $this->redirect('t3://page?uid=88', $this->request($fr)));
    }

    #[Test]
    public function typo3PageLinkKeepsFragmentAndExplicitLanguageParameter(): void
    {
        $de = new SiteLanguage(1, 'de-DE', new Uri('/de/'), [
            'title' => 'Deutsch',
            'fallbackType' => 'fallback',
            'fallbacks' => '0',
        ]);

        self::assertSame('/de/page-12#section', $this->redirect('t3://page?uid=12#section', $this->request($de)));
    }

    #[Test]
    public function typo3PageLinkFallsBackToIdQueryWithoutSiteAndToRootWithoutUid(): void
    {
        self::assertSame('/?id=99#frag', $this->redirect('t3://page?uid=99#frag', new ServerRequest('https://example.org/', 'POST')));
        self::assertSame('/', $this->redirect('t3://page', $this->request()));
        self::assertSame('/', $this->redirect('t3://page?uid=0', $this->request()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeTargets(): array
    {
        return [
            'javascript scheme' => ['javascript:alert(1)'],
            'javascript mixed case' => ['JaVaScRiPt:alert(1)'],
            'javascript with leading space' => [' javascript:alert(1)'],
            'javascript with embedded tab' => ["java\tscript:alert(1)"],
            'data scheme' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
            'vbscript scheme' => ['vbscript:msgbox(1)'],
            'protocol relative' => ['//evil.com'],
            'protocol relative path' => ['//evil.com/path'],
            'slash backslash' => ['/\\evil.com'],
            'leading backslash' => ['\\evil.com'],
            'control characters' => ["/ok\r\nLocation: https://evil.com"],
            'null byte' => ["/ok\0evil"],
            'ftp scheme' => ['ftp://evil.com/file'],
            'file scheme' => ['file:///etc/passwd'],
            'scheme without host' => ['https://'],
            'bare hostname' => ['evil.com'],
            't3 file link' => ['t3://file?uid=1'],
        ];
    }

    #[Test]
    #[DataProvider('unsafeTargets')]
    public function unsafeTargetsAreRejected(string $target): void
    {
        $result = $this->createFinisher()->execute(['type' => 'redirect', 'target' => $target], [], [], $this->request());

        self::assertSame(['redirectUrl' => null], $result);
    }

    #[Test]
    public function publicResponseOnlyExposesRedirectUrlNotTheFinisherResults(): void
    {
        $schema = [['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required']];
        $formUid = $this->createForm($schema, [
            ['type' => 'database', 'retentionDays' => 7],
            ['type' => 'redirect', 'target' => '/thanks'],
        ]);
        $controller = $this->createController($this->createRunner([
            new DatabaseFinisher($this->get(FormRepository::class)),
            $this->createFinisher(),
        ]));

        $response = $this->submit($controller, $formUid, ['name' => 'Ada']);

        self::assertSame(200, $response['status']);
        self::assertSame(['submitted', 'redirectUrl', 'thankYouHtml', 'downloads'], array_keys($response['body']));
        self::assertTrue($response['body']['submitted']);
        self::assertSame('/thanks', $response['body']['redirectUrl']);
        self::assertSame([], $response['body']['downloads']);
        self::assertArrayNotHasKey('results', $response['body']);
        self::assertStringNotContainsString('submissionUid', (string)json_encode($response['body']));
        self::assertStringNotContainsString('storagePid', (string)json_encode($response['body']));
    }

    #[Test]
    public function publicResponseOmitsUnsafeRedirectTargets(): void
    {
        $schema = [['$formkit' => 'text', 'name' => 'name', 'label' => 'Name']];
        $formUid = $this->createForm($schema, [['type' => 'redirect', 'target' => 'javascript:alert(1)']]);
        $controller = $this->createController($this->createRunner([$this->createFinisher()]));

        $response = $this->submit($controller, $formUid, ['name' => 'Ada']);

        self::assertSame(200, $response['status']);
        self::assertNull($response['body']['redirectUrl']);
    }

    #[Test]
    public function publicResponseResolvesPageLinkInTheRequestLanguage(): void
    {
        $schema = [['$formkit' => 'text', 'name' => 'name', 'label' => 'Name']];
        $formUid = $this->createForm($schema, [['type' => 'redirect', 'target' => 't3://page?uid=88']]);
        $controller = $this->createController($this->createRunner([$this->createFinisher()]));
        $de = new SiteLanguage(1, 'de-DE', new Uri('/de/'), [
            'title' => 'Deutsch',
            'fallbackType' => 'fallback',
            'fallbacks' => '0',
        ]);

        $response = $this->submit($controller, $formUid, ['name' => 'Erika'], $this->request($de));

        self::assertSame('/de/page-88', $response['body']['redirectUrl']);
    }

    private function createFinisher(): RedirectFinisher
    {
        return new RedirectFinisher(null, $this->get(SchemaSanitizer::class));
    }

    private function request(?SiteLanguage $language = null): ServerRequestInterface
    {
        $request = (new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.42']))
            ->withAttribute('site', $this->createSite());

        return $language !== null ? $request->withAttribute('language', $language) : $request;
    }

    private function redirect(string $target, ?ServerRequestInterface $request = null): ?string
    {
        $result = $this->createFinisher()->execute(['type' => 'redirect', 'target' => $target], [], [], $request ?? $this->request());

        return $result['redirectUrl'];
    }
}
