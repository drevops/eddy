<?php

/**
 * @file
 * TwigStan configuration.
 *
 * TwigStan compiles Twig templates to PHP and analyzes them with PHPStan, at
 * the level and with the rules of 'phpstan.neon'.
 *
 * @see https://github.com/twigstan/twigstan
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use TwigStan\Config\TwigStanConfig;
use TwigStan\Error\IgnoreError;

// Drupal passes variables to a template through render arrays, which TwigStan
// can't trace. Without a '{% types %}' tag that declares them, it reports every
// variable as missing, so only the templates with the tag are analyzed.
$templates = Finder::create()
  ->files()
  // Each top-level item of the extension is a symlink in the build.
  ->followLinks()
  ->exclude('node_modules')
  ->name('*.twig')
  // Skip a tag inside a comment or a 'verbatim' block, which Twig doesn't run.
  ->contains('/(?:\{#.*?#\}|\{%[-~]?\s*verbatim\s*[-~]?%\}.*?\{%[-~]?\s*endverbatim\b)(*SKIP)(*FAIL)|\{%[-~]?\s*types[\s{]/s')
  // #;< EXTENSION_MODULE
  ->in(__DIR__ . '/web/modules/custom')
  // #;> EXTENSION_MODULE
  // #;< EXTENSION_THEME
  ->in(__DIR__ . '/web/themes/custom')
  // #;> EXTENSION_THEME
  ->sortByName();
$paths = array_map(strval(...), array_values(iterator_to_array($templates)));

$config = TwigStanConfig::configure(__DIR__)
  ->phpstanConfigurationFile(__DIR__ . '/phpstan.neon')
  ->phpstanMemoryLimit(FALSE)
  ->twigEnvironmentLoader(__DIR__ . '/twigstan-loader.php')
  // TwigStan fails without a PHP path to collect render calls from.
  ->phpPaths(__FILE__)
  // A template that includes a component of core or of a contributed extension
  // brings that component into the analysis.
  ->ignoreErrors(IgnoreError::path(Path::canonicalize(__DIR__) . '/web/*'))
  ->reportUnmatchedIgnoredErrors(FALSE);

// Composer installs TwigStan 0.1 next to the Twig releases of older Drupal core
// versions. It crashes on current PHPStan releases, so it gets no templates to
// analyze.
if (version_compare((string) InstalledVersions::getVersion('twigstan/twigstan'), '0.2', '>=')) {
  $config->analyzeTemplatesWithoutContext()->twigPaths(...$paths);
}
elseif ($paths !== []) {
  fwrite(STDERR, 'TwigStan skipped the Twig templates: this Drupal core version holds Twig below 3.30.' . PHP_EOL);
}

return $config->create();
