<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Security\PayloadCryptoService;
use TYPO3\CMS\Core\Http\NormalizedParams;

final readonly class DatabaseFinisher implements FinisherInterface
{
    public function __construct(
        private FormRepository $formRepository,
        private ?PayloadCryptoService $payloadCryptoService = null,
    ) {}

    public function supports(string $type): bool
    {
        return $type === 'database';
    }

    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array {
        $formUid = isset($formRecord['uid']) ? (int)$formRecord['uid'] : 0;

        $configuredStoragePid = $this->resolveStoragePid($finisherConfig['storagePid'] ?? null);
        $submissionPageUid = isset($formRecord['_submissionPageUid']) ? (int)$formRecord['_submissionPageUid'] : 0;
        $formPid = isset($formRecord['pid']) ? (int)$formRecord['pid'] : 0;

        $pid = $configuredStoragePid > 0
            ? $configuredStoragePid
            : ($submissionPageUid > 0 ? $submissionPageUid : $formPid);

        $retentionDays = isset($finisherConfig['retentionDays']) ? (int)$finisherConfig['retentionDays'] : 30;

        $disableIpLog = !empty($finisherConfig['disableIpLog']);
        if ($disableIpLog) {
            $ipHash = '';
        } else {
            $normalizedParams = $request->getAttribute('normalizedParams');
            if ($normalizedParams instanceof NormalizedParams) {
                $remoteAddr = $normalizedParams->getRemoteAddress();
            } else {
                $serverParams = $request->getServerParams();
                $remoteAddr = isset($serverParams['REMOTE_ADDR']) && is_string($serverParams['REMOTE_ADDR'])
                    ? $serverParams['REMOTE_ADDR']
                    : '0.0.0.0';
            }

            $encryptionKey = $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? null;
            if (!is_string($encryptionKey) || $encryptionKey === '') {
                throw new \RuntimeException('TYPO3 encryptionKey must be configured for IP hashing.', 1793220001);
            }
            $ipHash = hash('sha256', $remoteAddr . ':' . $encryptionKey);
        }

        /** @var array<string, mixed> $sanitizedPayload */
        $sanitizedPayload = $this->sanitizePayload($payload);

        $encryptPayload = !empty($finisherConfig['encryptPayload']);
        $rawPayloadJson = null;
        if ($encryptPayload) {
            $crypto = $this->payloadCryptoService ?? new PayloadCryptoService();
            $rawPayloadJson = $crypto->encrypt(json_encode($sanitizedPayload, JSON_THROW_ON_ERROR));
        }

        $submissionUid = $this->formRepository->storeSubmission(
            $formUid,
            $pid,
            $sanitizedPayload,
            $ipHash,
            $retentionDays,
            $rawPayloadJson
        );

        return [
            'stored' => true,
            'submissionUid' => $submissionUid,
            'storagePid' => $pid,
            'retentionDays' => $retentionDays,
            'encrypted' => $encryptPayload,
        ];
    }

    private function resolveStoragePid(mixed $rawStoragePid): int
    {
        if (is_int($rawStoragePid)) {
            return max(0, $rawStoragePid);
        }

        if (!is_string($rawStoragePid)) {
            return 0;
        }

        $trimmed = trim($rawStoragePid);
        if ($trimmed === '') {
            return 0;
        }

        if (ctype_digit($trimmed)) {
            return (int)$trimmed;
        }

        if (preg_match('/t3:\/\/page\?uid=(\d+)/', $trimmed, $matches) === 1) {
            return (int)$matches[1];
        }

        return 0;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $sanitized = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizePayload($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = str_replace("\0", '', $value);
            } else {
                $sanitized[$key] = $value;
            }
        }
        return $sanitized;
    }
}
