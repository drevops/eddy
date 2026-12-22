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
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\PHPUnit\PHPUnit60\Rector\ClassMethod\AddDoesNotPerformAssertionToNonAssertingTestRector;

return RectorConfig::configure()
  ->withPaths([
    __DIR__ . '/tests',
    __DIR__ . '/src/eddy-assemble',
    __DIR__ . '/src/eddy-browser-start',
    __DIR__ . '/src/eddy-browser-stop',
    __DIR__ . '/src/eddy-deploy',
    __DIR__ . '/src/helpers.php',
    __DIR__ . '/src/eddy-info',
    __DIR__ . '/src/eddy-lint-sdc',
    __DIR__ . '/src/eddy-phpstan-baseline',
    __DIR__ . '/src/eddy-login',
    __DIR__ . '/src/eddy-provision',
    __DIR__ . '/src/eddy-qrcode',
    __DIR__ . '/src/eddy-start',
    __DIR__ . '/src/eddy-stop',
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
    '*/vendor/*',
  ])
  ->withFileExtensions([
    'php',
    'inc',
  ])
  ->withImportNames(importNames: TRUE, importDocBlockNames: FALSE, importShortClasses: FALSE);
