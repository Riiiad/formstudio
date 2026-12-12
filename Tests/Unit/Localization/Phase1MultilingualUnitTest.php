<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Localization;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UriInterface;
use Rzt\Formstudio\Finisher\DownloadFinisher;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Validation\Rules\FileMimeRule;
use Rzt\Formstudio\Validation\Rules\LengthRule;
use Rzt\Formstudio\Validation\Rules\RegexRule;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class Phase1MultilingualUnitTest extends TestCase
{
    #[Test]
    public function validationTranslatorNormalizesArbitraryLocalesAndLocalizesAllRules(): void
    {
        self::assertSame('nl', ValidationTranslator::normalizeLocale('nl'));
        self::assertSame('zh_TW', ValidationTranslator::normalizeLocale('zh-TW'));
        self::assertSame('de_DE', ValidationTranslator::normalizeLocale('de-DE'));
        self::assertSame('en', ValidationTranslator::normalizeLocale('invalid locale!'));

        // LengthRule in German & French
        $lengthRule = new LengthRule();
        self::assertSame(
            'Nachricht muss mindestens 5 Zeichen lang sein.',
            $lengthRule->validate('msg', 'abc', ['5', '20'], ['label' => 'Nachricht', '_activeRuleName' => 'length', '_locale' => 'de'])
        );
        self::assertSame(
            'Message ne peut pas dépasser 5 caractères.',
            $lengthRule->validate('msg', '123456', ['1', '5'], ['label' => 'Message', '_activeRuleName' => 'length', '_locale' => 'fr'])
        );
        self::assertSame(
            'Menge muss mindestens 10 betragen.',
            $lengthRule->validate('qty', 2, ['10'], ['label' => 'Menge', '_activeRuleName' => 'min', '_locale' => 'de'])
        );

        // RegexRule in German & French
        $regexRule = new RegexRule();
        self::assertSame(
            'Webseite muss eine gültige URL sein.',
            $regexRule->validate('url', 'not-a-url', [], ['label' => 'Webseite', '_activeRuleName' => 'url', '_locale' => 'de'])
        );
        self::assertSame(
            'Code postal n\'est pas au format requis.',
            $regexRule->validate('zip', 'abc', ['/^[0-9]{5}$/'], ['label' => 'Code postal', '_activeRuleName' => 'matches', '_locale' => 'fr'])
        );

        // FileMimeRule in German
        $fileMimeRule = new FileMimeRule();
        $mimeErr = $fileMimeRule->validate(
            'doc',
            [['name' => 'bad.exe', 'mime' => 'application/x-msdownload']],
            ['application/pdf'],
            ['label' => 'Dokument', '_locale' => 'de']
        );
        self::assertNotNull($mimeErr);
        self::assertStringContainsString('ungültigen MIME-Typ', $mimeErr);

        // FileUploadService localized upload errors in German & French
        $uploadService = new FileUploadService(null);
        $streamFactory = new StreamFactory();
        $schema = [[
            '$formkit' => 'file',
            'name' => 'attachment',
            'label' => 'Anhang',
            'validation' => 'mime:application/pdf',
            'maxSize' => 1024,
        ]];
        $phpStream = $streamFactory->createStream("%PDF-1.4\n%%EOF\n");
        $phpFile = new UploadedFile($phpStream, $phpStream->getSize() ?? 0, UPLOAD_ERR_OK, 'evil.php', 'application/pdf');
        $deResult = $uploadService->prepareUploadedFiles($schema, [], ['files' => ['attachment' => [$phpFile]]], 'de');
        self::assertArrayHasKey('attachment', $deResult['errors']);
        self::assertStringContainsString('unzulässige Dateiendung', $deResult['errors']['attachment'][0]);

        $frStream = $streamFactory->createStream("%PDF-1.4\n%%EOF\n");
        $frFile = new UploadedFile($frStream, $frStream->getSize() ?? 0, UPLOAD_ERR_OK, 'evil.php', 'application/pdf');
        $frResult = $uploadService->prepareUploadedFiles($schema, [], ['files' => ['attachment' => [$frFile]]], 'fr');
        self::assertArrayHasKey('attachment', $frResult['errors']);
        self::assertStringContainsString('extension non autorisée', $frResult['errors']['attachment'][0]);
    }

    #[Test]
    public function schemaSanitizerSanitizesTranslationsAndAllowsSafeTypoLinksOnly(): void
    {
        $sanitizer = new SchemaSanitizer();

        // Safe t3:// links preserved while malformed/XSS t3:// attributes are stripped
        $safeHtml = $sanitizer->sanitizeInlineHtml('Accept <a href="t3://page?uid=12#privacy">Privacy</a> and <a href="t3://file?uid=4">PDF</a>');
        self::assertStringContainsString('href="t3://page?uid=12#privacy"', $safeHtml);
        self::assertStringContainsString('href="t3://file?uid=4"', $safeHtml);

        $badHtml = $sanitizer->sanitizeInlineHtml('<a href="t3://page?uid=12/../../evil">Bad</a><a href="javascript:alert(1)">JS</a>');
        self::assertStringNotContainsString('t3://page?uid=12/../../evil', $badHtml);
        self::assertStringNotContainsString('javascript:', $badHtml);

        // sanitizeTranslations drops invalid locales, traversal translationFile, prototype keys, and XSS
        $sanitized = $sanitizer->sanitizeTranslations([
            '_translationFile' => 'EXT:sitepackage/Resources/Private/Language/../../etc/passwd',
            '__proto__' => ['title' => 'Polluted'],
            'invalid locale!!' => ['title' => 'Nope'],
            'de' => [
                'title' => '<b>Kontakt</b><script>alert(1)</script>',
                'submitLabel' => 'Absenden',
                'unknownKey' => 'dropped',
                'fields' => [
                    '__proto__' => ['label' => 'Evil'],
                    'consent' => [
                        'label' => 'Datenschutz',
                        'labelHtml' => 'Ich akzeptiere <a href="t3://page?uid=5">Datenschutz</a><script>alert(1)</script>',
                        'options' => [
                            'yes' => '<b>Ja</b>',
                        ],
                    ],
                ],
                'finishers' => [
                    '0' => [
                        'subject' => 'Neue Anfrage',
                        'messageHtml' => '<p>Danke <a href="t3://page?uid=9">Startseite</a></p><img src=x onerror=alert(1)>',
                    ],
                    'non_numeric' => ['subject' => 'Dropped'],
                ],
            ],
        ]);

        self::assertArrayNotHasKey('_translationFile', $sanitized);
        self::assertArrayNotHasKey('__proto__', $sanitized);
        self::assertArrayNotHasKey('invalid locale!!', $sanitized);
        self::assertArrayHasKey('de', $sanitized);
        self::assertSame('Kontaktalert(1)', $sanitized['de']['title']);
        self::assertSame('Absenden', $sanitized['de']['submitLabel']);
        self::assertArrayNotHasKey('unknownKey', $sanitized['de']);
        self::assertArrayNotHasKey('__proto__', $sanitized['de']['fields']);
        self::assertStringContainsString('href="t3://page?uid=5"', $sanitized['de']['fields']['consent']['labelHtml']);
        self::assertStringNotContainsString('<script>', $sanitized['de']['fields']['consent']['labelHtml']);
        self::assertSame('Ja', $sanitized['de']['fields']['consent']['options']['yes']);
        self::assertArrayNotHasKey('non_numeric', $sanitized['de']['finishers']);
        self::assertStringContainsString('href="t3://page?uid=9"', $sanitized['de']['finishers']['0']['messageHtml']);
        self::assertStringNotContainsString('<img', $sanitized['de']['finishers']['0']['messageHtml']);

        // Valid EXT: _translationFile is kept
        $validFile = $sanitizer->sanitizeTranslations([
            '_translationFile' => 'EXT:my_site/Resources/Private/Language/locallang_form.xlf',
        ]);
        self::assertSame(
            'EXT:my_site/Resources/Private/Language/locallang_form.xlf',
            $validFile['_translationFile']
        );
    }

    #[Test]
    public function schemaTranslationServiceOverlaysLocaleAndResolvesTypoLinksPreservingLanguageAndPunctuation(): void
    {
        $deLanguage = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'Deutsch']);

        $router = self::createStub(RouterInterface::class);
        $router->method('generateUri')->willReturnCallback(
            static function (string $route, array $parameters, string $fragment): UriInterface {
                $langPrefix = isset($parameters['_language']) && $parameters['_language'] instanceof SiteLanguage
                    ? rtrim($parameters['_language']->getBase()->getPath(), '/')
                    : '';
                $suffix = $fragment !== '' ? '#' . $fragment : '';
                return new Uri($langPrefix . '/page-' . $route . $suffix);
            }
        );

        $site = self::createStub(Site::class);
        $site->method('getRouter')->willReturn($router);

        $storage = self::createStub(ResourceStorage::class);
        $storage->method('isPublic')->willReturn(true);
        $falFile = self::createStub(File::class);
        $falFile->method('exists')->willReturn(true);
        $falFile->method('getStorage')->willReturn($storage);
        $falFile->method('getPublicUrl')->willReturn('/fileadmin/docs/privacy-de.pdf');
        $falFile->method('getName')->willReturn('privacy-de.pdf');

        $resourceFactory = self::createStub(ResourceFactory::class);
        $resourceFactory->method('getFileObject')->willReturn($falFile);

        $service = new SchemaTranslationService(
            resourceFactory: $resourceFactory,
            schemaSanitizer: new SchemaSanitizer(),
        );

        $translations = [
            'de' => [
                'title' => 'Kontaktformular',
                'submitLabel' => 'Nachricht senden',
                'fields' => [
                    'contact.full_name' => [
                        'label' => 'Vollständiger Name',
                        'placeholder' => 'Erika Musterfrau',
                        'help' => 'Mehr Infos unter t3://page?uid=12.',
                    ],
                    'topic' => [
                        'label' => 'Thema',
                        'options' => [
                            'support' => 'Technischer Support',
                            'sales' => 'Vertrieb',
                        ],
                    ],
                    'consent' => [
                        'label' => 'Datenschutz',
                        'labelHtml' => 'Ich akzeptiere die <a href="t3://page?uid=42#gdpr">Datenschutzerklärung</a> (<a href="t3://file?uid=7">PDF</a>).',
                    ],
                ],
                'finishers' => [
                    '0' => [
                        'subject' => 'Neue Anfrage: {form_title}',
                        'buttonLabel' => 'Checkliste herunterladen',
                        'messageHtml' => '<p>Zurück zur <a href="t3://page?uid=1">Startseite</a>.</p>',
                    ],
                ],
            ],
        ];

        $schema = [
            [
                '$formkit' => 'group',
                'name' => 'contact',
                'label' => 'Contact',
                'children' => [
                    [
                        '$formkit' => 'text',
                        'name' => 'full_name',
                        'label' => 'Full Name',
                        'placeholder' => 'Jane Doe',
                        'help' => 'See t3://page?uid=12.',
                    ],
                ],
            ],
            [
                '$formkit' => 'select',
                'name' => 'topic',
                'label' => 'Topic',
                'options' => [
                    ['value' => 'support', 'label' => 'Technical Support'],
                    ['value' => 'sales', 'label' => 'Sales'],
                ],
            ],
            [
                '$formkit' => 'checkbox',
                'name' => 'consent',
                'label' => 'Privacy',
                'labelHtml' => 'I accept <a href="t3://page?uid=42">Privacy</a>.',
            ],
        ];

        $request = (new ServerRequest('https://example.org/de/contact', 'GET'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage);

        // Title & Styling overlay (matching 'de-DE' -> 'de')
        self::assertSame('Kontaktformular', $service->translateTitle('Contact Form', $translations, $deLanguage));
        $styling = $service->translateStyling(['submitLabel' => 'Send'], $translations, $deLanguage);
        self::assertSame('Nachricht senden', $styling['submitLabel']);

        // Schema overlay + TypoLink resolution
        $translatedSchema = $service->translateSchema($schema, $translations, $deLanguage);
        $resolvedSchema = $service->resolveTypoLinksInSchema($translatedSchema, $request);

        self::assertSame('Vollständiger Name', $resolvedSchema[0]['children'][0]['label']);
        self::assertSame('Erika Musterfrau', $resolvedSchema[0]['children'][0]['placeholder']);
        // Trailing sentence period preserved after resolving t3://page?uid=12!
        self::assertSame('Mehr Infos unter /de/page-12.', $resolvedSchema[0]['children'][0]['help']);

        self::assertSame('Thema', $resolvedSchema[1]['label']);
        self::assertSame('Technischer Support', $resolvedSchema[1]['options'][0]['label']);
        self::assertSame('Vertrieb', $resolvedSchema[1]['options'][1]['label']);

        self::assertStringContainsString('href="/de/page-42#gdpr"', $resolvedSchema[2]['labelHtml']);
        self::assertStringContainsString('href="/fileadmin/docs/privacy-de.pdf"', $resolvedSchema[2]['labelHtml']);

        // Finisher translation + DownloadFinisher localized fallback & TypoLink resolution
        $finishers = $service->translateFinishers(
            [['type' => 'download', 'fileUrl' => '/fileadmin/guide.pdf', 'subject' => 'Base', 'messageHtml' => '<p>Base</p>']],
            $translations,
            $deLanguage
        );
        self::assertSame('Checkliste herunterladen', $finishers[0]['buttonLabel']);

        $downloadFinisher = new DownloadFinisher(
            resourceFactory: $resourceFactory,
            schemaSanitizer: new SchemaSanitizer(),
            translationService: $service,
        );
        $dlRes = $downloadFinisher->execute(
            [
                'type' => 'download',
                'fileUrl' => 't3://file?uid=7',
                'messageHtml' => '<p>Zurück zur <a href="t3://page?uid=1">Startseite</a>.</p>',
            ],
            ['title' => 'Kontaktformular', '_locale' => 'de'],
            [],
            $request
        );
        self::assertTrue($dlRes['ready']);
        self::assertSame('privacy-de.pdf herunterladen', $dlRes['download']['buttonLabel']);
        self::assertStringContainsString('href="/de/page-1"', $dlRes['thankYouHtml']);
    }
}
