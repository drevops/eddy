<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Options;

/**
 * The extension types that a project can be.
 */
class ExtensionTypes {

  /**
   * Define the selectable extension types.
   *
   * @return array<string, string>
   *   Map of extension type to its label.
   */
  public static function options(): array {
    return [
      'module' => 'Module',
      'theme' => 'Theme',
    ];
  }

  /**
   * Define the hints shown under the focused extension type.
   *
   * @return array<string, string>
   *   Map of extension type to its hint.
   */
  public static function hints(): array {
    return [
      'module' => 'Adds features to a site through services, routes, forms and configuration.',
      'theme' => 'Sets how a site looks through Twig templates, CSS and JavaScript.',
    ];
  }

  /**
   * Define the removal footprint of each extension type beyond its blocks.
   *
   * An 'EXTENSION_<TYPE>' block holds the lines that only that type has.
   * 'files' lists the template files that only that type uses.
   *
   * The example extension is a module, so the files of its service, its
   * settings form and their tests are the module's. A theme's own file is its
   * '.theme' file.
   *
   * '.eddy/CLAUDE.md' describes what a theme keeps.
   *
   * @return array<string, array{
   *   files: list<string>,
   *   }>
   *   Map of extension type to its removal specification.
   */
  public static function specs(): array {
    return [
      'module' => [
        'files' => [
          'your_extension.install',
          'your_extension.links.menu.yml',
          'your_extension.module',
          'your_extension.routing.yml',
          'your_extension.services.yml',
          'config/schema/your_extension.schema.yml',
          'src/Form/YourExtensionForm.php',
          'src/YourExtensionService.php',
          'tests/src/Functional/YourExtensionFunctionalTest.php',
          'tests/src/Kernel/YourExtensionFormKernelTest.php',
          'tests/src/Kernel/YourExtensionHooksKernelTest.php',
          'tests/src/Kernel/YourExtensionServiceKernelTest.php',
          'tests/src/Unit/YourExtensionServiceUnitTest.php',
        ],
      ],
      'theme' => [
        'files' => ['your_extension.theme', 'tests/src/Unit/YourExtensionPreprocessUnitTest.php'],
      ],
    ];
  }

  /**
   * List the extension types other than the given one.
   *
   * @param string $extension_type
   *   The extension type.
   *
   * @return array<int, string>
   *   The other extension types.
   */
  public static function others(string $extension_type): array {
    return array_values(array_diff(array_keys(self::specs()), [$extension_type]));
  }

}
