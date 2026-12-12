<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Validation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Validation\SchemaValidator;

final class SchemaValidatorTest extends TestCase
{
    private SchemaValidator $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new SchemaValidator();
    }

    #[Test]
    public function validatePassesWithValidFlatSchemaAndPayload(): void
    {
        $schema = [
            [
                '$formkit' => 'text',
                'name' => 'full_name',
                'label' => 'Full Name',
                'validation' => 'required|length:3,80',
            ],
            [
                '$formkit' => 'email',
                'name' => 'email',
                'label' => 'Email Address',
                'validation' => 'required|email',
            ],
            [
                '$formkit' => 'checkbox',
                'name' => 'privacy',
                'label' => 'Privacy Policy',
                'validation' => 'accepted',
            ],
        ];

        $payload = [
            'full_name' => 'Ada Lovelace',
            'email' => 'ada@analytical-engine.org',
            'privacy' => true,
        ];

        $result = $this->subject->validate($schema, $payload);

        self::assertTrue($result->isValid());
        self::assertSame([], $result->getErrors());
    }

    #[Test]
    public function validateReturnsStructuredErrorsForInvalidFlatFields(): void
    {
        $schema = [
            [
                '$formkit' => 'text',
                'name' => 'username',
                'label' => 'Username',
                'validation' => 'required|length:5,15|alphanumeric',
            ],
            [
                '$formkit' => 'email',
                'name' => 'contact_email',
                'label' => 'Contact Email',
                'validation' => 'required|email',
            ],
            [
                '$formkit' => 'number',
                'name' => 'age',
                'label' => 'Age',
                'validation' => 'min:18|max:99',
            ],
            [
                '$formkit' => 'checkbox',
                'name' => 'terms',
                'label' => 'Terms of Service',
                'validation' => 'accepted',
            ],
        ];

        $payload = [
            'username' => 'ab!',
            'contact_email' => 'not-an-email',
            'age' => 14,
            'terms' => false,
        ];

        $result = $this->subject->validate($schema, $payload);

        self::assertFalse($result->isValid());
        $errors = $result->getErrors();

        self::assertArrayHasKey('username', $errors);
        self::assertCount(2, $errors['username']);
        self::assertStringContainsString('at least 5 characters', $errors['username'][0]);
        self::assertStringContainsString('letters and numbers', $errors['username'][1]);

        self::assertArrayHasKey('contact_email', $errors);
        self::assertStringContainsString('valid email address', $errors['contact_email'][0]);

        self::assertArrayHasKey('age', $errors);
        self::assertStringContainsString('at least 18', $errors['age'][0]);

        self::assertArrayHasKey('terms', $errors);
        self::assertStringContainsString('Please accept Terms of Service', $errors['terms'][0]);
    }

    #[Test]
    public function validateTraversesNestedGroupsRepeatersAndDomWrappers(): void
    {
        $schema = [
            [
                '$el' => 'div',
                'attrs' => ['class' => 'grid-wrapper'],
                'children' => [
                    [
                        '$formkit' => 'group',
                        'name' => 'company',
                        'children' => [
                            [
                                '$formkit' => 'text',
                                'name' => 'vat_id',
                                'label' => 'VAT ID',
                                'validation' => [
                                    ['required'],
                                    ['matches', '/^DE[0-9]{9}$/'],
                                ],
                            ],
                        ],
                    ],
                    [
                        '$formkit' => 'repeater',
                        'name' => 'attendees',
                        'label' => 'Attendees',
                        'children' => [
                            [
                                '$formkit' => 'email',
                                'name' => 'attendee_email',
                                'label' => 'Attendee Email',
                                'validation' => 'required|email',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $payload = [
            'company' => [
                'vat_id' => 'INVALID',
            ],
            'attendees' => [
                ['attendee_email' => 'valid@example.com'],
                ['attendee_email' => 'broken-email'],
            ],
        ];

        $result = $this->subject->validate($schema, $payload);

        self::assertFalse($result->isValid());
        $errors = $result->getErrors();

        self::assertArrayHasKey('company.vat_id', $errors);
        self::assertArrayNotHasKey('attendees.0.attendee_email', $errors);
        self::assertArrayHasKey('attendees.1.attendee_email', $errors);
    }

    #[Test]
    public function validateSkipsConditionalNodesWhenConditionIsFalse(): void
    {
        $schema = [
            [
                '$formkit' => 'checkbox',
                'name' => 'subscribe_newsletter',
                'label' => 'Subscribe to Newsletter',
            ],
            [
                '$formkit' => 'email',
                'name' => 'newsletter_email',
                'label' => 'Newsletter Email',
                'if' => '$get(subscribe_newsletter).value == true',
                'validation' => 'required|email',
            ],
        ];

        $resultWhenUnchecked = $this->subject->validate($schema, [
            'subscribe_newsletter' => false,
            'newsletter_email' => '',
        ]);
        self::assertTrue($resultWhenUnchecked->isValid());

        $resultWhenChecked = $this->subject->validate($schema, [
            'subscribe_newsletter' => true,
            'newsletter_email' => '',
        ]);
        self::assertFalse($resultWhenChecked->isValid());
        self::assertArrayHasKey('newsletter_email', $resultWhenChecked->getErrors());
    }

    #[Test]
    public function validateEvaluatesCompoundComparisonAndNestedConditions(): void
    {
        $schema = [
            [
                '$formkit' => 'select',
                'name' => 'inquiry_type',
                'label' => 'Inquiry Type',
                'options' => [
                    ['label' => 'General', 'value' => 'general'],
                    ['label' => 'Support', 'value' => 'support'],
                ],
            ],
            [
                '$formkit' => 'number',
                'name' => 'order_total',
                'label' => 'Order Total',
            ],
            [
                '$formkit' => 'text',
                'name' => 'priority_code',
                'label' => 'Priority Code',
                'if' => "\$value.inquiry_type == 'support' && \$value.order_total >= 100",
                'validation' => 'required',
            ],
            [
                '$formkit' => 'text',
                'name' => 'fallback_note',
                'label' => 'Fallback Note',
                'if' => '!$value.priority_code',
                'validation' => 'required',
            ],
        ];

        // Condition for priority_code is false (order_total < 100), so priority_code is skipped,
        // while fallback_note condition (!$value.priority_code) is true and requires a value.
        $res1 = $this->subject->validate($schema, [
            'inquiry_type' => 'support',
            'order_total' => 50,
            'priority_code' => '',
            'fallback_note' => 'Standard follow-up',
        ]);
        self::assertTrue($res1->isValid());

        // Condition for priority_code is true -> missing priority_code must fail
        $res2 = $this->subject->validate($schema, [
            'inquiry_type' => 'support',
            'order_total' => 150,
            'priority_code' => '',
            'fallback_note' => 'Has note',
        ]);
        self::assertFalse($res2->isValid());
        self::assertArrayHasKey('priority_code', $res2->getErrors());
    }

    #[Test]
    public function validateEnforcesStrictFileMimeValidation(): void
    {
        $schema = [
            [
                '$formkit' => 'file',
                'name' => 'resume',
                'label' => 'Resume PDF',
                'validation' => 'required|mime:application/pdf',
            ],
        ];

        $invalidPayload = [
            'resume' => [
                ['name' => 'exploit.php', 'mime' => 'application/x-httpd-php'],
            ],
        ];

        $result = $this->subject->validate($schema, $invalidPayload);
        self::assertFalse($result->isValid());
        self::assertArrayHasKey('resume', $result->getErrors());
        self::assertStringContainsString('invalid MIME type', $result->getFieldErrors('resume')[0]);

        $validPayload = [
            'resume' => [
                ['name' => 'cv.pdf', 'mime' => 'application/pdf'],
            ],
        ];

        $validResult = $this->subject->validate($schema, $validPayload);
        self::assertTrue($validResult->isValid());
    }

    #[Test]
    public function validateAccessibilityGuardrailsDetectsMissingLabelsAndPlaceholderOnlyWarnings(): void
    {
        $inaccessibleSchema = [
            [
                '$formkit' => 'text',
                'name' => 'first_name',
                'placeholder' => 'Enter first name...',
            ],
            [
                '$formkit' => 'email',
                'name' => 'accessible_aria_input',
                'placeholder' => 'Search...',
                'attrs' => [
                    'aria-label' => 'Search by email',
                ],
            ],
        ];

        $report = $this->subject->validateAccessibilityGuardrails($inaccessibleSchema);

        self::assertFalse($report['valid']);
        self::assertCount(1, $report['errors']);
        self::assertStringContainsString('first_name', $report['errors'][0]);
        self::assertCount(2, $report['warnings']);
    }
}
