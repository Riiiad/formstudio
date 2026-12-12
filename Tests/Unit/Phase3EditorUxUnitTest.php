<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Validation\FieldNameUniquenessChecker;

final class Phase3EditorUxUnitTest extends TestCase
{
    #[Test]
    public function uniqueNamesProduceNoDuplicates(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'a'],
            ['$formkit' => 'text', 'name' => 'b'],
            ['$formkit' => 'text'],
            ['$formkit' => 'text'],
        ];

        self::assertSame([], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }

    #[Test]
    public function duplicateTopLevelNamesAreReportedOnce(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'email'],
            ['$formkit' => 'email', 'name' => 'email'],
            ['$formkit' => 'text', 'name' => 'email'],
        ];

        self::assertSame(['email'], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }

    #[Test]
    public function groupsAndRepeatersOpenIndependentScopes(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'street'],
            ['$formkit' => 'group', 'name' => 'address', 'children' => [
                ['$formkit' => 'text', 'name' => 'street'],
                ['$formkit' => 'text', 'name' => 'city'],
            ]],
            ['$formkit' => 'repeater', 'name' => 'items', 'children' => [
                ['$formkit' => 'text', 'name' => 'street'],
            ]],
        ];

        self::assertSame([], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }

    #[Test]
    public function duplicatesInsideNestedScopeAreReportedWithScopePath(): void
    {
        $schema = [
            ['$formkit' => 'group', 'name' => 'address', 'children' => [
                ['$formkit' => 'text', 'name' => 'city'],
                ['$formkit' => 'text', 'name' => 'city'],
            ]],
        ];

        self::assertSame(['address.city'], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }

    #[Test]
    public function groupNameCollidesWithSiblingInParentScope(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'address'],
            ['$formkit' => 'group', 'name' => 'address', 'children' => []],
        ];

        self::assertSame(['address'], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }

    #[Test]
    public function plainContainersAndUnnamedGroupsShareTheParentScope(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'x'],
            ['$el' => 'div', 'children' => [
                ['$formkit' => 'text', 'name' => 'x'],
            ]],
            ['$formkit' => 'group', 'children' => [
                ['$formkit' => 'text', 'name' => 'x'],
            ]],
        ];

        self::assertSame(['x'], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }

    #[Test]
    public function presentationalNodesAreIgnored(): void
    {
        $schema = [
            ['$formkit' => 'html', 'name' => 'note'],
            ['$formkit' => 'html', 'name' => 'note'],
            ['$formkit' => 'submit', 'name' => 'go'],
            ['$formkit' => 'submit', 'name' => 'go'],
        ];

        self::assertSame([], (new FieldNameUniquenessChecker())->findDuplicates($schema));
    }
}
