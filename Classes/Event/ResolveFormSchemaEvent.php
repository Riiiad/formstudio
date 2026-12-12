<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * PSR-14 event dispatched when resolving a FormKit schema for both frontend rendering
 * and server-side submission validation, ensuring dynamically injected fields or options
 * stay synchronized across render and submit lifecycles.
 */
final class ResolveFormSchemaEvent
{
    /**
     * @param array<string, mixed> $formRecord
     * @param array<int, mixed> $schema
     */
    public function __construct(
        private readonly array $formRecord,
        private array $schema,
        private readonly int $pageUid,
        private readonly int $contentElementUid,
        private readonly string $locale,
        private readonly ServerRequestInterface $request,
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
}
