<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Event;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * PSR-14 event dispatched before a FormKit schema is serialized for frontend rendering.
 *
 * Listeners can mutate the schema (e.g. inject dynamic DB select options or custom nodes),
 * adjust overrides, or populate initialValues (e.g. from FE user session, query params,
 * or page properties) without modifying or XCLASSing core FormKit classes.
 */
final class BeforeSchemaRenderEvent
{
    /**
     * @param array<string, mixed> $formRecord
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $initialValues
     */
    public function __construct(
        private readonly array $formRecord,
        private array $schema,
        private array $overrides,
        private array $initialValues,
        private readonly int $pageUid,
        private readonly int $contentElementUid,
        private readonly string $locale,
        private readonly ServerRequestInterface $request,
        private readonly ContentObjectRenderer $contentObjectRenderer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getFormRecord(): array
    {
        return $this->formRecord;
    }

    /**
     * @return array<int, mixed>
     */
    public function getSchema(): array
    {
        return $this->schema;
    }

    /**
     * @param array<int, mixed> $schema
     */
    public function setSchema(array $schema): void
    {
        $this->schema = $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOverrides(): array
    {
        return $this->overrides;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public function setOverrides(array $overrides): void
    {
        $this->overrides = $overrides;
    }

    /**
     * @return array<string, mixed>
     */
    public function getInitialValues(): array
    {
        return $this->initialValues;
    }

    /**
     * @param array<string, mixed> $initialValues
     */
    public function setInitialValues(array $initialValues): void
    {
        $this->initialValues = $initialValues;
    }

    public function setInitialValue(string $fieldName, mixed $value): void
    {
        $this->initialValues[$fieldName] = $value;
    }

    public function getPageUid(): int
    {
        return $this->pageUid;
    }

    public function getContentElementUid(): int
    {
        return $this->contentElementUid;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getContentObjectRenderer(): ContentObjectRenderer
    {
        return $this->contentObjectRenderer;
    }
}
