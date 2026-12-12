<?php

declare(strict_types=1);

namespace Rzt\Formstudio\FormDefinition;

interface FormDefinitionProviderInterface
{
    public function getSource(): string;

    public function isReadOnly(): bool;

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findByUid(int $uid): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdentifier(string $identifier): ?array;
}
