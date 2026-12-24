<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\Config\RenovateConfig;
use DrevOps\Eddy\Installer\Github\RepositoryName;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Installer;
use DrevOps\Eddy\Installer\Options\ExtensionTypes;
use DrevOps\Eddy\Installer\Options\SecurityEmail;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * Renames and rewrites the template as the extension.
 */
class ExtensionStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Renaming the template';
  }

  /**
   * Rename and rewrite the template as the extension.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   The extension type and machine name.
   */
  public function run(InstallSettings $settings): string {
    self::processReadme($settings->name);

    // 'ExtensionTypes::specs()' names the template files, so they go before
    // 'processInternal()' renames them.
    self::removeTypes(ExtensionTypes::others($settings->type));

    self::processTypeText($settings->type);

    if ($settings->securityEmail === NULL) {
      Files::removeBlocks('SECURITY_EMAIL');
    }

    // The running installer stays until 'CleanupStep::run()' removes it.
    self::processInternal($settings->name, $settings->machineName, $settings->type, $settings->repository ?? RepositoryName::fromOrigin(), Installer::file());

    DevcontainerStep::replaceName(DevcontainerStep::NAME_TOKEN, $settings->name);

    // The bulk replacements of 'processInternal()' would rewrite an address
    // that holds a placeholder, such as 'alexskrypnyk'.
    if ($settings->securityEmail !== NULL) {
      self::replaceSecurityEmail($settings->securityEmail);
    }

    return sprintf('Named the %s %s', $settings->type, $settings->machineName);
  }

  /**
   * Process the README and CONTRIBUTING files and download placeholder logo.
   *
   * @param string $extension_name
   *   The human-readable extension name.
   */
  public static function processReadme(string $extension_name): void {
    @rename('README.dist.md', 'README.md');
    @rename('CONTRIBUTING.dist.md', 'CONTRIBUTING.md');

    $url = 'https://placehold.jp/000000/ffffff/200x200.png?text=' . str_replace(' ', '+', $extension_name) . '&css=%7B%22border-radius%22%3A%22%20100px%22%7D';
    $logo = @file_get_contents($url);

    if ($logo !== FALSE && $logo !== '') {
      file_put_contents('logo.png', $logo);
    }
  }

  /**
   * Remove the unselected extension types from the project.
   *
   * Removing a type strips its '#;< EXTENSION_<TYPE> ... #;> EXTENSION_<TYPE>'
   * blocks from every project file. Markers for the kept type are stripped
   * later by 'Files::removeMarkerLines()'.
   *
   * It also removes the type's files listed in 'ExtensionTypes::specs()', with
   * each directory that the removal leaves empty.
   *
   * @param array<string> $types
   *   The extension types to remove.
   */
  public static function removeTypes(array $types): void {
    $specs = ExtensionTypes::specs();

    foreach ($types as $type) {
      Files::removeBlocks('EXTENSION_' . strtoupper($type));

      foreach ($specs[$type]['files'] ?? [] as $file) {
        Filesystem::removeFile($file);
      }
    }
  }

  /**
   * Render the text that follows the extension type.
   *
   * The template names the directories of both extension types in the docs,
   * where no marker block fits. Each mention is replaced with the directory of
   * the extension's type.
   *
   * The FunctionalJavascript base class enables the extension as a module, with
   * Stark as the default theme. A theme cannot be enabled as a module, so its
   * base class installs it as the default theme instead.
   *
   * @param string $extension_type
   *   The extension type: 'module' or 'theme'.
   */
  public static function processTypeText(string $extension_type): void {
    $dir = $extension_type === 'theme' ? 'themes' : 'modules';

    Files::replace(' (`web/themes/custom/` for a theme)', '');
    Files::replace('`build/web/modules/custom/` (module) or `build/web/themes/custom/` (theme)', '`build/web/' . $dir . '/custom/`');
    Files::replace('web/modules/custom/your_extension/tests/', 'web/' . $dir . '/custom/your_extension/tests/');

    if ($extension_type === 'theme') {
      $module_setup = implode("\n", [
        "  protected \$defaultTheme = 'stark';",
        '',
        '  /**',
        '   * {@inheritdoc}',
        '   */',
        "  protected static \$modules = ['your_extension'];",
      ]);

      Files::replace($module_setup, "  protected \$defaultTheme = 'your_extension';");
    }
  }

  /**
   * Write the security contact email into 'SECURITY.md'.
   *
   * 'Files::replace()' skips 'SECURITY.md', since the template has its own.
   *
   * @param string $email
   *   The email address.
   */
  public static function replaceSecurityEmail(string $email): void {
    $file = 'SECURITY.md';
    $content = @file_get_contents($file);

    if ($content === FALSE) {
      return;
    }

    file_put_contents($file, str_replace(SecurityEmail::PLACEHOLDER, $email, $content));
  }

  /**
   * Process internal replacements, renames, and cleanups.
   *
   * @param string $extension_name
   *   The human-readable extension name.
   * @param string $extension_machine_name
   *   The machine name of the extension.
   * @param string $extension_type
   *   The extension type (module or theme).
   * @param string|null $repository
   *   The GitHub repository the README badges name, as 'owner/name', or NULL
   *   to name the machine name for both parts.
   * @param string|null $keep
   *   A file inside the template-only paths to keep, such as a kept installer,
   *   or NULL to remove them whole.
   */
  public static function processInternal(string $extension_name, string $extension_machine_name, string $extension_type, ?string $repository = NULL, ?string $keep = NULL): void {
    $extension_machine_name_class = Strings::convert($extension_machine_name, 'class_name');

    // Protect the attribution link from bulk replacements.
    $attribution_link = '[Eddy](https://github.com/drevops/eddy)';
    $attribution_link_token = '__ATTRIBUTION_LINK__';
    Files::replace($attribution_link, $attribution_link_token);

    // A repository can hold a placeholder, such as the owner 'alexskrypnyk',
    // so it goes in after the bulk replacements.
    $repository_token = '__GITHUB_REPOSITORY__';

    if ($repository !== NULL) {
      Files::replace('YourNamespace/your_extension', $repository_token);
    }

    Files::replace('YourNamespace', $extension_machine_name);
    Files::replace('yournamespace', $extension_machine_name);
    Files::replace('alexskrypnyk', $extension_machine_name);
    Files::replace('yourproject', $extension_machine_name);
    Files::replace('Yourproject logo', $extension_name . ' logo');
    Files::replace('Your Extension', $extension_name);
    Files::replace('your extension', $extension_name);
    Files::replace('Your+Extension', $extension_machine_name);
    Files::replace('your_extension', $extension_machine_name);
    Files::replace('your-extension', $extension_machine_name);
    Files::replace('YourExtension', $extension_machine_name_class);
    Files::replace('yourExtension', lcfirst($extension_machine_name_class));
    Files::replace('Provides your_extension functionality.', 'Provides ' . $extension_machine_name . ' functionality.');
    Files::replace('drupal-module', 'drupal-' . $extension_type);
    Files::replace('Drupal module scaffold FE example used for template testing.', 'Provides ' . $extension_machine_name . ' functionality.');
    Files::replace('Drupal extension scaffold', $extension_name);
    Files::replace('type: module', 'type: ' . $extension_type);
    Files::replace('is a Drupal module.', 'is a Drupal ' . $extension_type . '.');
    Files::replace('[EXTENSION_NAME]', $extension_machine_name);

    // Restore the attribution link.
    Files::replace($attribution_link_token, $attribution_link);

    if ($repository !== NULL) {
      Files::replace($repository_token, $repository);
    }

    Files::removeLinesStartingWith('# Uncomment the lines below in your project.');
    Files::uncommentLine('.gitattributes', 'AGENTS.md');
    Files::uncommentLine('.gitattributes', 'CLAUDE.md');
    Files::uncommentLine('.gitattributes', '.claude');
    Files::uncommentLine('.gitattributes', '.ahoy.yml');
    Files::uncommentLine('.gitattributes', '.cspell-project-words.txt');
    Files::uncommentLine('.gitattributes', '.cspell.json');
    Files::uncommentLine('.gitattributes', '.devcontainer');
    Files::uncommentLine('.gitattributes', '.editorconfig');
    Files::uncommentLine('.gitattributes', '.gitattributes');
    Files::uncommentLine('.gitattributes', '.github');
    Files::uncommentLine('.gitattributes', '.gitignore');
    Files::uncommentLine('.gitattributes', '.npmrc');
    Files::uncommentLine('.gitattributes', '.prettierignore');
    Files::uncommentLine('.gitattributes', '.prettierrc.json');
    Files::uncommentLine('.gitattributes', '.skip_npm_build');
    Files::uncommentLine('.gitattributes', '.stylelintrc.js');
    Files::uncommentLine('.gitattributes', '.twig-cs-fixer.php');
    Files::uncommentLine('.gitattributes', '/LICENSE');
    Files::uncommentLine('.gitattributes', 'Makefile');
    Files::uncommentLine('.gitattributes', 'THREAT-MODEL.md');
    Files::uncommentLine('.gitattributes', 'composer.dev.json');
    Files::uncommentLine('.gitattributes', 'eslint.config.mjs');
    Files::uncommentLine('.gitattributes', 'jest.config.js');
    Files::uncommentLine('.gitattributes', 'patches');
    Files::uncommentLine('.gitattributes', 'package-lock.json');
    Files::uncommentLine('.gitattributes', 'package.json');
    Files::uncommentLine('.gitattributes', 'phpcs.xml');
    Files::uncommentLine('.gitattributes', 'phpstan-baseline.neon');
    Files::uncommentLine('.gitattributes', 'phpstan.neon');
    Files::uncommentLine('.gitattributes', 'phpunit.xml');
    Files::uncommentLine('.gitattributes', 'rector.php');
    Files::uncommentLine('.gitattributes', 'renovate.json');
    Files::uncommentLine('.gitattributes', 'scripts');
    Files::uncommentLine('.gitattributes', 'tests');
    Files::uncommentLine('.gitattributes', 'twigstan-loader.php');
    Files::uncommentLine('.gitattributes', 'twigstan.php');

    // Rename extension files.
    @rename('your_extension.info.yml', $extension_machine_name . '.info.yml');
    @rename('your_extension.install', $extension_machine_name . '.install');
    @rename('your_extension.links.menu.yml', $extension_machine_name . '.links.menu.yml');
    @rename('your_extension.module', $extension_machine_name . '.module');
    @rename('your_extension.routing.yml', $extension_machine_name . '.routing.yml');
    @rename('your_extension.services.yml', $extension_machine_name . '.services.yml');
    @rename('your_extension.theme', $extension_machine_name . '.theme');
    @rename('config/schema/your_extension.schema.yml', 'config/schema/' . $extension_machine_name . '.schema.yml');
    @rename('src/Form/YourExtensionForm.php', 'src/Form/' . $extension_machine_name_class . 'Form.php');
    @rename('src/YourExtensionService.php', 'src/' . $extension_machine_name_class . 'Service.php');
    @rename('tests/src/Unit/YourExtensionServiceUnitTest.php', 'tests/src/Unit/' . $extension_machine_name_class . 'ServiceUnitTest.php');
    @rename('tests/src/Unit/YourExtensionPreprocessUnitTest.php', 'tests/src/Unit/' . $extension_machine_name_class . 'PreprocessUnitTest.php');
    @rename('tests/src/Kernel/YourExtensionFormKernelTest.php', 'tests/src/Kernel/' . $extension_machine_name_class . 'FormKernelTest.php');
    @rename('tests/src/Kernel/YourExtensionHooksKernelTest.php', 'tests/src/Kernel/' . $extension_machine_name_class . 'HooksKernelTest.php');
    @rename('tests/src/Kernel/YourExtensionServiceKernelTest.php', 'tests/src/Kernel/' . $extension_machine_name_class . 'ServiceKernelTest.php');
    @rename('tests/src/Functional/YourExtensionFunctionalTest.php', 'tests/src/Functional/' . $extension_machine_name_class . 'FunctionalTest.php');
    @rename('tests/src/FunctionalJavascript/YourExtensionFunctionalJavascriptTestBase.php', 'tests/src/FunctionalJavascript/' . $extension_machine_name_class . 'FunctionalJavascriptTestBase.php');
    @rename('tests/src/FunctionalJavascript/YourExtensionSmokeFunctionalJavascriptTest.php', 'tests/src/FunctionalJavascript/' . $extension_machine_name_class . 'SmokeFunctionalJavascriptTest.php');
    @rename('css/your_extension.css', 'css/' . $extension_machine_name . '.css');
    @rename('js/your_extension.js', 'js/' . $extension_machine_name . '.js');
    @rename('js/your_extension.test.js', 'js/' . $extension_machine_name . '.test.js');
    @rename('your_extension.libraries.yml', $extension_machine_name . '.libraries.yml');

    foreach (Files::scaffoldPaths() as $pattern) {
      foreach (glob($pattern) ?: [] as $path) {
        is_dir($path) ? Filesystem::removeDir($path, $keep) : @unlink($path);
      }
    }

    Files::removeBlocks('META');
    Files::removeMarkerLines();

    // The template's own copies are scaffold paths, which the marker passes
    // skip, so the project's copies take their names only after the removal
    // and the marker passes above.
    @rename('RELEASING.dist.md', 'RELEASING.md');
    @rename('SECURITY.dist.md', 'SECURITY.md');

    RenovateConfig::removeEddyManagers();
  }

}
