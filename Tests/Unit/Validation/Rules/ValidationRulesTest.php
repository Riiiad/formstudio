<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Validation\Rules;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Validation\Rules\AcceptedRule;
use Rzt\Formstudio\Validation\Rules\ConfirmRule;
use Rzt\Formstudio\Validation\Rules\DateRule;
use Rzt\Formstudio\Validation\Rules\EmailRule;
use Rzt\Formstudio\Validation\Rules\FileMimeRule;
use Rzt\Formstudio\Validation\Rules\LengthRule;
use Rzt\Formstudio\Validation\Rules\OptionsInRule;
use Rzt\Formstudio\Validation\Rules\RegexRule;
use Rzt\Formstudio\Validation\Rules\RequiredRule;
use Rzt\Formstudio\Validation\SchemaValidator;

final class ValidationRulesTest extends TestCase
{
    #[Test]
    public function requiredRuleValidatesEmptyNullFalseAndTrimmedValues(): void
    {
        $rule = new RequiredRule();

        self::assertTrue($rule->supports('required'));
        self::assertFalse($rule->supports('email'));

        $node = ['label' => 'Company Name'];

        self::assertSame('Company Name is required.', $rule->validate('company', null, [], $node));
        self::assertSame('Company Name is required.', $rule->validate('company', '', [], $node));
        self::assertSame('Company Name is required.', $rule->validate('company', [], [], $node));
        self::assertSame('Company Name is required.', $rule->validate('company', false, [], $node));
        self::assertNull($rule->validate('company', '   ', [], $node));
        self::assertSame('Company Name is required.', $rule->validate('company', '   ', ['trim'], $node));
        self::assertNull($rule->validate('company', 'ACME GmbH', ['trim'], $node));
    }

    #[Test]
    public function emailRuleValidatesFormatAndAllowsEmptyOptionalValues(): void
    {
        $rule = new EmailRule();

        self::assertTrue($rule->supports('email'));
        self::assertFalse($rule->supports('required'));

        $node = ['label' => 'Work Email'];

        self::assertNull($rule->validate('work_email', '', [], $node));
        self::assertNull($rule->validate('work_email', null, [], $node));
        self::assertNull($rule->validate('work_email', 'dev@typo3.org', [], $node));
        self::assertSame(
            'Please enter a valid email address for Work Email.',
            $rule->validate('work_email', 'invalid-email@', [], $node)
        );
    }

    #[Test]
    public function lengthRuleValidatesLengthMinMaxAndBetween(): void
    {
        $rule = new LengthRule();

        self::assertTrue($rule->supports('length'));
        self::assertTrue($rule->supports('min'));
        self::assertTrue($rule->supports('max'));
        self::assertTrue($rule->supports('between'));

        // String length:min,max
        self::assertSame(
            'Bio must be at least 5 characters long.',
            $rule->validate('bio', 'abc', ['5', '10'], ['label' => 'Bio', '_activeRuleName' => 'length'])
        );
        self::assertSame(
            'Bio cannot exceed 10 characters.',
            $rule->validate('bio', '01234567890', ['5', '10'], ['label' => 'Bio', '_activeRuleName' => 'length'])
        );
        self::assertNull(
            $rule->validate('bio', 'Hello!', ['5', '10'], ['label' => 'Bio', '_activeRuleName' => 'length'])
        );

        // Numeric min / max / between
        self::assertSame(
            'Quantity must be at least 10.',
            $rule->validate('qty', 4, ['10'], ['label' => 'Quantity', '_activeRuleName' => 'min'])
        );
        self::assertSame(
            'Quantity must be at most 50.',
            $rule->validate('qty', 75, ['50'], ['label' => 'Quantity', '_activeRuleName' => 'max'])
        );
        self::assertSame(
            'Rating must be between 1 and 5.',
            $rule->validate('rating', 9, ['1', '5'], ['label' => 'Rating', '_activeRuleName' => 'between'])
        );
        self::assertNull(
            $rule->validate('rating', 4, ['1', '5'], ['label' => 'Rating', '_activeRuleName' => 'between'])
        );
    }

    #[Test]
    public function regexRuleValidatesAlphaAlphanumericNumberUrlAndCustomPattern(): void
    {
        $rule = new RegexRule();

        self::assertTrue($rule->supports('matches'));
        self::assertTrue($rule->supports('alpha'));
        self::assertTrue($rule->supports('alphanumeric'));
        self::assertTrue($rule->supports('number'));
        self::assertTrue($rule->supports('url'));

        self::assertSame(
            'First Name may only contain alphabetical characters.',
            $rule->validate('first_name', 'John123', [], ['label' => 'First Name', '_activeRuleName' => 'alpha'])
        );
        self::assertNull(
            $rule->validate('first_name', 'Jöhn', [], ['label' => 'First Name', '_activeRuleName' => 'alpha'])
        );

        self::assertSame(
            'Code may only contain letters and numbers.',
            $rule->validate('code', 'AB-12', [], ['label' => 'Code', '_activeRuleName' => 'alphanumeric'])
        );
        self::assertNull(
            $rule->validate('code', 'AB12', [], ['label' => 'Code', '_activeRuleName' => 'alphanumeric'])
        );

        self::assertSame(
            'Amount must be a valid number.',
            $rule->validate('amount', 'abc', [], ['label' => 'Amount', '_activeRuleName' => 'number'])
        );
        self::assertNull(
            $rule->validate('amount', '42.5', [], ['label' => 'Amount', '_activeRuleName' => 'number'])
        );

        self::assertSame(
            'Website must be a valid URL.',
            $rule->validate('website', 'not-a-url', [], ['label' => 'Website', '_activeRuleName' => 'url'])
        );
        self::assertNull(
            $rule->validate('website', 'https://typo3.org', [], ['label' => 'Website', '_activeRuleName' => 'url'])
        );

        self::assertSame(
            'Postal Code is not in the required format.',
            $rule->validate('zip', '123', ['/^[0-9]{5}$/'], ['label' => 'Postal Code', '_activeRuleName' => 'matches'])
        );
        self::assertNull(
            $rule->validate('zip', '10115', ['/^[0-9]{5}$/'], ['label' => 'Postal Code', '_activeRuleName' => 'matches'])
        );
    }

