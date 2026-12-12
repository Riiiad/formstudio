<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Type\Map;

/**
 * FormKit keeps the global TYPO3 Backend Content-Security-Policy strict by default.
 * Browser on-device AI CSP mutations (WASM / HuggingFace) are opt-in and scoped to
 * the FormStudio backend module via BackendAiCspEventListener.
 */
return Map::fromEntries();
