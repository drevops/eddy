<?php

/**
 * @file
 * The Twig environment that TwigStan compiles templates with.
 *
 * It holds the Twig extension of Drupal core without its services, so the
 * analysis needs no provisioned site.
 */

declare(strict_types=1);

use Drupal\Core\Template\TwigExtension;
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
   * The template files of the components, keyed by component ID.
   *
   * @var array<string, string>|null
   */
  protected ?array $components = NULL;

  /**
   * {@inheritdoc}
   */
  protected function findTemplate(string $name, bool $throw = TRUE): ?string {
    // TwigStan prefixes a name without a namespace with '@__main__/'.
    $component = str_replace('@__main__/', '', $name);

    if (str_contains($component, ':') && isset($this->components()[$component])) {
      return $this->components()[$component];
    }

    return parent::findTemplate($name, $throw);
  }

  /**
   * List the Single Directory Components of every extension in the build.
   *
   * @return array<string, string>
   *   The template files, keyed by component ID, such as 'olivero:teaser'.
   */
  protected function components(): array {
    if ($this->components !== NULL) {
      return $this->components;
    }

    $this->components = [];
    $definitions = Finder::create()
      ->files()
      ->followLinks()
      ->in(__DIR__ . '/web')
      ->exclude(['node_modules', 'sites', 'tests'])
      ->name('*.component.yml');

    foreach ($definitions as $definition) {
      $name = $definition->getBasename('.component.yml');
      $template = $definition->getPath() . '/' . $name . '.twig';

      if (is_file($template) && preg_match('#([^/]+)/components/#', str_replace('\\', '/', $template), $matches) === 1) {
        $this->components[$matches[1] . ':' . $name] = $template;
      }
    }

    return $this->components;
  }

};

$twig = new Environment($loader, ['autoescape' => FALSE, 'cache' => FALSE]);
$twig->addExtension((new ReflectionClass(TwigExtension::class))->newInstanceWithoutConstructor());

// Core registers this filter as a method of a service, which PHPStan can't
// resolve to a callable.
$twig->addFilter(new TwigFilter('format_date', static fn(int|string $timestamp, string $type = 'medium', string $format = '', ?string $timezone = NULL, ?string $langcode = NULL): string => ''));

// Only a provisioned site knows the functions and filters of contributed
// modules, so an unknown one accepts any arguments and returns a mixed value.
$any = static fn(mixed $value = NULL, array $arguments = []): mixed => $value;
$twig->registerUndefinedFunctionCallback(static fn(string $name): TwigFunction => new TwigFunction($name, $any, ['is_variadic' => TRUE]));
$twig->registerUndefinedFilterCallback(static fn(string $name): TwigFilter => new TwigFilter($name, $any, ['is_variadic' => TRUE]));

return $twig;
