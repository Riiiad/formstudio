<?php

declare(strict_types=1);

namespace Rzt\Formstudio\FormDefinition;

use Rzt\Formstudio\Domain\Repository\FormRepository;

final readonly class DatabaseFormProvider implements FormDefinitionProviderInterface
{
    public function __construct(
        private FormRepository $formRepository,
    ) {}

    public function getSource(): string
    {
        return 'database';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(): array
    {
        $rows = $this->formRepository->findAllForBackend();
        $records = [];
        foreach ($rows as $row) {
            $records[] = $this->enrichRecord($row);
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

        $row = $this->formRepository->findByUidForBackend($uid);
        if ($row === null) {
            return null;
        }

        return $this->enrichRecord($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdentifier(string $identifier): ?array
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        $row = $this->formRepository->findByIdentifier($trimmed);
        if ($row === null) {
            return null;
        }

        return $this->enrichRecord($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enrichRecord(array $row): array
    {
        $row['source'] = 'database';
        $row['readOnly'] = false;
        $row['sourceFile'] = '';
        $row['hidden'] = !empty($row['hidden']);

        return $row;
    }
}
