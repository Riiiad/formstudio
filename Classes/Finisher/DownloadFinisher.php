<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SignedDownloadService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

/**
 * Delivers a gated file download (e.g. PDF checklist, whitepaper, datasheet)
 * in the post-submission confirmation banner. Supports TYPO3 FAL links
 * (`t3://file?uid=123`) as well as relative `/fileadmin/...` paths, and can be
 * paired with FinisherRunner's `condition` expression to serve different files
 * depending on user selections.
 */
final readonly class DownloadFinisher implements FinisherInterface
{
    public function __construct(
        private ?ResourceFactory $resourceFactory = null,
        private ?SchemaSanitizer $schemaSanitizer = null,
        private ?ValidationTranslator $validationTranslator = null,
        private ?SchemaTranslationService $translationService = null,
        private ?SignedDownloadService $signedDownloadService = null,
    ) {}

    public function supports(string $type): bool
    {
        return $type === 'download';
    }

    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array {
        $rawFileUrl = isset($finisherConfig['fileUrl']) && is_string($finisherConfig['fileUrl'])
            ? trim($finisherConfig['fileUrl'])
            : '';

        if ($rawFileUrl === '') {
            return ['ready' => false, 'reason' => 'Missing fileUrl'];
        }

        $forceSigned = !empty($finisherConfig['signed']) || !empty($finisherConfig['forceSigned']);
        $resolved = $this->resolveFileReference($rawFileUrl, $request, $forceSigned);
        if ($resolved === null) {
            return ['ready' => false, 'reason' => 'File reference could not be resolved or is not allowed'];
        }

        $formTitle = (string)($formRecord['title'] ?? 'FormKit');
        $pageTitle = isset($formRecord['_submissionPageTitle']) && is_string($formRecord['_submissionPageTitle'])
            ? $formRecord['_submissionPageTitle']
            : '';

        $siteLanguage = $request->getAttribute('language');
        $localeTarget = $siteLanguage instanceof SiteLanguage
            ? $siteLanguage
            : (isset($formRecord['_locale']) && is_string($formRecord['_locale']) && trim($formRecord['_locale']) !== ''
                ? trim($formRecord['_locale'])
                : 'en');
        $translator = $this->validationTranslator ?? new ValidationTranslator();

        $configuredFileName = isset($finisherConfig['fileName']) && is_string($finisherConfig['fileName'])
            ? trim($finisherConfig['fileName'])
            : '';
        $fileName = $configuredFileName !== '' ? $configuredFileName : $resolved['fileName'];

        $rawButtonLabel = isset($finisherConfig['buttonLabel']) && is_string($finisherConfig['buttonLabel'])
            ? trim($this->resolvePlaceholders($finisherConfig['buttonLabel'], $payload, $formTitle, $pageTitle))
            : '';
        $buttonLabel = $rawButtonLabel !== ''
            ? $rawButtonLabel
            : ($fileName !== ''
                ? $translator->resolve('ui.download_named', [$fileName], $localeTarget)
                : $translator->resolve('ui.download_file', [], $localeTarget));

        $sanitizer = $this->schemaSanitizer ?? new SchemaSanitizer();
        $translationService = $this->translationService ?? new SchemaTranslationService(
            resourceFactory: $this->resourceFactory,
            schemaSanitizer: $sanitizer,
        );
        $rawMessageHtml = '';
        if (isset($finisherConfig['messageHtml']) && is_string($finisherConfig['messageHtml'])) {
            $withPlaceholders = $this->resolvePlaceholders($finisherConfig['messageHtml'], $payload, $formTitle, $pageTitle, true);
            $withLinks = $translationService->resolveTypoLinksInHtml($withPlaceholders, $request);
            $rawMessageHtml = trim($sanitizer->sanitizeBlockHtml($withLinks));
        }

        $autoDownload = !empty($finisherConfig['autoDownload']);

        $result = [
            'ready' => true,
            'download' => [
                'url' => $resolved['url'],
                'fileName' => $fileName,
                'buttonLabel' => $buttonLabel,
                'autoDownload' => $autoDownload,
            ],
        ];

        if ($rawMessageHtml !== '') {
            $result['thankYouHtml'] = $rawMessageHtml;
        }

        return $result;
    }

    /**
     * Resolves `t3://file?uid=123`, `sys_file_123`, `file:123`, or a safe relative
     * path (e.g. `/fileadmin/checklists/dry-food.pdf`) into a public or signed URL + filename.
     *
     * @return array{url: string, fileName: string}|null
     */
    private function resolveFileReference(string $raw, ServerRequestInterface $request, bool $forceSigned = false): ?array
    {
        // Reject control characters and backslashes early
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $raw) === 1) {
            return null;
        }

        $fileUid = $this->extractFileUid($raw);
        if ($fileUid !== null) {
            if ($this->resourceFactory === null) {
                return null;
            }
            try {
                $file = $this->resourceFactory->getFileObject($fileUid);
                if (!$file->exists()) {
                    return null;
                }
                if (!$file->getStorage()->isPublic() || $forceSigned) {
                    if ($this->signedDownloadService === null) {
                        return null;
                    }
                    $endpointBase = $this->resolveEndpointBase($request);
                    return [
                        'url' => $this->signedDownloadService->createSignedDownloadUrl($fileUid, $endpointBase),
                        'fileName' => $file->getName(),
                    ];
                }
                $publicUrl = $file->getPublicUrl();
                if (!is_string($publicUrl) || trim($publicUrl) === '') {
                    return null;
                }
                $url = str_starts_with($publicUrl, '/') || str_starts_with($publicUrl, 'http://') || str_starts_with($publicUrl, 'https://')
                    ? $publicUrl
                    : '/' . ltrim($publicUrl, '/');
                return [
                    'url' => $url,
                    'fileName' => $file->getName(),
                ];
            } catch (\Throwable) {
                return null;
            }
        }

        // Reject unsafe schemes, protocol-relative URLs, or path traversal
        $lower = strtolower($raw);
        if (
            str_starts_with($lower, 'javascript:')
            || str_starts_with($lower, 'data:')
            || str_starts_with($lower, 'vbscript:')
            || str_starts_with($raw, '//')
            || str_contains($raw, '..')
        ) {
            return null;
        }

        // Allow safe site-relative /fileadmin/ paths only
        if (str_starts_with($raw, '/fileadmin/')) {
            $pathOnly = parse_url($raw, PHP_URL_PATH);
            if (!is_string($pathOnly) || !str_starts_with($pathOnly, '/fileadmin/') || $pathOnly === '/fileadmin/') {
                return null;
            }
            $baseName = basename($pathOnly);
            return [
                'url' => $raw,
                'fileName' => $baseName,
            ];
        }

        // Allow explicit https:// URLs only
        if (str_starts_with($lower, 'https://') && filter_var($raw, FILTER_VALIDATE_URL) !== false) {
            $pathOnly = parse_url($raw, PHP_URL_PATH);
            $baseName = is_string($pathOnly) ? basename($pathOnly) : '';
            return [
                'url' => $raw,
                'fileName' => $baseName,
            ];
        }

        return null;
    }

    private function resolveEndpointBase(ServerRequestInterface $request): string
    {
        $language = $request->getAttribute('language');
        if ($language instanceof SiteLanguage) {
            $basePath = rtrim($language->getBase()->getPath(), '/');
            if ($basePath !== '' && str_starts_with($basePath, '/')) {
                return $basePath;
            }
        }
        return '';
    }

    private function extractFileUid(string $raw): ?int
    {
        if (preg_match('/^t3:\/\/file\?uid=(\d+)/i', $raw, $matches) === 1) {
            $uid = (int)$matches[1];
            return $uid > 0 ? $uid : null;
        }
        if (preg_match('/^(?:sys_file_|file:)(\d+)$/i', $raw, $matches) === 1) {
            $uid = (int)$matches[1];
            return $uid > 0 ? $uid : null;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolvePlaceholders(
        string $template,
        array $payload,
        string $formTitle,
        string $pageTitle,
        bool $escapeHtml = false,
    ): string {
        $encode = static fn(string $value): string => $escapeHtml
            ? htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : $value;

        $resolved = str_replace(
            ['{form_title}', '{page_title}'],
            [$encode($formTitle), $encode($pageTitle)],
            $template
        );

        return preg_replace_callback(
            '/\{([a-zA-Z0-9_.\-]+)\}/',
            static function (array $matches) use ($payload, $encode): string {
                $path = $matches[1];
                $value = self::resolvePayloadPath($payload, $path);
                if (is_scalar($value)) {
                    return $encode(trim((string)$value));
                }
                return $matches[0];
            },
            $resolved
        ) ?? $resolved;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolvePayloadPath(array $payload, string $path): mixed
    {
        if (array_key_exists($path, $payload)) {
            return $payload[$path];
        }

        $current = $payload;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }
}
