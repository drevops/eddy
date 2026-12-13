<?php

/**
 * @file
 * Rector configuration.
 */

declare(strict_types=1);

use Rector\CodeQuality\Rector\ClassMethod\InlineArrayReturnAssignRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodingStyle\Rector\Catch_\CatchExceptionNameMatchingTypeRector;
use Rector\CodingStyle\Rector\ClassLike\NewlineBetweenClassLikeStmtsRector;
use Rector\CodingStyle\Rector\ClassMethod\NewlineBeforeNewAssignSetRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\PHPUnit\PHPUnit60\Rector\ClassMethod\AddDoesNotPerformAssertionToNonAssertingTestRector;

return RectorConfig::configure()
  ->withPaths([
    __DIR__ . '/src/**',
    __DIR__ . '/../assets/update-assets.php',
    __DIR__ . '/../installer/install.php',
    __DIR__ . '/../installer/verify-release.php',
    __DIR__ . '/../skills/convert-drupal-project-page/scripts/convert-drupal-project-page.php',
    __DIR__ . '/../tooling/src/eddy-assemble',
    __DIR__ . '/../tooling/src/eddy-browser-start',
    __DIR__ . '/../tooling/src/eddy-browser-stop',
    __DIR__ . '/../tooling/src/eddy-deploy',
    __DIR__ . '/../tooling/src/helpers.php',
    __DIR__ . '/../tooling/src/eddy-info',
    __DIR__ . '/../tooling/src/eddy-lint-sdc',
    __DIR__ . '/../tooling/src/eddy-phpstan-baseline',
    __DIR__ . '/../tooling/src/eddy-login',
    __DIR__ . '/../tooling/src/eddy-provision',
    __DIR__ . '/../tooling/src/eddy-qrcode',
    __DIR__ . '/../tooling/src/eddy-start',
    __DIR__ . '/../tooling/src/eddy-stop',
    __DIR__ . '/../../scripts/eddy-tooling',
  ])
  ->withPhpSets(php83: TRUE)
  ->withPreparedSets(
    deadCode: TRUE,
    codeQuality: TRUE,
    codingStyle: TRUE,
    typeDeclarations: TRUE,
    phpunitCodeQuality: TRUE,
  )
  ->withComposerBased(phpunit: TRUE)
  ->withSkip([
    CatchExceptionNameMatchingTypeRector::class,
    ChangeSwitchToMatchRector::class,
    InlineArrayReturnAssignRector::class,
    NewlineBeforeNewAssignSetRector::class,
    NewlineBetweenClassLikeStmtsRector::class,
    RemoveAlwaysTrueIfConditionRector::class,
    SimplifyEmptyCheckOnEmptyArrayRector::class,
    StringClassNameToClassConstantRector::class,
    // The rule cannot see the teardown assertion in 'MockTrait', so it marks
    // tests that assert only through function stubs as performing none.
    AddDoesNotPerformAssertionToNonAssertingTestRector::class,
    // The embedded Prompty class must match its release byte for byte, so
    // the rule that rewrites it stays off for 'install.php'.
    ClassPropertyAssignToConstructorPromotionRector::class => [__DIR__ . '/../installer/install.php'],
    '*/vendor/*',
    '*/node_modules/*',
  ])
  ->withFileExtensions([
    'php',
    'inc',
  ])
  ->withImportNames(importNames: TRUE, importDocBlockNames: FALSE, importShortClasses: FALSE);
