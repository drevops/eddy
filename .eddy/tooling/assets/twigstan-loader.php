<?php

/**
 * @file
 * The Twig environment that TwigStan compiles templates with.
 *
 * It holds the Twig extension of Drupal core without its services, so the
 * analysis needs no provisioned site.
 */

declare(strict_types=1);

use Drupal\Core\Datetime\DateFormatter;
use Drupal\Core\File\FileUrlGenerator;
use Drupal\Core\Render\Renderer;
use Drupal\Core\Routing\UrlGenerator;
use Drupal\Core\Template\TwigExtension;
use Drupal\Core\Theme\ThemeManager;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

// The 't' filter calls a function of this file.
require_once __DIR__ . '/web/core/includes/bootstrap.inc';

// TwigStan resolves symlinks, so the loader starts from the project root, which
// holds both the extension and the build.
$loader = new class(dirname(__DIR__)) extends FilesystemLoader {

  /**
   * The template files, keyed by the name that a template refers to them with.
   *
   * @var array<string, string>
   */
  protected array $templates = [];

  /**
   * {@inheritdoc}
   */
  public function __construct(string $root) {
    parent::__construct($root);

    $files = Finder::create()
      ->files()
      ->followLinks()
      ->in(__DIR__ . '/web')
      ->exclude(['node_modules', 'sites', 'tests'])
      ->name(['*.component.yml', '*.html.twig', '*.info.yml'])
      ->sortByName();

    foreach ($files as $file) {
      $directory = str_replace('\\', '/', $file->getPath());

      if (str_ends_with($file->getFilename(), '.info.yml')) {
        $this->addExtension($file->getBasename('.info.yml'), $directory);
      }
      elseif (str_ends_with($file->getFilename(), '.component.yml')) {
        $this->addComponent($file->getBasename('.component.yml'), $directory);
      }
      else {
        $this->addTemplate($file->getFilename(), $directory);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function findTemplate(string $name, bool $throw = TRUE): ?string {
    // TwigStan prefixes a name without a namespace with '@__main__/'.
    $short_name = str_replace('@__main__/', '', $name);

    $path = $this->templates[$short_name] ?? parent::findTemplate($name, $throw);

    if ($path === NULL) {
      return NULL;
    }

    // TwigStan compares real paths with forward slashes on every system.
    return Path::canonicalize(realpath($path) ?: $path);
  }

  /**
   * Add the namespace of an extension, such as '@olivero'.
   */
  protected function addExtension(string $name, string $directory): void {
    foreach ([$directory . '/templates', $directory] as $path) {
      $real_path = realpath($path);

      if ($real_path !== FALSE) {
        $this->addPath($real_path, $name);
      }
    }
  }

  /**
   * Add a Single Directory Component, such as 'olivero:teaser'.
   */
  protected function addComponent(string $name, string $directory): void {
    $template = $directory . '/' . $name . '.twig';

    if (is_file($template) && preg_match('#([^/]+)/components/#', $template, $matches) === 1) {
      $this->templates[$matches[1] . ':' . $name] = $template;
    }
  }

  /**
   * Add a template that the theme registry resolves, such as 'node.html.twig'.
   *
   * The active theme decides which copy the registry returns. The copy of the
   * project comes first here, then the one of a core module.
   */
  protected function addTemplate(string $name, string $directory): void {
    $priority = static fn(string $path): int => match (TRUE) {
      str_contains($path, '/custom/') => 2,
      str_contains($path, '/core/modules/') => 1,
      default => 0,
    };

    if (!isset($this->templates[$name]) || $priority($directory) > $priority($this->templates[$name])) {
      $this->templates[$name] = $directory . '/' . $name;
    }
  }

};

$twig = new Environment($loader, ['autoescape' => FALSE, 'cache' => FALSE]);

// The extension only holds its services while a template compiles, so instances
// without their own dependencies are enough.
$twig->addExtension(new TwigExtension(
  (new ReflectionClass(Renderer::class))->newInstanceWithoutConstructor(),
  (new ReflectionClass(UrlGenerator::class))->newInstanceWithoutConstructor(),
  (new ReflectionClass(ThemeManager::class))->newInstanceWithoutConstructor(),
  (new ReflectionClass(DateFormatter::class))->newInstanceWithoutConstructor(),
  (new ReflectionClass(FileUrlGenerator::class))->newInstanceWithoutConstructor(),
));

// Core registers this filter as a method of a service, which PHPStan can't
// resolve to a callable.
$twig->addFilter(new TwigFilter('format_date', static fn(int|string $timestamp, string $type = 'medium', string $format = '', ?string $timezone = NULL, ?string $langcode = NULL): string => ''));

// Only a provisioned site knows the functions and filters of contributed
// modules, so an unknown one accepts any arguments and returns a mixed value.
$function = static fn(array $arguments = []): mixed => $arguments[0] ?? NULL;
$filter = static fn(mixed $value, array $arguments = []): mixed => $value;
$twig->registerUndefinedFunctionCallback(static fn(string $name): TwigFunction => new TwigFunction($name, $function, ['is_variadic' => TRUE]));
$twig->registerUndefinedFilterCallback(static fn(string $name): TwigFilter => new TwigFilter($name, $filter, ['is_variadic' => TRUE]));

return $twig;
