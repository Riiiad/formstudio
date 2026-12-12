<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Service;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final readonly class FileUploadService
{
    public const DEFAULT_MAX_SIZE_BYTES = 10485760; // 10 MiB
    public const MAX_FILES_PER_FIELD = 10;

    private const DEFAULT_ALLOWED_MIMES = UploadMimePolicy::DEFAULT_ALLOWED_MIMES;

    private const DENIED_MIMES = UploadMimePolicy::DENIED_MIMES;

    private const DENIED_EXTENSIONS = [
        'php',
        'phtml',
        'phar',
        'htaccess',
        'htpasswd',
        'svg',
        'svgz',
        'html',
        'htm',
        'xhtml',
        'js',
        'mjs',
        'sh',
        'bash',
        'exe',
        'bat',
        'cmd',
        'com',
        'jsp',
        'asp',
        'aspx',
    ];

    public function __construct(
        private ?StorageRepository $storageRepository = null,
        private ?FormstudioSettingsService $settingsService = null,
        private ?LoggerInterface $logger = null,
        private ?LogManager $logManager = null,
    ) {}

    /**
     * Phase 1 (Zero-Trust): Validates uploaded files using binary finfo MIME inspection and max size,
     * stages them in temp files, and injects verified metadata into $payload prior to SchemaValidator.
     *
     * @param array<int, mixed> $schemaNodes
     * @param array<string, mixed> $payload
     * @param array<array-key, mixed> $uploadedFiles
     * @return array{
     *     payload: array<string, mixed>,
     *     staged: list<array{fieldPath: string, name: string, mime: string, size: int, tmpPath: string}>,
     *     errors: array<string, list<string>>
     * }
     */
    public function prepareUploadedFiles(
        array $schemaNodes,
        array $payload,
        array $uploadedFiles,
        SiteLanguage|string $locale = 'en',
        ?ServerRequestInterface $request = null,
    ): array {
        $uploadConfig = $this->resolveUploadConfig($request);
        $maxFilesPerField = $uploadConfig['maxFilesPerField'];

        $fileFieldSpecs = [];
        $this->collectFileFieldSpecs(
            $schemaNodes,
            '',
            $fileFieldSpecs,
            $uploadConfig['allowedMimes'],
            $uploadConfig['maxSizeBytes']
        );

        // Zero-Trust: strip any client-supplied payload entries on file fields before staging real uploads
        $payload = $this->stripClientFilePayload($fileFieldSpecs, $payload);

        $flatUploads = $this->flattenUploadedFiles($uploadedFiles);
        $staged = [];
        $errors = [];

        foreach ($flatUploads as $fieldPath => $filesForField) {
            if (!isset($fileFieldSpecs[$fieldPath])) {
                continue;
            }

            $spec = $fileFieldSpecs[$fieldPath];
            if (count($filesForField) > $maxFilesPerField) {
                $this->getLogger()?->warning('File upload rejected: exceeded max files per field', [
                    'field' => $fieldPath,
                    'count' => count($filesForField),
                    'limit' => $maxFilesPerField,
                ]);
                $errors[$fieldPath][] = ValidationTranslator::translate(
                    'file_too_many',
                    [$spec['label'], $maxFilesPerField],
                    $locale
                );
                continue;
            }

            if ($spec['allowedMimes'] === []) {
                // Site ceiling and field rule do not overlap: nothing can be uploaded to this field.
                $this->getLogger()?->warning('File upload rejected: field MIME rule and site allowedMimes have an empty intersection', [
                    'field' => $fieldPath,
                    'siteAllowedMimes' => $uploadConfig['allowedMimes'],
                ]);
                $hasRealUpload = false;
                foreach ($filesForField as $candidate) {
                    if ($candidate->getError() !== UPLOAD_ERR_NO_FILE) {
                        $hasRealUpload = true;
                        break;
                    }
                }
                if ($hasRealUpload) {
                    $errors[$fieldPath][] = ValidationTranslator::translate('file_mime_none_allowed', [$spec['label']], $locale);
                }
                continue;
            }

            $validatedDescriptors = [];

            foreach ($filesForField as $uploadedFile) {
                $errorCode = $uploadedFile->getError();
                if ($errorCode === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($errorCode !== UPLOAD_ERR_OK) {
                    $this->getLogger()?->warning('File upload rejected: PHP upload error', [
                        'field' => $fieldPath,
                        'errorCode' => $errorCode,
                    ]);
                    $errors[$fieldPath][] = ValidationTranslator::translate(
                        'file_upload_error',
                        [$spec['label'], $errorCode],
                        $locale
                    );
                    continue;
                }

                $reportedSize = $uploadedFile->getSize();
                if ($reportedSize !== null && $reportedSize > $spec['maxSize']) {
                    $this->getLogger()?->warning('File upload rejected: reported size exceeds limit', [
                        'field' => $fieldPath,
                        'reportedSize' => $reportedSize,
                        'maxSize' => $spec['maxSize'],
                    ]);
                    $errors[$fieldPath][] = ValidationTranslator::translate(
                        'file_size',
                        [$spec['label'], $this->formatBytes($spec['maxSize'])],
                        $locale
                    );
                    continue;
                }

                $tmpPath = tempnam(sys_get_temp_dir(), 'tx_formstudio_up_');
                if ($tmpPath === false) {
                    $errors[$fieldPath][] = ValidationTranslator::translate('file_stage_error', [$spec['label']], $locale);
                    continue;
                }

                $handle = @fopen($tmpPath, 'wb');
                if ($handle === false) {
                    @unlink($tmpPath);
                    $errors[$fieldPath][] = ValidationTranslator::translate('file_stage_error', [$spec['label']], $locale);
                    continue;
                }

                $totalRead = 0;
                $sizeExceeded = false;
                $writeFailed = false;
                try {
                    $stream = $uploadedFile->getStream();
                    if ($stream->isSeekable()) {
                        $stream->rewind();
                    }
                    while (!$stream->eof()) {
                        $chunk = $stream->read(65536);
                        if ($chunk === '') {
                            break;
                        }
                        $totalRead += strlen($chunk);
                        if ($totalRead > $spec['maxSize']) {
                            $sizeExceeded = true;
                            break;
                        }
                        if (fwrite($handle, $chunk) === false) {
                            $writeFailed = true;
                            break;
                        }
                    }
                } catch (\Throwable) {
                    fclose($handle);
                    @unlink($tmpPath);
                    $errors[$fieldPath][] = ValidationTranslator::translate('file_stream_error', [$spec['label']], $locale);
                    continue;
                }
                fclose($handle);

                if ($writeFailed) {
                    @unlink($tmpPath);
                    $errors[$fieldPath][] = ValidationTranslator::translate('file_stream_error', [$spec['label']], $locale);
                    continue;
                }

                $actualSize = (int)(filesize($tmpPath) ?: 0);
                if ($sizeExceeded || $actualSize > $spec['maxSize']) {
                    @unlink($tmpPath);
                    $this->getLogger()?->warning('File upload rejected: actual stream size exceeds limit', [
                        'field' => $fieldPath,
                        'actualSize' => $actualSize,
                        'maxSize' => $spec['maxSize'],
                    ]);
                    $errors[$fieldPath][] = ValidationTranslator::translate(
                        'file_size',
                        [$spec['label'], $this->formatBytes($spec['maxSize'])],
                        $locale
                    );
                    continue;
                }

                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $detectedMime = $finfo->file($tmpPath);
                $mimeStr = is_string($detectedMime) ? trim($detectedMime) : '';

                if ($mimeStr === '' || in_array($mimeStr, self::DENIED_MIMES, true) || !in_array($mimeStr, $spec['allowedMimes'], true)) {
                    @unlink($tmpPath);
                    $this->getLogger()?->warning('File upload rejected: disallowed MIME type detected', [
                        'field' => $fieldPath,
                        'detectedMime' => $mimeStr,
                    ]);
                    $errors[$fieldPath][] = ValidationTranslator::translate(
                        'file_mime_detected',
                        [
                            $spec['label'],
                            $mimeStr !== '' ? $mimeStr : 'unknown',
                            implode(', ', $spec['allowedMimes']),
                        ],
                        $locale
                    );
                    continue;
                }

                $safeName = $this->sanitizeFilename((string)($uploadedFile->getClientFilename() ?? 'upload.bin'));
                $extension = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
                if (
                    in_array($extension, self::DENIED_EXTENSIONS, true)
                    || in_array(strtolower($safeName), ['htaccess', 'htpasswd'], true)
                ) {
                    @unlink($tmpPath);
                    $this->getLogger()?->warning('File upload rejected: disallowed file extension', [
                        'field' => $fieldPath,
                        'extension' => $extension,
                    ]);
                    $errors[$fieldPath][] = ValidationTranslator::translate('file_extension', [$spec['label']], $locale);
                    continue;
                }

                $staged[] = [
                    'fieldPath' => $fieldPath,
                    'name' => $safeName,
                    'mime' => $mimeStr,
                    'size' => $actualSize,
                    'tmpPath' => $tmpPath,
                ];

                $validatedDescriptors[] = [
                    'name' => $safeName,
                    'mime' => $mimeStr,
                    'size' => $actualSize,
                    'tmp_name' => $tmpPath,
                    '_staged' => true,
                ];
            }

            if ($validatedDescriptors !== []) {
                $this->setNestedPayloadValue($payload, $fieldPath, $validatedDescriptors);
            }
        }

        return [
            'payload' => $payload,
            'staged' => $staged,
            'errors' => $errors,
        ];
    }

    /**
     * Removes any staged temporary files if overall validation fails (zero orphan files).
     *
     * @param list<array{fieldPath: string, name: string, mime: string, size: int, tmpPath: string}> $staged
     */
    public function cleanupStagedFiles(array $staged): void
    {
        foreach ($staged as $item) {
            if (is_file($item['tmpPath'])) {
                @unlink($item['tmpPath']);
            }
        }
    }

    /**
     * Phase 2 (Post-Validation): Persists staged files into TYPO3 FAL (user_upload/formkit/<form>/)
     * and replaces temporary payload descriptors with clean FAL metadata.
     *
     * @param list<array{fieldPath: string, name: string, mime: string, size: int, tmpPath: string}> $staged
     * @param array<string, mixed> $payload
     * @return array{
     *     payload: array<string, mixed>,
     *     storedFiles: list<array{
     *         field: string,
     *         name: string,
     *         mime: string,
     *         size: int,
     *         localPath: string,
     *         fileUid: int,
     *         storageUid: int,
     *         identifier: string,
     *         publicUrl: string
     *     }>
     * }
     */
    public function persistStagedFiles(
        array $staged,
        array $payload,
        string $formIdentifier,
        ?ServerRequestInterface $request = null,
    ): array {
        if ($staged === []) {
            return [
                'payload' => $payload,
                'storedFiles' => [],
            ];
        }

        $safeFormSlug = preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($formIdentifier));
        $safeFormSlug = trim(is_string($safeFormSlug) && $safeFormSlug !== '' ? $safeFormSlug : 'default', '-');
        if ($safeFormSlug === '') {
            $safeFormSlug = 'default';
        }

        $uploadConfig = $this->resolveUploadConfig($request);
        $storage = $this->resolveStorage($uploadConfig['storageUid']);
        $folderSegments = array_merge($this->parseFolderSegments($uploadConfig['folderPath']), [$safeFormSlug]);
        $targetFolder = $storage !== null ? $this->ensureFalFolder($storage, $folderSegments) : null;
        if ($storage !== null && $targetFolder === null) {
            $this->getLogger()?->warning('Could not create target FAL upload folder; falling back to local transient directory', [
                'storageUid' => $storage->getUid(),
                'folderPath' => implode('/', $folderSegments),
            ]);
        }

        $storedFiles = [];
        $groupedMetadata = [];

        foreach ($staged as $item) {
            if (!is_file($item['tmpPath'])) {
                continue;
            }

            if ($storage !== null && $targetFolder !== null) {
                $falFile = $storage->addFile(
                    $item['tmpPath'],
                    $targetFolder,
                    $item['name'],
                    DuplicationBehavior::RENAME,
                    true
                );

                $publicUrl = '';
                if ($storage->isPublic()) {
                    try {
                        $publicUrl = (string)($falFile->getPublicUrl() ?? '');
                    } catch (\Throwable) {
                        $publicUrl = '';
                    }
                }

                $meta = [
                    'field' => $item['fieldPath'],
                    'name' => $falFile->getName(),
                    'mime' => $item['mime'],
                    'size' => $falFile->getSize(),
                    'localPath' => $falFile->getForLocalProcessing(false),
                    'fileUid' => $falFile->getUid(),
                    'storageUid' => $storage->getUid(),
                    'identifier' => $falFile->getIdentifier(),
                    'publicUrl' => $publicUrl,
                ];
            } else {
                $fallbackDir = $this->resolveFallbackDirectory($safeFormSlug);
                $destPath = $fallbackDir . '/' . uniqid('fk_', true) . '_' . $item['name'];
                @rename($item['tmpPath'], $destPath);
                if (!is_file($destPath)) {
                    @copy($item['tmpPath'], $destPath);
                    @unlink($item['tmpPath']);
                }

                $meta = [
                    'field' => $item['fieldPath'],
                    'name' => $item['name'],
                    'mime' => $item['mime'],
                    'size' => $item['size'],
                    'localPath' => $destPath,
                    'fileUid' => 0,
                    'storageUid' => 0,
                    'identifier' => 'formkit/' . $safeFormSlug . '/' . basename($destPath),
                    'publicUrl' => '',
                ];
            }

            $storedFiles[] = $meta;
            $groupedMetadata[$item['fieldPath']][] = [
                'name' => $meta['name'],
                'mime' => $meta['mime'],
                'size' => $meta['size'],
                'fileUid' => $meta['fileUid'],
                'storageUid' => $meta['storageUid'],
                'identifier' => $meta['identifier'],
                'publicUrl' => $meta['publicUrl'],
            ];
        }

        foreach ($groupedMetadata as $fieldPath => $entries) {
            $this->setNestedPayloadValue($payload, $fieldPath, $entries);
        }

        return [
            'payload' => $payload,
            'storedFiles' => $storedFiles,
        ];
    }

    private function resolveStorage(int $storageUid): ?ResourceStorage
    {
        if ($this->storageRepository === null) {
            return null;
        }

        try {
            if ($storageUid > 0) {
                $storage = $this->storageRepository->findByUid($storageUid);
                if ($storage !== null && $storage->isOnline()) {
                    return $storage;
                }
                $this->getLogger()?->warning('Configured FAL upload storage is unavailable or offline; falling back to local transient directory', [
                    'storageUid' => $storageUid,
                ]);
                return null;
            }

            $storage = $this->storageRepository->getDefaultStorage();
            if ($storage !== null && $storage->isOnline()) {
                return $storage;
            }
            $this->getLogger()?->warning('Default FAL upload storage is unavailable or offline; falling back to local transient directory');
        } catch (\Throwable $e) {
            $this->getLogger()?->warning('Failed to resolve FAL upload storage; falling back to local transient directory', [
                'storageUid' => $storageUid,
                'exception' => $e,
            ]);
            return null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseFolderSegments(string $folderPath): array
    {
        $normalized = str_replace('\\', '/', trim($folderPath));
        $segments = [];
        foreach (explode('/', $normalized) as $part) {
            $segment = trim($part);
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }
            $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $segment);
            if (is_string($safe) && $safe !== '' && $safe !== '.' && $safe !== '..') {
                $segments[] = $safe;
            }
        }
        return $segments !== [] ? $segments : ['user_upload', 'formstudio'];
    }

    /**
     * @return array{storageUid: int, folderPath: string, maxSizeBytes: int, maxFilesPerField: int, allowedMimes: list<string>}
     */
    private function resolveUploadConfig(?ServerRequestInterface $request): array
    {
        $defaults = [
            'storageUid' => 0,
            'folderPath' => 'user_upload/formkit',
            'maxSizeBytes' => self::DEFAULT_MAX_SIZE_BYTES,
            'maxFilesPerField' => self::MAX_FILES_PER_FIELD,
            'allowedMimes' => self::DEFAULT_ALLOWED_MIMES,
        ];

        if ($this->settingsService === null) {
            return $defaults;
        }

        $config = $this->settingsService->getUploadConfig($request);

        $storageUid = max(0, $config['storageUid']);
        $folderPath = trim($config['folderPath']) !== ''
            ? trim($config['folderPath'])
            : 'user_upload/formkit';
        $maxSizeBytes = $config['maxSizeBytes'] > 0
            ? $config['maxSizeBytes']
            : self::DEFAULT_MAX_SIZE_BYTES;
        $maxFilesPerField = $config['maxFilesPerField'] > 0
            ? $config['maxFilesPerField']
            : self::MAX_FILES_PER_FIELD;

        $filtered = UploadMimePolicy::normalizeSiteList($config['allowedMimes']);
        $allowedMimes = $filtered !== [] ? array_values(array_unique($filtered)) : self::DEFAULT_ALLOWED_MIMES;

        return [
            'storageUid' => $storageUid,
            'folderPath' => $folderPath,
            'maxSizeBytes' => $maxSizeBytes,
            'maxFilesPerField' => $maxFilesPerField,
            'allowedMimes' => $allowedMimes,
        ];
    }

    private function getLogger(): ?LoggerInterface
    {
        return $this->logger ?? $this->logManager?->getLogger(__CLASS__);
    }

    /**
     * @param list<string> $segments
     */
    private function ensureFalFolder(ResourceStorage $storage, array $segments): ?Folder
    {
        try {
            $folder = $storage->getRootLevelFolder();
            foreach ($segments as $segment) {
                if (!$folder->hasFolder($segment)) {
                    $folder = $folder->createFolder($segment);
                } else {
                    $folder = $folder->getSubfolder($segment);
                }
            }
            return $folder;
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveFallbackDirectory(string $formSlug): string
    {
        $baseDir = '';
        try {
            $varPath = Environment::getVarPath();
            if ($varPath !== '') {
                $baseDir = $varPath . '/transient/formkit/' . $formSlug;
            }
        } catch (\Throwable) {
            $baseDir = '';
        }

        if ($baseDir === '') {
            $baseDir = sys_get_temp_dir() . '/typo3_formstudio_uploads/' . $formSlug;
        }

        if (!is_dir($baseDir)) {
            @mkdir($baseDir, 0775, true);
        }

        return $baseDir;
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, array{label: string, allowedMimes: list<string>, maxSize: int}> $specs
     * @param list<string> $defaultAllowedMimes
     */
    private function collectFileFieldSpecs(
        array $nodes,
        string $pathPrefix,
        array &$specs,
        array $defaultAllowedMimes = self::DEFAULT_ALLOWED_MIMES,
        int $defaultMaxSize = self::DEFAULT_MAX_SIZE_BYTES,
    ): void {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : '';
            $name = isset($node['name']) && is_string($node['name']) ? trim($node['name']) : '';
            $fieldPath = $name !== ''
                ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
                : $pathPrefix;

            if ($type === 'file' && $fieldPath !== '') {
                $label = isset($node['label']) && is_string($node['label']) && trim($node['label']) !== ''
                    ? trim($node['label'])
                    : $fieldPath;
                $specs[$fieldPath] = [
                    'label' => $label,
                    'allowedMimes' => UploadMimePolicy::effectiveMimes($node['validation'] ?? null, $defaultAllowedMimes),
                    'maxSize' => $this->extractMaxSize($node, $defaultMaxSize),
                ];
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $nextPrefix = in_array($type, ['group', 'repeater', 'multi-step', 'step'], true) ? $fieldPath : $pathPrefix;
                $this->collectFileFieldSpecs($node['children'], $nextPrefix, $specs, $defaultAllowedMimes, $defaultMaxSize);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function extractMaxSize(array $node, int $defaultMaxSize = self::DEFAULT_MAX_SIZE_BYTES): int
    {
        if (isset($node['maxSize']) && is_numeric($node['maxSize'])) {
            $val = (int)$node['maxSize'];
            if ($val > 0) {
                return $val;
            }
        }
        return $defaultMaxSize > 0 ? $defaultMaxSize : self::DEFAULT_MAX_SIZE_BYTES;
    }

    /**
     * Flattens PSR-7 uploaded files structure into fieldPath => list<UploadedFileInterface>.
     * Supports both FormData keys like "files[documents][]" and top-level "documents".
     *
     * @param array<array-key, mixed> $uploadedFiles
     * @return array<string, list<UploadedFileInterface>>
     */
    private function flattenUploadedFiles(array $uploadedFiles): array
    {
        $source = isset($uploadedFiles['files']) && is_array($uploadedFiles['files'])
            ? $uploadedFiles['files']
            : $uploadedFiles;

        $result = [];
        foreach ($source as $key => $entry) {
            $fieldPath = (string)$key;
            $collected = [];
            $this->collectUploadedFileInstances($entry, $collected);
            if ($collected !== []) {
                $result[$fieldPath] = $collected;
            }
        }

        return $result;
    }

    /**
     * @param list<UploadedFileInterface> $collected
     */
    private function collectUploadedFileInstances(mixed $entry, array &$collected): void
    {
        if ($entry instanceof UploadedFileInterface) {
            $collected[] = $entry;
            return;
        }
        if (is_array($entry)) {
            foreach ($entry as $child) {
                $this->collectUploadedFileInstances($child, $collected);
            }
        }
    }

    /**
     * Clears any client-submitted JSON values on file fields so attackers cannot spoof
     * file metadata or tmp_name descriptors without an actual PSR-7 file upload.
     *
     * @param array<string, array{label: string, allowedMimes: list<string>, maxSize: int}> $fileFieldSpecs
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function stripClientFilePayload(array $fileFieldSpecs, array $payload): array
    {
        foreach (array_keys($fileFieldSpecs) as $fieldPath) {
            $this->unsetNestedPayloadPath($payload, explode('.', $fieldPath));
        }

        return $payload;
    }

    /**
     * @param array<array-key, mixed> $target
     * @param list<string> $segments
     */
    private function unsetNestedPayloadPath(array &$target, array $segments): void
    {
        if ($segments === []) {
            return;
        }

        $segment = $segments[0];
        $rest = array_slice($segments, 1);

        if ($rest === []) {
            unset($target[$segment]);
            return;
        }

        if (isset($target[$segment]) && is_array($target[$segment])) {
            $this->unsetNestedPayloadPath($target[$segment], $rest);
            return;
        }

        if (array_is_list($target)) {
            foreach ($target as &$item) {
                if (is_array($item)) {
                    $this->unsetNestedPayloadPath($item, $segments);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function setNestedPayloadValue(array &$payload, string $fieldPath, mixed $value): void
    {
        $segments = explode('.', $fieldPath);
        $current = &$payload;
        foreach ($segments as $idx => $segment) {
            if ($idx === count($segments) - 1) {
                $current[$segment] = $value;
                return;
            }
            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }
            $current = &$current[$segment];
        }
    }

    private function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $sanitized = preg_replace('/[^a-zA-Z0-9._-]/', '_', $base);
        $sanitized = is_string($sanitized) ? ltrim($sanitized, '.') : '';
        return $sanitized !== '' ? $sanitized : 'upload.bin';
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return sprintf('%.1f MB', $bytes / 1048576);
        }
        if ($bytes >= 1024) {
            return sprintf('%.1f KB', $bytes / 1024);
        }
        return $bytes . ' B';
    }
}
