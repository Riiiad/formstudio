<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Service\UploadMimePolicy;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;

/**
 * The site setting `formstudio.uploads.allowedMimes` is the ceiling, field `mime:` rules only narrow it.
 */
final class UploadMimePolicyTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";

    #[Test]
    public function fieldRuleIsIntersectedWithTheSiteList(): void
    {
        $site = ['application/pdf', 'image/png', 'image/jpeg'];

        self::assertSame(
            ['application/pdf', 'image/png'],
            UploadMimePolicy::effectiveMimes('required|mime:application/pdf,image/png,application/zip', $site),
            'application/zip is outside the ceiling and dropped'
        );
        self::assertSame(
            ['image/png'],
            UploadMimePolicy::effectiveMimes([['mime', 'image/png', 'application/msword']], $site),
            'array notation behaves the same'
        );
        self::assertSame(
            ['application/zip'],
            UploadMimePolicy::effectiveMimes('mime:application/pdf,application/zip', ['application/zip', 'text/plain']),
            'a widened site list allows the ZIP the rule asks for, nothing else'
        );
    }

    #[Test]
    public function aRuleDisjointFromTheSiteListYieldsAnEmptyEffectiveList(): void
    {
        self::assertSame([], UploadMimePolicy::effectiveMimes('mime:application/zip', ['application/pdf']));
        self::assertSame(['application/zip'], UploadMimePolicy::ruleMimesOutsideSite('mime:application/zip,application/pdf', ['application/pdf']));
    }

    #[Test]
    public function withoutARuleTheSiteListApplies(): void
    {
        $site = ['application/pdf', 'text/plain'];

        self::assertSame($site, UploadMimePolicy::effectiveMimes('required|length:1,5', $site));
        self::assertSame($site, UploadMimePolicy::effectiveMimes(null, $site));
        self::assertSame($site, UploadMimePolicy::effectiveMimes('mime:', $site), 'a rule without arguments is no rule');
    }

    #[Test]
    public function deniedMimeTypesStayDeniedEvenIfTheSiteOrTheFieldAllowsThem(): void
    {
        $site = UploadMimePolicy::normalizeSiteList(['application/pdf', 'image/svg+xml', 'text/html', 'application/x-php']);
        self::assertSame(['application/pdf'], $site);

        self::assertSame(
            ['application/pdf'],
            UploadMimePolicy::effectiveMimes('mime:application/pdf,image/svg+xml', ['application/pdf', 'image/svg+xml'])
        );
        self::assertSame([], UploadMimePolicy::effectiveMimes('mime:text/html', ['text/html', 'application/pdf']));
    }

    #[Test]
    public function acceptIsDerivedFromTheEffectiveListWithMimeTypesAndExtensions(): void
    {
        self::assertSame('.pdf,application/pdf,.jpg,.jpeg,image/jpeg', UploadMimePolicy::deriveAccept(null, ['application/pdf', 'image/jpeg']));
        self::assertSame('.pdf,application/pdf', UploadMimePolicy::deriveAccept('', ['application/pdf']));
        self::assertSame('', UploadMimePolicy::deriveAccept(null, []));
    }

    #[Test]
    public function anExistingAcceptIsFilteredByTheEffectiveList(): void
    {
        $effective = ['application/pdf', 'image/png'];

        self::assertSame(
            '.pdf',
            UploadMimePolicy::deriveAccept('.pdf,.doc,.docx,.xls,.xlsx,.zip', $effective),
            'extensions are matched through their MIME type'
        );
        self::assertSame(
            '.pdf,application/pdf,image/png',
            UploadMimePolicy::deriveAccept('.PDF,application/pdf,application/zip,image/png', $effective)
        );
        self::assertSame('image/*', UploadMimePolicy::deriveAccept('image/*,video/*', $effective), 'wildcards survive while a matching type is effective');
        self::assertSame('', UploadMimePolicy::deriveAccept('.zip', $effective), 'nothing left');
    }

    #[Test]
    public function applyAcceptToSchemaRewritesNestedFileNodesOnly(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'title', 'accept' => '.zip'],
            ['$formkit' => 'multi-step', 'children' => [
                ['$formkit' => 'step', 'children' => [
                    ['$formkit' => 'file', 'name' => 'a', 'accept' => '.pdf,.docx,.zip', 'validation' => 'mime:application/pdf'],
                    ['$formkit' => 'file', 'name' => 'b'],
                    ['$formkit' => 'file', 'name' => 'c', 'validation' => 'mime:application/zip'],
                ]],
            ]],
        ];

        $result = UploadMimePolicy::applyAcceptToSchema($schema, UploadMimePolicy::DEFAULT_ALLOWED_MIMES);
        $files = $result[1]['children'][0]['children'];

        self::assertSame('.zip', $result[0]['accept'], 'non-file nodes are untouched');
        self::assertSame('.pdf', $files[0]['accept']);
        self::assertSame('.pdf,application/pdf,.jpg,.jpeg,image/jpeg,.png,image/png,.webp,image/webp,.txt,text/plain', $files[1]['accept']);
        self::assertArrayNotHasKey('accept', $files[2], 'empty intersection leaves no accept');
    }

    #[Test]
    public function uploadServiceUsesTheIntersectionAndRejectsEverythingOnAnEmptyOne(): void
    {
        $service = new FileUploadService(settingsService: $this->settingsService());
        $request = $this->requestWithSiteMimes(['application/pdf', 'image/png']);
        $schema = [
            ['$formkit' => 'file', 'name' => 'narrowed', 'label' => 'Narrowed', 'validation' => 'mime:application/pdf,application/zip'],
            ['$formkit' => 'file', 'name' => 'open', 'label' => 'Open'],
            ['$formkit' => 'file', 'name' => 'disjoint', 'label' => 'Disjoint', 'validation' => 'mime:application/zip'],
        ];

        $pdf = static function (string $name = 'a.pdf'): UploadedFile {
            $stream = (new StreamFactory())->createStream(self::PDF);

            return new UploadedFile($stream, $stream->getSize() ?? 0, UPLOAD_ERR_OK, $name, 'application/pdf');
        };
        $zip = static function (): UploadedFile {
            $stream = (new StreamFactory())->createStream("PK\x03\x04\x14\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00");

            return new UploadedFile($stream, $stream->getSize() ?? 0, UPLOAD_ERR_OK, 'a.zip', 'application/zip');
        };

        $ok = $service->prepareUploadedFiles($schema, [], ['narrowed' => [$pdf()], 'open' => [$pdf()]], 'en', $request);
        self::assertSame([], $ok['errors']);
        self::assertCount(2, $ok['staged']);
        $service->cleanupStagedFiles($ok['staged']);

        // the site list does not contain ZIP, so the rule cannot widen it
        $zipRejected = $service->prepareUploadedFiles($schema, [], ['narrowed' => [$zip()]], 'en', $request);
        self::assertArrayHasKey('narrowed', $zipRejected['errors']);
        self::assertSame([], $zipRejected['staged']);

        // empty intersection: every upload on that field is rejected with the dedicated message
        $none = $service->prepareUploadedFiles($schema, [], ['disjoint' => [$pdf()]], 'en', $request);
        self::assertSame([], $none['staged']);
        self::assertArrayHasKey('disjoint', $none['errors']);
        self::assertStringContainsString('no file type is allowed', $none['errors']['disjoint'][0]);
        $noneDe = $service->prepareUploadedFiles($schema, [], ['disjoint' => [$pdf()]], 'de', $request);
        self::assertStringContainsString('kein Dateityp erlaubt', $noneDe['errors']['disjoint'][0]);
    }

    #[Test]
    public function aWidenedSiteListAllowsZipAndTheRuleStillNarrows(): void
    {
        $site = ['application/pdf', 'application/zip'];
        $service = new FileUploadService(settingsService: $this->settingsService());
        $request = $this->requestWithSiteMimes($site);
        $zipBytes = "PK\x05\x06" . str_repeat("\x00", 18); // empty ZIP archive
        $stream = (new StreamFactory())->createStream($zipBytes);
        $zip = new UploadedFile($stream, $stream->getSize() ?? 0, UPLOAD_ERR_OK, 'a.zip', 'application/zip');

        $allowed = $service->prepareUploadedFiles([['$formkit' => 'file', 'name' => 'f', 'label' => 'F']], [], ['f' => [$zip]], 'en', $request);
        self::assertSame([], $allowed['errors']);
        $service->cleanupStagedFiles($allowed['staged']);

        $stream2 = (new StreamFactory())->createStream($zipBytes);
        $zip2 = new UploadedFile($stream2, $stream2->getSize() ?? 0, UPLOAD_ERR_OK, 'a.zip', 'application/zip');
        $narrowed = $service->prepareUploadedFiles(
            [['$formkit' => 'file', 'name' => 'f', 'label' => 'F', 'validation' => 'mime:application/pdf']],
            [],
            ['f' => [$zip2]],
            'en',
            $request
        );
        self::assertArrayHasKey('f', $narrowed['errors']);
    }

    private function settingsService(): FormstudioSettingsService
    {
        return new FormstudioSettingsService();
    }

    /**
     * @param list<string> $mimes
     */
    private function requestWithSiteMimes(array $mimes): ServerRequest
    {
        $site = self::createStub(Site::class);
        $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree([
            'formstudio' => ['uploads' => ['allowedMimes' => $mimes]],
        ]));

        return (new ServerRequest('https://example.org/_formstudio/submit', 'POST'))->withAttribute('site', $site);
    }
}