    #[Test]
    public function acceptedRuleValidatesTruthyValues(): void
    {
        $rule = new AcceptedRule();

        self::assertTrue($rule->supports('accepted'));
        self::assertNull($rule->validate('gdpr', true, [], ['label' => 'GDPR Consent']));
        self::assertNull($rule->validate('gdpr', 'yes', [], ['label' => 'GDPR Consent']));
        self::assertNull($rule->validate('gdpr', '1', [], ['label' => 'GDPR Consent']));
        self::assertNull($rule->validate('gdpr', 1, [], ['label' => 'GDPR Consent']));
        self::assertSame(
            'Please accept GDPR Consent.',
            $rule->validate('gdpr', false, [], ['label' => 'GDPR Consent'])
        );
        self::assertSame(
            'Please accept GDPR Consent.',
            $rule->validate('gdpr', 'no', [], ['label' => 'GDPR Consent'])
        );
    }

    #[Test]
    public function fileMimeRuleEnforcesDefaultAndCustomMimeWhitelists(): void
    {
        $rule = new FileMimeRule();

        self::assertTrue($rule->supports('mime'));
        self::assertTrue($rule->supports('file_mime'));

        // Default whitelist allows application/pdf and image/png, blocks application/x-sh
        self::assertNull(
            $rule->validate('upload', ['name' => 'doc.pdf', 'mime' => 'application/pdf'], [], ['label' => 'Attachment'])
        );
        self::assertNotNull(
            $rule->validate('upload', ['name' => 'script.sh', 'mime' => 'application/x-sh'], [], ['label' => 'Attachment'])
        );

        // Custom MIME list
        self::assertNull(
            $rule->validate(
                'avatar',
                [['name' => 'photo.png', 'type' => 'image/png']],
                ['image/png', 'image/jpeg'],
                ['label' => 'Avatar']
            )
        );
        self::assertSame(
            'File uploaded for Avatar has an invalid MIME type. Allowed: image/png, image/jpeg.',
            $rule->validate(
                'avatar',
                [['name' => 'doc.pdf', 'type' => 'application/pdf']],
                ['image/png', 'image/jpeg'],
                ['label' => 'Avatar']
            )
        );
    }

    #[Test]
    public function optionsInConfirmDateRulesAndGermanLocalizationWorkCorrectly(): void
    {
        $inRule = new OptionsInRule();
        self::assertTrue($inRule->supports('in'));
        self::assertTrue($inRule->supports('options_in'));

        $selectNode = [
            '$formkit' => 'select',
            'name' => 'department',
            'label' => 'Department',
            'options' => [
                ['label' => 'Admissions', 'value' => 'admissions'],
                ['label' => 'IT Support', 'value' => 'it'],
            ],
        ];
        self::assertNull($inRule->validate('department', 'admissions', [], $selectNode));
        self::assertSame(
            'Department contains an invalid selection.',
            $inRule->validate('department', 'forged_admin_role', [], $selectNode)
        );
        self::assertSame(
            'Department enthält eine ungültige Auswahl.',
            $inRule->validate('department', 'forged_admin_role', [], [...$selectNode, '_locale' => 'de'])
        );

        // ConfirmRule
        $confirmRule = new ConfirmRule();
        self::assertTrue($confirmRule->supports('confirm'));
        self::assertNull($confirmRule->validate(
            'email_confirm',
            'ada@example.org',
            [],
            ['label' => 'Confirm Email'],
            ['email' => 'ada@example.org', 'email_confirm' => 'ada@example.org']
        ));
        self::assertSame(
            'Confirm Email does not match email.',
            $confirmRule->validate(
                'email_confirm',
                'wrong@example.org',
                [],
                ['label' => 'Confirm Email'],
                ['email' => 'ada@example.org', 'email_confirm' => 'wrong@example.org']
            )
        );

        // DateRule
        $dateRule = new DateRule();
        self::assertTrue($dateRule->supports('date_before'));
        self::assertTrue($dateRule->supports('date_after'));
        self::assertTrue($dateRule->supports('date_between'));
        self::assertNull($dateRule->validate('dob', '2000-05-10', ['2025-01-01'], ['label' => 'Birthdate', '_activeRuleName' => 'date_before']));
        self::assertNotNull($dateRule->validate('dob', '2026-05-10', ['2025-01-01'], ['label' => 'Birthdate', '_activeRuleName' => 'date_before']));
        self::assertNull($dateRule->validate('event', '2026-06-15', ['2026-01-01', '2026-12-31'], ['label' => 'Event', '_activeRuleName' => 'date_between']));
        self::assertNotNull($dateRule->validate('event', '2027-02-01', ['2026-01-01', '2026-12-31'], ['label' => 'Event', '_activeRuleName' => 'date_between']));

        // Automatic SchemaValidator option-whitelist enforcement + German localization
        $validator = new SchemaValidator();
        $result = $validator->validate(
            [
                ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
                $selectNode,
            ],
            ['name' => '', 'department' => 'hacked_option'],
            'de'
        );
        self::assertFalse($result->isValid());
        self::assertSame(['Name ist ein Pflichtfeld.'], $result->getErrors()['name']);
        self::assertSame(['Department enthält eine ungültige Auswahl.'], $result->getErrors()['department']);
    }
}
