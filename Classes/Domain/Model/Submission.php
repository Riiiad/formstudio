<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Domain\Model;

use TYPO3\CMS\Extbase\DomainObject\AbstractEntity;

class Submission extends AbstractEntity
{
    protected int $form = 0;

    protected string $payloadJson = '{}';

    protected string $ipHash = '';

    protected int $retentionTtl = 0;

    public function getForm(): int
    {
        return $this->form;
    }

    public function setForm(int $form): void
    {
        $this->form = $form;
    }

    public function getPayloadJson(): string
    {
        return $this->payloadJson;
    }

    public function setPayloadJson(string $payloadJson): void
    {
        $this->payloadJson = $payloadJson;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDecodedPayload(): array
    {
        $decoded = json_decode($this->payloadJson, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function getIpHash(): string
    {
        return $this->ipHash;
    }

    public function setIpHash(string $ipHash): void
    {
        $this->ipHash = $ipHash;
    }

    public function getRetentionTtl(): int
    {
        return $this->retentionTtl;
    }

    public function setRetentionTtl(int $retentionTtl): void
    {
        $this->retentionTtl = $retentionTtl;
    }
}
