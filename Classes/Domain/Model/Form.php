<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Domain\Model;

use TYPO3\CMS\Extbase\DomainObject\AbstractEntity;

class Form extends AbstractEntity
{
    protected string $title = '';

    protected string $identifier = '';

    protected string $schemaJson = '[]';

    protected string $finishersJson = '[]';

    protected string $stylingJson = '{}';

    protected string $translationOverlayJson = '{}';

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function setIdentifier(string $identifier): void
    {
        $this->identifier = $identifier;
    }

    public function getSchemaJson(): string
    {
        return $this->schemaJson;
    }

    public function setSchemaJson(string $schemaJson): void
    {
        $this->schemaJson = $schemaJson;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDecodedSchema(): array
    {
        $decoded = json_decode($this->schemaJson, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function getFinishersJson(): string
    {
        return $this->finishersJson;
    }

    public function setFinishersJson(string $finishersJson): void
    {
        $this->finishersJson = $finishersJson;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDecodedFinishers(): array
    {
        $decoded = json_decode($this->finishersJson, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function getStylingJson(): string
    {
        return $this->stylingJson;
    }

    public function setStylingJson(string $stylingJson): void
    {
        $this->stylingJson = $stylingJson;
    }

    public function getTranslationOverlayJson(): string
    {
        return $this->translationOverlayJson;
    }

    public function setTranslationOverlayJson(string $translationOverlayJson): void
    {
        $this->translationOverlayJson = $translationOverlayJson;
    }
}
