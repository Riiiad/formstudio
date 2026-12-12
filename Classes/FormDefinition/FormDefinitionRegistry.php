<?php

declare(strict_types=1);

namespace Rzt\Formstudio\FormDefinition;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class FormDefinitionRegistry
{
    /**
     * @var list<FormDefinitionProviderInterface>
     */
    private array $providers;

    /**
     * @param iterable<FormDefinitionProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator('formstudio.definition_provider')]
        iterable $providers = [],
    ) {
        $this->providers = iterator_to_array($providers, false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(): array
    {
        $records = [];
        foreach ($this->getOrderedProviders(null) as $provider) {
            foreach ($provider->findAll() as $record) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUid(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }

        foreach ($this->providers as $provider) {
            $record = $provider->findByUid($uid);
            if ($record !== null) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdentifier(string $identifier, ?string $preferredSource = null): ?array
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        foreach ($this->getOrderedProviders($preferredSource) as $provider) {
            $record = $provider->findByIdentifier($trimmed);
            if ($record !== null) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return list<FormDefinitionProviderInterface>
     */
    private function getOrderedProviders(?string $preferredSource): array
    {
        $targetSource = $preferredSource === 'file' ? 'file' : 'database';
        $preferred = [];
        $others = [];

        foreach ($this->providers as $provider) {
            if ($provider->getSource() === $targetSource) {
                $preferred[] = $provider;
            } else {
                $others[] = $provider;
            }
        }

        return [...$preferred, ...$others];
    }
}
