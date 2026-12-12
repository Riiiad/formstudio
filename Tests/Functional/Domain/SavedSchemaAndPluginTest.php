<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Domain;

use PHPUnit\Framework\Attributes\Test;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\DataProcessing\FormstudioSchemaProcessor;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Validation\SchemaValidator;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class SavedSchemaAndPluginTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    #[Test]
    public function savedSchemaIsPersistedAndValidatedAgainstPayloadsAndGuardrails(): void
    {
        $repository = $this->get(FormRepository::class);
        $validator = $this->get(SchemaValidator::class);

        $schema = [
            [
                'id' => 'node_name',
                '$formkit' => 'text',
                'name' => 'full_name',
                'label' => 'Full Name',
                'validation' => 'required|length:3,80',
            ],
            [
                'id' => 'node_email',
                '$formkit' => 'email',
                'name' => 'email',
                'label' => 'Email Address',
                'validation' => 'required|email',
            ],
            [
                'id' => 'node_group',
                '$formkit' => 'group',
                'name' => 'company',
                'label' => 'Company Details',
                'children' => [
                    [
                        'id' => 'node_vat',
                        '$formkit' => 'text',
                        'name' => 'vat_id',
                        'label' => 'VAT ID',
                        'validation' => 'required|matches:/^DE[0-9]{9}$/',
                    ],
                ],
            ],
            [
                'id' => 'node_consent',
                '$formkit' => 'checkbox',
                'name' => 'consent',
                'label' => 'I accept the privacy policy',
                'validation' => 'accepted',
            ],
        ];

        $finishers = [
            ['type' => 'database', 'retentionDays' => 30],
            ['type' => 'redirect', 'target' => 't3://page?uid=10'],
        ];

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Enterprise Inquiry Form',
            'identifier' => 'enterprise-inquiry',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
        ]);

        self::assertGreaterThan(0, $formUid);

        // Verify upsert by identifier when uid=0 is passed on subsequent save
        $updatedUid = $repository->save([
            'uid' => 0,
            'pid' => 1,
            'title' => 'Enterprise Inquiry Form Updated',
            'identifier' => 'enterprise-inquiry',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
        ]);
        self::assertSame($formUid, $updatedUid);

        $savedRecord = $repository->findByUid($formUid);
        self::assertNotNull($savedRecord);
        self::assertSame('Enterprise Inquiry Form Updated', $savedRecord['title']);

        /** @var array<int, array<string, mixed>> $persistedSchema */
        $persistedSchema = json_decode((string)$savedRecord['schema_json'], true, 512, JSON_THROW_ON_ERROR);

        // Validate saved schema against WCAG 2.2 AA / EAA guardrails
        $a11yReport = $validator->validateAccessibilityGuardrails($persistedSchema);
        self::assertTrue($a11yReport['valid']);
        self::assertSame([], $a11yReport['errors']);

        // Validate invalid payload against saved schema
        $invalidResult = $validator->validate($persistedSchema, [
            'full_name' => 'Al',
            'email' => 'not-an-email',
            'company' => ['vat_id' => 'INVALID'],
            'consent' => false,
        ]);
        self::assertFalse($invalidResult->isValid());
        self::assertArrayHasKey('full_name', $invalidResult->getErrors());
        self::assertArrayHasKey('email', $invalidResult->getErrors());
        self::assertArrayHasKey('company.vat_id', $invalidResult->getErrors());
        self::assertArrayHasKey('consent', $invalidResult->getErrors());

        // Validate valid payload against saved schema
        $validResult = $validator->validate($persistedSchema, [
            'full_name' => 'Grace Hopper',
            'email' => 'grace@navy.mil',
            'company' => ['vat_id' => 'DE123456789'],
            'consent' => true,
        ]);
        self::assertTrue($validResult->isValid());
        self::assertSame([], $validResult->getErrors());
    }

    #[Test]
    public function pluginContentElementSavesConvertsAndProcessesSavedFormSchema(): void
    {
        $repository = $this->get(FormRepository::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $processor = $this->get(FormstudioSchemaProcessor::class);

        $schema = [
            [
                'id' => 'node_1',
                '$formkit' => 'email',
                'name' => 'subscriber_email',
                'label' => 'Subscriber Email',
                'validation' => 'required|email',
            ],
        ];

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Newsletter Signup',
            'identifier' => 'newsletter-signup',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([['type' => 'database', 'retentionDays' => 14]], JSON_THROW_ON_ERROR),
        ]);

        // Insert a tt_content plugin record referencing the saved Form
        $ttContentConnection = $connectionPool->getConnectionForTable('tt_content');
        $ttContentConnection->insert('tt_content', [
            'pid' => 1,
            'CType' => 'formstudio_form',
            'header' => 'Subscribe to Updates',
            'tx_formstudio_form' => $formUid,
            'tx_formstudio_overrides' => '{"submitLabel":"Join Newsletter"}',
        ]);
        $ttContentUid = (int)$ttContentConnection->lastInsertId();
        self::assertGreaterThan(0, $ttContentUid);

        $rawContentRow = $ttContentConnection->select(
            ['*'],
            'tt_content',
            ['uid' => $ttContentUid]
        )->fetchAssociative();
        self::assertIsArray($rawContentRow);

        // Regression test: BackendUtility::convertDatabaseRowValuesToPhp must never throw ValueNotConvertible
        $convertedContentRow = BackendUtility::convertDatabaseRowValuesToPhp('tt_content', $rawContentRow);
        self::assertSame('formstudio_form', $convertedContentRow['CType']);
        self::assertSame($formUid, (int)$convertedContentRow['tx_formstudio_form']);

        $savedFormRow = $repository->findByUid($formUid);
        self::assertIsArray($savedFormRow);
        $convertedFormRow = BackendUtility::convertDatabaseRowValuesToPhp('tx_formstudio_domain_model_form', $savedFormRow);
        self::assertSame('newsletter-signup', $convertedFormRow['identifier']);

        // Execute FormstudioSchemaProcessor for the plugin content element
        $cObjMock = self::createStub(ContentObjectRenderer::class);
        $cObjMock->method('stdWrapValue')->willReturn('formstudioConfig');

        $processedData = $processor->process(
            $cObjMock,
            [],
            ['as' => 'formstudioConfig'],
            ['data' => $convertedContentRow]
        );

        self::assertIsArray($processedData['formstudioConfig'] ?? null);
        self::assertSame($formUid, $processedData['formstudioConfig']['uid']);
        self::assertSame('newsletter-signup', $processedData['formstudioConfig']['identifier']);

        $decodedAttributes = json_decode((string)$processedData['formstudioConfig']['jsonAttributes'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedAttributes);
        self::assertSame($formUid, $decodedAttributes['formUid']);
        self::assertSame('Join Newsletter', $decodedAttributes['overrides']['submitLabel'] ?? null);
        self::assertSame('subscriber_email', $decodedAttributes['schema'][0]['name'] ?? null);
        self::assertNotEmpty($decodedAttributes['csrfToken']);
    }

    #[Test]
    public function backendAjaxControllerBlocksInaccessibleSchemaAndSavesAccessibleSchema(): void
    {
        $controller = $this->get(FormBuilderAjaxController::class);
        $streamFactory = new StreamFactory();

        // Simulate admin BackendUserAuthentication
        $beUser = self::createStub(BackendUserAuthentication::class);
        $beUser->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $beUser;

        // 1. Inaccessible schema (missing label and aria-label) -> HTTP 422
        $inaccessibleRequest = (new ServerRequest('https://example.com/typo3/ajax/formstudio/schema/save', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'title' => 'Broken Form',
                'identifier' => 'broken-form',
                'schema' => [
                    [
                        '$formkit' => 'text',
                        'name' => 'unlabeled_input',
                        'placeholder' => 'No label here',
                    ],
                ],
                'finishers' => [],
            ], JSON_THROW_ON_ERROR)));

        $inaccessibleResponse = $controller->saveAction($inaccessibleRequest);
        self::assertSame(422, $inaccessibleResponse->getStatusCode());
        $inaccessibleBody = json_decode((string)$inaccessibleResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($inaccessibleBody['saved']);
        self::assertNotEmpty($inaccessibleBody['accessibilityErrors']);

        // 2. Accessible schema -> HTTP 200 and persisted
        $accessibleRequest = (new ServerRequest('https://example.com/typo3/ajax/formstudio/schema/save', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'title' => 'Accessible Support Form',
                'identifier' => 'accessible-support-form',
                'schema' => [
                    [
                        '$formkit' => 'text',
                        'name' => 'subject',
                        'label' => 'Support Subject',
                        'validation' => 'required|length:5,100',
                    ],
                ],
                'finishers' => [
                    ['type' => 'database', 'retentionDays' => 30],
                ],
            ], JSON_THROW_ON_ERROR)));

        $accessibleResponse = $controller->saveAction($accessibleRequest);
        self::assertSame(200, $accessibleResponse->getStatusCode());
        $accessibleBody = json_decode((string)$accessibleResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($accessibleBody['saved']);
        self::assertGreaterThan(0, $accessibleBody['uid']);
    }
}
