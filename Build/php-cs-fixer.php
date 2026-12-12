<?php

declare(strict_types=1);

use PhpCsFixer\Finder;
use TYPO3\CodingStandards\CsFixerConfig;

$projectRoot = dirname(__DIR__);

$config = CsFixerConfig::create();
$config
    ->setCacheFile($projectRoot . '/.Build/.php-cs-fixer.cache')
    ->setFinder(
        Finder::create()
            ->in([
                $projectRoot . '/Classes',
                $projectRoot . '/Configuration',
                $projectRoot . '/Tests',
                $projectRoot . '/Build/Scripts',
            ])
            ->name('*.php')
            ->append(
                Finder::create()
                    ->in($projectRoot)
                    ->depth(0)
                    ->name('ext_*.php')
            )
    )
;

return $config;
