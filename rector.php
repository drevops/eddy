<?php

/**
 * @file
 * Rector configuration.
 *
 * Rector automatically refactors PHP code to:
 * - Upgrade deprecated Drupal APIs.
 * - Modernize PHP syntax to leverage new language features.
 * - Improve code quality and maintainability.
 *
 * @see https://github.com/palantirnet/drupal-rector
 * @see https://getrector.com/documentation
 * @see https://getrector.com/documentation/set-lists
 */

declare(strict_types=1);

use DrupalFinder\DrupalFinderComposerRuntime;
use DrupalRector\Set\DrupalSetList;
use Rector\CodeQuality\Rector\ClassMethod\InlineArrayReturnAssignRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodingStyle\Rector\Catch_\CatchExceptionNameMatchingTypeRector;
use Rector\CodingStyle\Rector\ClassMethod\NewlineBeforeNewAssignSetRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php80\Rector\Switch_\ChangeSwitchToMatchRector;
use Rector\Privatization\Rector\ClassMethod\PrivatizeFinalClassMethodRector;
use Rector\Privatization\Rector\MethodCall\PrivatizeLocalGetterToPropertyRector;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;

// Rector and its embedded PHPStan cache reflection data that records
// absolute paths into the PHPStan PHAR. The default cache directories are
// shared by every project on the machine, so entries left by a build that no
// longer exists break the next run. A cache inside the build is scoped to a
// single codebase. PHPStan requires the directory to exist before it boots.
$cache_dir = __DIR__ . '/.rector';
if (!is_dir($cache_dir)) {
  mkdir($cache_dir, 0755, TRUE);
}

return RectorConfig::configure()
  ->withSkip([
    // Specific rules to skip based on project coding standards.
    CatchExceptionNameMatchingTypeRector::class,
    ChangeSwitchToMatchRector::class,
    InlineArrayReturnAssignRector::class,
    NewlineBeforeNewAssignSetRector::class,
    PrivatizeFinalClassMethodRector::class,
    PrivatizeFinalClassPropertyRector::class,
    PrivatizeLocalGetterToPropertyRector::class,
    RemoveAlwaysTrueIfConditionRector::class,
    SimplifyEmptyCheckOnEmptyArrayRector::class,
    StringClassNameToClassConstantRector::class,
    // Directories to skip.
    '*/node_modules/*',
    // #;< META
    // The installation script carries a minified copy of a third-party
    // library that must stay byte-identical to its upstream source, so it is
    // excluded from static analysis the same way as in PHPCS and PHPStan.
    __DIR__ . '/../install.php',
    // #;> META
  ])
  // PHP version upgrade sets - modernizes syntax to PHP 8.3.
  // Includes all rules from PHP 5.3 through 8.3.
  ->withPhpSets(php83: TRUE)
  // Code quality improvement sets.
  ->withPreparedSets(
    deadCode: TRUE,
    codeQuality: TRUE,
    codingStyle: TRUE,
    typeDeclarations: TRUE,
    privatization: TRUE,
  )
  // Drupal-specific deprecation fixes. The set loads only the rules for the
  // installed `drupal/core` version, so the rules follow the version the
  // extension is being built against.
  ->withSets([
    DrupalSetList::COMPOSER_BASED,
  ])
  // Paths to the extension's source. Each top-level item of the extension is
  // symlinked individually into the build and Rector's finder does not follow
  // symlinked directories, so the extension's children are matched directly
  // (each is passed to the finder as its own root, which a symlinked root
  // resolves).
  ->withPaths([
    // #;< EXTENSION_MODULE
    __DIR__ . '/web/modules/custom/*/*',
    // #;> EXTENSION_MODULE
    // #;< EXTENSION_THEME
    __DIR__ . '/web/themes/custom/*/*',
    // #;> EXTENSION_THEME
  ])
  // Configure Drupal autoloading.
  ->withAutoloadPaths((function (): array {
    $drupal_finder = new DrupalFinderComposerRuntime();
    $drupal_root = $drupal_finder->getDrupalRoot();

    return [
      $drupal_root . '/core',
      $drupal_root . '/modules',
      $drupal_root . '/themes',
      $drupal_root . '/profiles',
    ];
  })())
  // Drupal file extensions.
  ->withFileExtensions([
    'php',
    'module',
    'install',
    'profile',
    'theme',
    'inc',
    'engine',
  ])
  // Cache configuration.
  ->withCache(cacheDirectory: $cache_dir, containerCacheDirectory: $cache_dir)
  // Import configuration.
  ->withImportNames(importNames: TRUE, importDocBlockNames: FALSE, importShortClasses: FALSE);
