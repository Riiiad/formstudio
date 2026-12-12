<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Finisher\EmailFinisher;
use Rzt\Formstudio\Finisher\RedirectFinisher;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class EmailFinisherTest extends AbstractFinisherTestCase
{
    /** @var list<FluidEmail> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sent = [];
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] = 'forms@company.example.org';
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromName'] = 'Company Forms';
    }

    #[Test]
    public function sendsHtmlAndTextMailThroughTheCapturedMailer(): void
    {
        $result = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org', 'subject' => 'New request'],
            ['uid' => 3, 'title' => 'Contact', 'schema_json' => json_encode([
                ['$formkit' => 'text', 'name' => 'name', 'label' => 'Full name'],
                ['$formkit' => 'checkbox', 'name' => 'callback', 'label' => 'Callback wanted'],
                ['$formkit' => 'select', 'name' => 'topic', 'label' => 'Topic', 'options' => [['value' => 'sales', 'label' => 'Sales']]],
            ], JSON_THROW_ON_ERROR)],
            ['name' => 'Ada Lovelace', 'callback' => true, 'topic' => 'sales', 'comment' => ''],
            $this->request()
        );

        self::assertTrue($result['sent']);
        self::assertSame('owner@example.org', $result['recipient']);
        self::assertSame(4, $result['fieldsCount']);
        self::assertSame(0, $result['attachmentsCount']);
        self::assertCount(1, $this->sent);

        $mail = $this->sent[0];
        self::assertSame('New request', $mail->getSubject());
        self::assertSame('owner@example.org', $mail->getTo()[0]->getAddress());
        $html = (string)$mail->getHtmlBody();
        $text = (string)$mail->getTextBody();
        self::assertNotSame('', $html);
        self::assertNotSame('', $text);
        foreach ([$html, $text] as $body) {
            self::assertStringContainsString('Full name', $body);
            self::assertStringContainsString('Ada Lovelace', $body);
            self::assertStringContainsString('Callback wanted', $body);
            self::assertStringContainsString('Sales (sales)', $body);
        }
        self::assertStringContainsString('Yes', $html);
        self::assertStringContainsString('<html', strtolower($html));
        self::assertStringNotContainsString('<html', strtolower($text));
    }

    #[Test]
    public function htmlBodyEscapesSubmittedValues(): void
    {
        $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            ['uid' => 3, 'title' => 'Contact'],
            ['message' => '<script>alert(1)</script> <b>bold</b>'],
            $this->request()
        );

        $html = (string)$this->sent[0]->getHtmlBody();
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringNotContainsString('<b>bold</b>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    #[Test]
    public function recipientSubjectSenderAndReplyToPlaceholdersAreResolved(): void
    {
        $result = $this->createFinisher()->execute(
            [
                'type' => 'email',
                'recipientAddress' => '{email}',
                'subject' => 'Thanks {name} for {form_title} ({page_title})',
                'senderAddress' => '{sales.rep}',
                'senderName' => 'Team {name}',
                'replyToAddress' => '{email}',
                'ccAddress' => '{cc_field}, static-cc@example.org',
                'bccAddress' => 'audit@example.org',
            ],
            ['uid' => 3, 'title' => 'Support', '_submissionPageTitle' => 'Help Center'],
            ['name' => 'Ada', 'email' => 'ada@example.org', 'sales' => ['rep' => 'rep@company.example.org'], 'cc_field' => 'cc@example.org'],
            $this->request()
        );

        self::assertTrue($result['sent']);
        self::assertSame('ada@example.org', $result['recipient']);
        self::assertSame('ada@example.org', $result['replyTo']);
        $mail = $this->sent[0];
        self::assertSame('Thanks Ada for Support (Help Center)', $mail->getSubject());
        self::assertSame('ada@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('rep@company.example.org', $mail->getFrom()[0]->getAddress());
        self::assertSame('Team Ada', $mail->getFrom()[0]->getName());
        self::assertSame('ada@example.org', $mail->getReplyTo()[0]->getAddress());
        self::assertSame(['cc@example.org', 'static-cc@example.org'], array_map(static fn($a): string => $a->getAddress(), $mail->getCc()));
        self::assertSame(['audit@example.org'], array_map(static fn($a): string => $a->getAddress(), $mail->getBcc()));
    }

    #[Test]
    public function defaultSenderComesFromTypo3MailConfigurationAndInvalidSenderFallsBack(): void
    {
        $this->createFinisher()->execute(['type' => 'email', 'recipientAddress' => 'owner@example.org'], ['uid' => 1], ['a' => 'b'], $this->request());
        $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org', 'senderAddress' => '{email}'],
            ['uid' => 1],
            ['email' => 'not-an-email'],
            $this->request()
        );

        foreach ($this->sent as $mail) {
            self::assertSame('forms@company.example.org', $mail->getFrom()[0]->getAddress());
            self::assertSame('Company Forms', $mail->getFrom()[0]->getName());
        }
        self::assertCount(2, $this->sent);
    }

    #[Test]
    public function withoutAValidConfiguredDefaultSenderTheDocumentedNoreplyFallbackIsUsed(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] = 'garbage';
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromName'] = '';

        $this->createFinisher()->execute(['type' => 'email', 'recipientAddress' => 'owner@example.org'], ['uid' => 1], ['a' => 'b'], $this->request());

        self::assertSame('noreply@example.org', $this->sent[0]->getFrom()[0]->getAddress());
    }

    #[Test]
    public function multiStepNestedFieldValuesAppearInTheMailBodyWithTheirStepLabels(): void
    {
        $schema = [[
            '$formkit' => 'multi-step',
            'name' => 'wizard',
            'children' => [
                [
                    '$formkit' => 'step',
                    'name' => 'step_1',
                    'label' => 'Your details',
                    'children' => [
                        ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full name'],
                        ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email address'],
                    ],
                ],
                [
                    '$formkit' => 'step',
                    'name' => 'step_2',
                    'label' => 'Your request',
                    'children' => [
                        ['$formkit' => 'select', 'name' => 'priority', 'label' => 'Priority', 'options' => [['value' => 'high', 'label' => 'High']]],
                        ['$formkit' => 'checkbox', 'name' => 'newsletter', 'label' => 'Newsletter'],
                    ],
                ],
            ],
        ]];
        $payload = [
            'wizard' => [
                'step_1' => ['full_name' => 'Ada Lovelace', 'email' => 'ada@example.org'],
                'step_2' => ['priority' => 'high', 'newsletter' => false],
            ],
        ];

        $result = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => '{wizard.step_1.email}', 'subject' => 'Hello {wizard.step_1.full_name}'],
            ['uid' => 1, 'title' => 'Wizard', 'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR)],
            $payload,
            $this->request()
        );

        self::assertTrue($result['sent']);
        self::assertSame(4, $result['fieldsCount']);
        $mail = $this->sent[0];
        self::assertSame('ada@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Hello Ada Lovelace', $mail->getSubject());
        $text = (string)$mail->getTextBody();
        $html = (string)$mail->getHtmlBody();
        foreach ([$text, $html] as $body) {
            self::assertStringContainsString('wizard / Your details / Full name', $body);
            self::assertStringContainsString('Ada Lovelace', $body);
            self::assertStringContainsString('wizard / Your details / Email address', $body);
            self::assertStringContainsString('wizard / Your request / Priority', $body);
            self::assertStringContainsString('High (high)', $body);
            self::assertStringContainsString('wizard / Your request / Newsletter', $body);
        }
        self::assertStringContainsString('No', $text);
    }

    #[Test]
    public function multiStepFieldsFallBackToHumanizedLabelsWithoutSchema(): void
    {
        $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            ['uid' => 1, 'title' => 'Wizard'],
            ['wizard' => ['step_1' => ['first_name' => 'Ada']]],
            $this->request()
        );

        self::assertStringContainsString('Wizard / Step 1 / First Name (wizard.step_1.first_name): Ada', (string)$this->sent[0]->getTextBody());
    }

    #[Test]
    public function translatedSchemaTakesPrecedenceForLabels(): void
    {
        $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            [
                'uid' => 1,
                'title' => 'Contact',
                'schema_json' => json_encode([['$formkit' => 'text', 'name' => 'name', 'label' => 'Name']], JSON_THROW_ON_ERROR),
                '_translatedSchema' => [['$formkit' => 'text', 'name' => 'name', 'label' => 'Vollständiger Name']],
            ],
            ['name' => 'Erika'],
            $this->request()
        );

        self::assertStringContainsString('Vollständiger Name (name): Erika', (string)$this->sent[0]->getTextBody());
    }

    #[Test]
    public function germanSiteLanguageProducesAGermanMail(): void
    {
        $de = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'Deutsch', 'locale' => 'de_DE.UTF-8', 'typo3Language' => 'de']);

        $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            ['uid' => 1, 'title' => 'Support-Anfrage', 'schema_json' => json_encode([
                ['$formkit' => 'checkbox', 'name' => 'callback', 'label' => 'Rückruf erwünscht'],
            ], JSON_THROW_ON_ERROR)],
            ['callback' => true],
            $this->request()->withAttribute('language', $de)
        );

        $mail = $this->sent[0];
        self::assertSame('Neue Formulareinsendung: Support-Anfrage', $mail->getSubject());
        $html = (string)$mail->getHtmlBody();
        self::assertStringContainsString('Feld', $html);
        self::assertStringContainsString('Übermittelter Wert', $html);
        self::assertStringContainsString('Rückruf erwünscht', $html);
        self::assertStringContainsString('Ja', $html);
        self::assertStringContainsString('Ja', (string)$mail->getTextBody());
    }

    #[Test]
    public function localeFromFormRecordIsUsedWhenNoSiteLanguageIsPresent(): void
    {
        $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            ['uid' => 1, 'title' => 'Kontakt', '_locale' => 'de'],
            ['a' => 'b'],
            $this->request()
        );

        self::assertSame('Neue Formulareinsendung: Kontakt', $this->sent[0]->getSubject());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function recipientInjectionAttempts(): array
    {
        return [
            'crlf bcc header' => ["victim@example.org\r\nBcc: evil@attacker.test"],
            'lf header' => ["victim@example.org\nCc: evil@attacker.test"],
            'comma list' => ['victim@example.org,evil@attacker.test'],
            'semicolon list' => ['victim@example.org;evil@attacker.test'],
            'space separated' => ['victim@example.org evil@attacker.test'],
            'display name form' => ['Evil <evil@attacker.test>'],
            'angle brackets' => ['<evil@attacker.test>'],
            'quoted local part with comma' => ['"a,b"@example.org, evil@attacker.test'],
            'not an email' => ['hello'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('recipientInjectionAttempts')]
    public function recipientPlaceholderInjectionAttemptsAreRejectedAndNothingIsSent(string $malicious): void
    {
        $logger = $this->createLogger();

        $result = $this->createFinisher($logger)->execute(
            ['type' => 'email', 'recipientAddress' => '{email}'],
            ['uid' => 1, 'title' => 'Contact'],
            ['email' => $malicious],
            $this->request()
        );

        self::assertSame(['sent' => false, 'reason' => 'Invalid or missing recipientAddress'], $result);
        self::assertSame([], $this->sent);
        self::assertTrue($logger->has('warning', 'invalid or missing recipientAddress'));
    }

    #[Test]
    public function recipientTemplateWithUnknownPlaceholderOrNonScalarValueIsRejected(): void
    {
        foreach ([['other' => 'x@example.org'], ['email' => ['a@example.org']]] as $payload) {
            $result = $this->createFinisher()->execute(['type' => 'email', 'recipientAddress' => '{email}'], ['uid' => 1], $payload, $this->request());
            self::assertFalse($result['sent']);
        }
        $missing = $this->createFinisher()->execute(['type' => 'email'], ['uid' => 1], ['a' => 'b'], $this->request());
        self::assertFalse($missing['sent']);
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function headerInjectionInSubjectSenderNameReplyToAndCcIsNeutralized(): void
    {
        $result = $this->createFinisher()->execute(
            [
                'type' => 'email',
                'recipientAddress' => 'owner@example.org',
                'subject' => 'Re: {topic}',
                'senderName' => '{name}',
                'senderAddress' => '{sender}',
                'replyToAddress' => '{reply}',
                'ccAddress' => '{cc_field}',
                'bccAddress' => '{bcc_field}',
            ],
            ['uid' => 1, 'title' => 'Contact'],
            [
                'topic' => "Hello\r\nBcc: evil@attacker.test",
                'name' => "Ada\r\nBcc: evil@attacker.test",
                'sender' => "ceo@company.test\r\nBcc: evil@attacker.test",
                'reply' => "reply@example.org\r\nBcc: evil@attacker.test",
                'cc_field' => 'victim1@example.org, victim2@example.org; victim3@example.org',
                'bcc_field' => "bcc@example.org\r\nBcc: evil@attacker.test",
            ],
            $this->request()
        );

        self::assertTrue($result['sent']);
        $mail = $this->sent[0];
        self::assertStringNotContainsString("\n", $mail->getSubject() ?? '');
        self::assertStringNotContainsString("\r", $mail->getSubject() ?? '');
        self::assertSame('Re: Hello  Bcc: evil@attacker.test', $mail->getSubject());
        self::assertStringNotContainsString("\n", $mail->getFrom()[0]->getName());
        self::assertSame('forms@company.example.org', $mail->getFrom()[0]->getAddress());
        self::assertSame([], $mail->getReplyTo());
        self::assertSame([], $mail->getCc());
        self::assertSame([], $mail->getBcc());
        foreach (array_merge($mail->getTo(), $mail->getFrom(), $mail->getReplyTo()) as $address) {
            self::assertStringNotContainsString('evil@attacker.test', $address->getAddress());
        }
    }

    #[Test]
    public function attachmentsAreIncludedByDefaultOnlyForStaticRecipients(): void
    {
        $file = $this->tempFile('cv-content');
        $uploads = [['localPath' => $file, 'name' => 'cv.pdf', 'mime' => 'application/pdf']];

        $static = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'hr@example.org'],
            ['uid' => 1, '_uploadedFiles' => $uploads],
            ['a' => 'b'],
            $this->request()
        );
        $placeholder = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => '{email}'],
            ['uid' => 1, '_uploadedFiles' => $uploads],
            ['email' => 'ada@example.org'],
            $this->request()
        );

        self::assertSame(1, $static['attachmentsCount']);
        self::assertSame(0, $placeholder['attachmentsCount'], 'User-controlled recipients must not receive uploads by default.');
        self::assertCount(1, $this->sent[0]->getAttachments());
        self::assertStringContainsString('cv.pdf', $this->sent[0]->getAttachments()[0]->asDebugString());
        self::assertCount(0, $this->sent[1]->getAttachments());
    }

    #[Test]
    public function explicitAttachUploadsSettingOverridesTheDefaultInBothDirections(): void
    {
        $file = $this->tempFile('data');
        $uploads = [['localPath' => $file, 'name' => 'a.txt', 'mime' => 'text/plain']];

        $forcedOn = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => '{email}', 'attachUploads' => true],
            ['uid' => 1, '_uploadedFiles' => $uploads],
            ['email' => 'ada@example.org'],
            $this->request()
        );
        $forcedOff = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'hr@example.org', 'attachUploads' => false],
            ['uid' => 1, '_uploadedFiles' => $uploads],
            ['a' => 'b'],
            $this->request()
        );

        self::assertSame(1, $forcedOn['attachmentsCount']);
        self::assertSame(0, $forcedOff['attachmentsCount']);
    }

    #[Test]
    public function missingUnreadableOrMalformedUploadEntriesAreSkipped(): void
    {
        $file = $this->tempFile('data');

        $result = $this->createFinisher()->execute(
            ['type' => 'email', 'recipientAddress' => 'hr@example.org'],
            ['uid' => 1, '_uploadedFiles' => [
                ['localPath' => '/nonexistent/file.pdf', 'name' => 'ghost.pdf'],
                ['name' => 'no-path.pdf'],
                'not-an-array',
                ['localPath' => $file],
            ]],
            ['a' => 'b'],
            $this->request()
        );

        self::assertTrue($result['sent']);
        self::assertSame(1, $result['attachmentsCount']);
        self::assertStringContainsString(basename($file), $this->sent[0]->getAttachments()[0]->asDebugString());
    }

    #[Test]
    public function deliveryFailureIsLoggedAndReturnedAsGenericResult(): void
    {
        $logger = $this->createLogger();

        $result = $this->createFinisher($logger, new \RuntimeException('SMTP password rejected by smtp.internal:587'))->execute(
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            ['uid' => 1, 'title' => 'Contact'],
            ['a' => 'b'],
            $this->request()
        );

        self::assertSame(['sent' => false, 'reason' => 'Email delivery failed'], $result);
        self::assertTrue($logger->has('error', 'Email delivery failed'));
        self::assertStringNotContainsString('smtp.internal', (string)json_encode($result));
    }

    #[Test]
    public function deliveryFailureDoesNotBreakTheSubmissionResponseOrLeakDetails(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
            ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email'],
        ];
        $formUid = $this->createForm($schema, [
            ['type' => 'email', 'recipientAddress' => 'owner@example.org'],
            ['type' => 'redirect', 'target' => '/thanks'],
        ]);
        $controller = $this->createController($this->createRunner([
            $this->createFinisher(null, new \RuntimeException('SMTP password rejected by smtp.internal:587')),
            new RedirectFinisher(),
        ]));

        $response = $this->submit($controller, $formUid, ['name' => 'Ada', 'email' => 'ada@example.org']);

        self::assertSame(200, $response['status']);
        self::assertTrue($response['body']['submitted']);
        self::assertSame('/thanks', $response['body']['redirectUrl'], 'Later finishers still run after a mail failure.');
        $json = (string)json_encode($response['body']);
        self::assertStringNotContainsString('smtp.internal', $json);
        self::assertStringNotContainsString('owner@example.org', $json);
    }

    #[Test]
    public function fullSubmissionPipelineSendsOneMailWithTheSubmittedValues(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'name', 'label' => 'Your name', 'validation' => 'required'],
            ['$formkit' => 'email', 'name' => 'email', 'label' => 'Your email', 'validation' => 'required|email'],
        ];
        $formUid = $this->createForm($schema, [
            ['type' => 'email', 'recipientAddress' => '{email}', 'subject' => 'Hi {name}'],
        ], 'Newsletter');
        $controller = $this->createController($this->createRunner([$this->createFinisher()]));

        $response = $this->submit($controller, $formUid, ['name' => 'Ada', 'email' => 'ada@example.org', 'injected' => 'x'], $this->request());

        self::assertSame(200, $response['status']);
        self::assertCount(1, $this->sent);
        self::assertSame('Hi Ada', $this->sent[0]->getSubject());
        $text = (string)$this->sent[0]->getTextBody();
        self::assertStringContainsString('Your name (name): Ada', $text);
        self::assertStringContainsString('Your email (email): ada@example.org', $text);
        self::assertStringNotContainsString('injected', $text, 'Fields outside the schema never reach the mail.');
    }

    private function createFinisher(?object $logger = null, ?\Throwable $mailerFailure = null): EmailFinisher
    {
        $mailer = self::createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(function (object $email) use ($mailerFailure): void {
            if ($mailerFailure !== null) {
                throw $mailerFailure;
            }
            self::assertInstanceOf(FluidEmail::class, $email);
            $this->sent[] = $email;
        });

        return new EmailFinisher(
            $mailer,
            null,
            $this->get(ValidationTranslator::class),
            $this->createSettingsService(),
            $logger instanceof LoggerInterface ? $logger : null
        );
    }

    private function request(): ServerRequestInterface
    {
        $request = new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], [
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_HOST' => 'example.org',
            'HTTPS' => 'on',
            'REQUEST_URI' => '/_formstudio/submit',
        ]);

        return $request
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('site', $this->createSite())
            ->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fk_mail_test_');
        self::assertIsString($path);
        file_put_contents($path, $content);
        $this->registerShutdown($path);

        return $path;
    }

    private function registerShutdown(string $path): void
    {
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });
    }
}
