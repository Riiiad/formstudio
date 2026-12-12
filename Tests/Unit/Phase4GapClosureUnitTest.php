<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Controller\Backend\FormModuleController;
use Rzt\Formstudio\Input\InputMetadataInterface;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;

final class Phase4GapClosureUnitTest extends TestCase
{
    private function input(string $type): InputMetadataInterface
    {
        return new class ($type) implements InputMetadataInterface {
            public function __construct(private readonly string $type) {}

            public function getType(): string
            {
                return $this->type;
            }

            public function getMetadata(): array
            {
                return ['type' => $this->type, 'title' => $this->type, 'category' => 'x', 'defaultNode' => []];
            }
        };
    }

    #[Test]
    public function customTypesMustMatchStrictPatternAndCannotShadowBuiltIns(): void
    {
        $sanitizer = new SchemaSanitizer([
            $this->input('rating-stars'),
            $this->input('Bad Type'),
            $this->input('x'),
            $this->input('<script>'),
            $this->input('text'),
        ]);

        self::assertTrue($sanitizer->isAllowedType('rating-stars'));
        self::assertFalse($sanitizer->isAllowedType('Bad Type'));
        self::assertFalse($sanitizer->isAllowedType('x'));
        self::assertFalse($sanitizer->isAllowedType('<script>'));
        self::assertSame(1, count(array_keys($sanitizer->getAllowedTypes(), 'text', true)));
        self::assertSame([], (new SchemaSanitizer())->findDisallowedConstructs([['$formkit' => 'text', 'name' => 'a']]));
        self::assertNotSame([], (new SchemaSanitizer())->findDisallowedConstructs([['$formkit' => 'rating-stars']]));
        self::assertSame([], $sanitizer->findDisallowedConstructs([['$formkit' => 'rating-stars']]));
    }

    #[Test]
    public function filterByAllowedTypesKeepsStructuralTypesAndHandlesThenBranches(): void
    {
        $sanitizer = new SchemaSanitizer();
        $nodes = [
            ['$formkit' => 'text', 'name' => 'a'],
            ['$formkit' => 'email', 'name' => 'b'],
            ['$formkit' => 'multi-step', 'children' => [
                ['$formkit' => 'step', 'name' => 's1', 'children' => [['$formkit' => 'tel', 'name' => 'c']]],
            ]],
            ['$formkit' => 'html', 'then' => ['$formkit' => 'email', 'name' => 'x'], 'name' => 'h'],
            ['$formkit' => 'submit'],
        ];

        self::assertSame($nodes, $sanitizer->filterByAllowedTypes($nodes, []));

        $filtered = $sanitizer->filterByAllowedTypes($nodes, ['text', 'html']);
        self::assertSame(['text', 'multi-step', 'html', 'submit'], array_column($filtered, '$formkit'));
        self::assertSame([], $filtered[1]['children'][0]['children']);
        self::assertArrayNotHasKey('then', $filtered[2]);
    }

    #[Test]
    public function allowedNodeTypesMergeIntersectsOrFallsBackToTheSetList(): void
    {
        self::assertSame([], FormModuleController::mergeAllowedNodeTypes([], []));
        self::assertSame(['text'], FormModuleController::mergeAllowedNodeTypes(['text'], []));
        self::assertSame(['email'], FormModuleController::mergeAllowedNodeTypes([], ['email']));
        self::assertSame(['email'], FormModuleController::mergeAllowedNodeTypes(['text', 'email'], ['email', 'tel']));
        self::assertSame([], FormModuleController::mergeAllowedNodeTypes(['text'], ['tel']));
    }

    #[Test]
    public function envelopeKeyIdAndRotationDetection(): void
    {
        $old = new PayloadCryptoService('secret-one-aaaaaaaaaaaaaaaa', 'old');
        $new = new PayloadCryptoService('secret-two-bbbbbbbbbbbbbbbb', 'new');
        $stored = $old->encrypt('{"a":1}');

        self::assertSame('old', $new->getEnvelopeKeyId($stored));
        self::assertTrue($new->needsReencryption($stored));
        self::assertFalse($old->needsReencryption($stored));
        self::assertFalse($new->needsReencryption('{"a":1}'));
        self::assertNull($new->getEnvelopeKeyId('{"a":1}'));
        self::assertSame('new', $new->getActiveKeyIdentifier());
    }
}
