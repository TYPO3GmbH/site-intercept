<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withComposerBased(twig: true, doctrine: true, phpunit: true, symfony: true)
    ->withAttributesSets(symfony: true, doctrine: true, phpunit: true)
    ->withPreparedSets(phpunitCodeQuality: true, symfonyCodeQuality: true, symfonyConfigs: true)
    ->withPhpSets(php86: true)
    ->withPaths([__DIR__ . '/../src', __DIR__ . '/../tests']);
