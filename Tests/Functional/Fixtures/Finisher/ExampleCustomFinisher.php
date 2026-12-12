<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Fixtures\Finisher;

use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Finisher\FinisherInterface;
use Rzt\Formstudio\Finisher\FinisherMetadataInterface;

/**
 * Test fixture: a third-party finisher registered purely through dependency injection
 * (see Fixtures/Extensions/formstudio_test_finisher/Configuration/Services.yaml).
 */
final class ExampleCustomFinisher implements FinisherInterface, FinisherMetadataInterface
{
    public function supports(string $type): bool
    {
        return $type === 'example_custom';
    }

    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array {
        return [
            'custom' => true,
            'greeting' => 'Hello ' . (is_string($payload['name'] ?? null) ? $payload['name'] : 'nobody'),
            'option' => $finisherConfig['option'] ?? null,
        ];
    }

    public function getMetadata(): array
    {
        return [
            'type' => 'example_custom',
            'label' => 'Example custom finisher',
            'fields' => [
                ['name' => 'option', 'label' => 'Option', 'type' => 'text'],
            ],
        ];
    }
}
