<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\LogManager;

final readonly class WebhookFinisher implements FinisherInterface
{
    private const DEFAULT_TIMEOUT = 10;
    private const DEFAULT_MAX_RETRIES = 2;

    /**
     * @param (\Closure(string): list<string>)|null $dnsResolver
     */
    public function __construct(
        private RequestFactory $requestFactory,
        private ?LogManager $logManager = null,
        private ?\Closure $dnsResolver = null,
        private bool $allowHttp = false,
        private ?FormstudioSettingsService $settingsService = null,
        private ?LoggerInterface $logger = null,
    ) {}

    public function supports(string $type): bool
    {
        return $type === 'webhook';
    }

    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array {
        $endpoint = isset($finisherConfig['url']) && is_string($finisherConfig['url'])
            ? trim($finisherConfig['url'])
            : '';

        if ($endpoint === '' || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            $this->getLogger()?->warning('Webhook finisher skipped due to invalid URL', [
                'formUid' => $formRecord['uid'] ?? 0,
            ]);
            return ['dispatched' => false, 'reason' => 'Invalid webhook URL'];
        }

        $securityConfig = $this->settingsService?->getSecurityConfig($request) ?? [];
        $allowHttp = $this->allowHttp || !($securityConfig['webhookRequireHttps'] ?? true);
        $allowedHosts = $this->normalizeAllowedHosts($securityConfig['webhookAllowedHosts'] ?? null);

        $urlError = $this->validateEndpointUrl($endpoint, $allowHttp, $allowedHosts);
        if ($urlError !== null) {
            $this->getLogger()?->warning('Webhook endpoint blocked by security policy', [
                'url' => $endpoint,
                'reason' => $urlError,
                'formUid' => $formRecord['uid'] ?? 0,
            ]);
            return ['dispatched' => false, 'reason' => $urlError];
        }

        $timeout = isset($finisherConfig['timeout']) && is_numeric($finisherConfig['timeout'])
            ? max(1, min(30, (int)$finisherConfig['timeout']))
            : self::DEFAULT_TIMEOUT;

        $maxRetries = isset($finisherConfig['maxRetries']) && is_numeric($finisherConfig['maxRetries'])
            ? max(0, min(5, (int)$finisherConfig['maxRetries']))
            : self::DEFAULT_MAX_RETRIES;

        $cleanPayload = $this->stripInternalKeys($payload);

        $body = json_encode([
            'formIdentifier' => $formRecord['identifier'] ?? '',
            'formUid' => $formRecord['uid'] ?? 0,
            'timestamp' => time(),
            'data' => $cleanPayload,
        ], JSON_THROW_ON_ERROR);

        $headers = $this->parseCustomHeaders($finisherConfig['customHeaders'] ?? null);
        $headers['Content-Type'] = 'application/json';
        $headers['User-Agent'] = 'TYPO3-FormKit-Webhook/1.1';

        if (isset($finisherConfig['secret']) && is_string($finisherConfig['secret']) && $finisherConfig['secret'] !== '') {
            $headers['X-FormKit-Signature'] = hash_hmac('sha256', $body, $finisherConfig['secret']);
        }

        $attempts = 0;
        $lastError = '';
        $lastStatusCode = 0;

        while ($attempts <= $maxRetries) {
            $attempts++;
            try {
                $response = $this->requestFactory->request($endpoint, 'POST', [
                    'headers' => $headers,
                    'body' => $body,
                    'timeout' => $timeout,
                    'allow_redirects' => false,
                    // Inspect status codes ourselves: only 429/5xx are retried, 4xx are final
                    'http_errors' => false,
                ]);

                $statusCode = $response->getStatusCode();
                $lastStatusCode = $statusCode;

                // Retry only on transient 429 or 5xx server errors
                if ($statusCode < 500 && $statusCode !== 429) {
                    return [
                        'dispatched' => true,
                        'statusCode' => $statusCode,
                        'attempts' => $attempts,
                    ];
                }

                $lastError = sprintf('HTTP %d from webhook endpoint', $statusCode);
                $this->getLogger()?->warning('Webhook endpoint returned transient error', [
                    'url' => $endpoint,
                    'statusCode' => $statusCode,
                    'attempt' => $attempts,
                ]);
            } catch (\Throwable $e) {
                $this->getLogger()?->error('Webhook delivery failed', [
                    'url' => $endpoint,
                    'attempt' => $attempts,
                    'exception' => $e,
                ]);
                $lastError = 'Webhook delivery failed';
            }
        }

        return [
            'dispatched' => false,
            'statusCode' => $lastStatusCode,
            'attempts' => $attempts,
            'reason' => $lastError !== '' ? $lastError : 'Webhook delivery failed',
        ];
    }

    /**
     * @param list<string> $allowedHosts
     */
    private function validateEndpointUrl(string $url, bool $allowHttp = false, array $allowedHosts = []): ?string
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
            return 'Invalid webhook URL';
        }

        $scheme = strtolower((string)$parsed['scheme']);
        $allowedSchemes = $allowHttp ? ['https', 'http'] : ['https'];
        if (!in_array($scheme, $allowedSchemes, true)) {
            return 'Webhook URL scheme is not allowed';
        }

        $host = strtolower(trim((string)$parsed['host']));
        $host = rtrim($host, '.');
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if (
            $host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || $host === '::1'
        ) {
            return 'Webhook target host is not allowed';
        }

        if ($allowedHosts !== [] && !$this->isHostInAllowlist($host, $allowedHosts)) {
            return 'Webhook target host is not in allowlist';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicIp($host) ? null : 'Webhook target IP is not allowed';
        }

        $resolvedIps = $this->resolveHostIps($host);
        if ($resolvedIps === []) {
            return 'Webhook target host could not be resolved';
        }

        foreach ($resolvedIps as $ip) {
            if (!$this->isPublicIp($ip)) {
                return 'Webhook target host resolves to a restricted IP';
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        $ips = [];
        if ($this->dnsResolver !== null) {
            $resolved = ($this->dnsResolver)($host);
            if (is_array($resolved)) {
                foreach ($resolved as $ip) {
                    if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        $ips[] = $ip;
                    }
                }
            }
            return array_values(array_unique($ips));
        }

        $v4Records = @gethostbynamel($host);
        if (is_array($v4Records)) {
            foreach ($v4Records as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        $dnsRecords = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($dnsRecords)) {
            foreach ($dnsRecords as $record) {
                foreach (['ip', 'ipv6'] as $field) {
                    if (isset($record[$field]) && is_string($record[$field]) && filter_var($record[$field], FILTER_VALIDATE_IP) !== false) {
                        $ips[] = $record[$field];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Also block RFC 6598 CGNAT (100.64.0.0/10) and IPv4-mapped IPv6 addresses pointing to private/reserved IPv4
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
                return false;
            }
            // Multicast 224.0.0.0/4 is not a valid unicast webhook target
            if ($long !== false && ($long & 0xF0000000) === 0xE0000000) {
                return false;
            }
            return true;
        }

        $packed = @inet_pton($ip);
        // IPv6 multicast ff00::/8
        if (is_string($packed) && strlen($packed) === 16 && $packed[0] === "\xff") {
            return false;
        }
        if (is_string($packed) && strlen($packed) === 16 && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
            $mappedV4 = @inet_ntop(substr($packed, 12));
            return is_string($mappedV4) && $this->isPublicIp($mappedV4);
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    private function stripInternalKeys(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->stripInternalKeys($value) : $value;
        }
        return $clean;
    }

    /**
     * @return array<string, string>
     */
    private function parseCustomHeaders(mixed $rawHeaders): array
    {
        if (is_string($rawHeaders) && trim($rawHeaders) !== '') {
            $decoded = json_decode($rawHeaders, true);
            $rawHeaders = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($rawHeaders)) {
            return [];
        }

        $sanitized = [];
        foreach ($rawHeaders as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                continue;
            }
            $cleanName = trim(str_replace(["\r", "\n"], '', $name));
            $cleanValue = trim(str_replace(["\r", "\n"], '', (string)$value));
            if ($cleanName !== '' && $cleanValue !== '') {
                $sanitized[$cleanName] = $cleanValue;
            }
        }

        return $sanitized;
    }

    /**
     * @return list<string>
     */
    private function normalizeAllowedHosts(mixed $rawAllowedHosts): array
    {
        $items = [];
        if (is_array($rawAllowedHosts)) {
            $items = $rawAllowedHosts;
        } elseif (is_string($rawAllowedHosts) && trim($rawAllowedHosts) !== '') {
            $items = explode(',', $rawAllowedHosts);
        }

        $normalized = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }
            $host = strtolower(trim($item));
            $host = rtrim($host, '.');
            if (str_starts_with($host, '*.')) {
                $host = substr($host, 2);
            }
            if ($host !== '') {
                $normalized[] = $host;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param list<string> $allowedHosts
     */
    private function isHostInAllowlist(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }

    private function getLogger(): ?LoggerInterface
    {
        return $this->logger ?? $this->logManager?->getLogger(__CLASS__);
    }
}
