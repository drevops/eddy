<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Update;

use DrevOps\Eddy\Installer\Options\CommandWrappers;
use DrevOps\Eddy\Installer\Options\DrupalVersions;
use DrevOps\Eddy\Installer\Options\ExtensionTypes;
use DrevOps\Eddy\Installer\Options\ReleaseAge;
use DrevOps\Eddy\Installer\Options\SecurityEmail;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Step\CleanupStep;
use DrevOps\Eddy\Installer\Template\Release;
use DrevOps\Eddy\Installer\Utils\Git;
use DrevOps\Eddy\Installer\Utils\Json;
use DrevOps\Eddy\Installer\Workflow\WorkflowReader;

/**
 * Reads the installed answers from the project in the current directory.
 */
class Discovery {

  /**
   * Check whether the current directory is the root of an Eddy project.
   *
   * @return bool
   *   TRUE when it holds an '.info.yml' file and the tooling installer, or the
   *   '.devtools' directory that 4.x projects have in its place.
   */
  public static function isProject(): bool {
    // A project can keep the machine name of the template, but no project keeps
    // the template's 'README.dist.md'.
    if (is_file('your_extension.info.yml') && is_file('README.dist.md')) {
      return FALSE;
    }

    return (is_file('scripts/eddy-tooling') || is_dir('.devtools')) && self::infoFiles() !== [];
  }

  /**
   * Discover the answers to the prompts of the installation.
   *
   * @return \DrevOps\Eddy\Installer\Update\InstalledAnswers
   *   The answers.
   *
   * @throws \Exception
   *   When the project has more than 1 '.info.yml' file in its root, or its
   *   '.info.yml' names a type that the installer doesn't support.
   */
  public static function answers(): InstalledAnswers {
    $file = self::infoFile();
    $info = self::read($file);

    $type = self::infoValue($info, 'type');

    if ($type !== NULL && !array_key_exists($type, ExtensionTypes::options())) {
      throw new \Exception(sprintf('Eddy does not support the type "%s" that %s names. It updates a module or a theme.', $type, $file));
    }

    return new InstalledAnswers(
      name: self::infoValue($info, 'name'),
      machineName: basename($file, '.info.yml'),
      type: $type,
      drupalVersions: self::drupalVersions(),
      commandWrapper: self::commandWrappers(),
      tools: self::tools(),
      renovateAutomerge: self::renovateAutomerge(),
      examples: array_filter(CleanupStep::EXAMPLE_SCRIPTS, is_file(...)) !== [],
      devcontainer: is_file('.devcontainer/devcontainer.json'),
      agents: is_file('AGENTS.md'),
      renovateMinimumReleaseAge: self::renovateMinimumReleaseAge(),
      securityEmail: self::securityEmail(),
    );
  }

  /**
   * Discover the release that the project was installed from or updated to.
   *
   * 'INSTALL_INSTALLED_VERSION' takes precedence. Otherwise the newest commit
   * subject such as 'Updated scaffold to 5.3.0.' or 'Updated scaffold to Eddy
   * 5.3.0.' names the release, or the 'extra.eddy.version' of
   * 'composer.dev.json', which earlier releases record.
   *
   * @return string|null
   *   The release, such as '5.3.0', or NULL when nothing names it.
   *
   * @throws \Exception
   *   When 'INSTALL_INSTALLED_VERSION' is not a version.
   */
  public static function installedVersion(): ?string {
    $override = (string) getenv('INSTALL_INSTALLED_VERSION');

    if ($override !== '') {
      return self::releaseVersion($override) ?? throw new \Exception(sprintf('Invalid installed version: "%s". Use a release such as 5.6.0.', $override));
    }

    [, $output] = Git::run(['log', '--regexp-ignore-case', '--grep=Updated scaffold to', '--format=%s'], FALSE);

    foreach (explode("\n", $output) as $subject) {
      // '--grep' also matches the body of a commit.
      if (preg_match('/\bUpdated scaffold to\b(?: (?:Eddy )?v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]*[0-9A-Za-z])?))?/i', $subject, $matches) !== 1) {
        continue;
      }

      // An older commit names a release that the project has moved on from.
      if (!isset($matches[1])) {
        break;
      }

      $version = self::releaseVersion($matches[1]);

      if ($version !== NULL) {
        return $version;
      }
    }

    $extra = self::json('composer.dev.json')['extra'] ?? NULL;
    $eddy = is_array($extra) ? ($extra['eddy'] ?? NULL) : NULL;
    $version = is_array($eddy) ? ($eddy['version'] ?? NULL) : NULL;

    return is_string($version) ? self::releaseVersion($version) : NULL;
  }

  /**
   * Discover the Drupal majors that CI tests the project on.
   *
   * @return list<string>
   *   The majors of the 'drupal-version' values in the 'Test' workflow, in
   *   ascending order, such as '11' for '11.1.0' or '11@beta'. A major that the
   *   installer doesn't support is in the list too.
   */
  public static function drupalVersions(): array {
    preg_match_all('/^\s*(?:-\s+)?drupal-version:\s*[\'"]?(\d+)/m', self::read('.github/workflows/test.yml'), $matches);

    return DrupalVersions::sort($matches[1]);
  }

  /**
   * Discover the command wrappers of the project.
   *
   * @return list<string>
   *   The machine names of the command wrappers.
   */
  public static function commandWrappers(): array {
    return array_keys(array_filter(CommandWrappers::files(), is_file(...)));
  }

  /**
   * Discover the development tools of the project.
   *
   * @return list<string>
   *   The machine names of the tools that 1 of their 'Tools::marks()' shows.
   */
  public static function tools(): array {
    preg_match_all('/^\s*(?:-\s+)?name:\s*(.*)$/m', self::read('.github/workflows/test.yml'), $matches);
    $steps = array_map(WorkflowReader::scalar(...), $matches[1]);

    $lines = array_map(trim(...), explode("\n", self::read('CONTRIBUTING.md')));

    $packages = self::json('composer.dev.json')['require-dev'] ?? NULL;
    $packages = is_array($packages) ? array_keys($packages) : [];

    $tools = [];

    foreach (Tools::marks() as $tool => $marks) {
      $found = array_filter($marks['paths'] ?? [], file_exists(...)) !== []
        || array_intersect($marks['steps'] ?? [], $steps) !== []
        || array_intersect($marks['lines'] ?? [], $lines) !== []
        || array_intersect($marks['packages'] ?? [], $packages) !== [];

      if ($found) {
        $tools[] = $tool;
      }
    }

    return $tools;
  }

  /**
   * Discover whether Renovate merges its updates automatically.
   *
   * @return bool|null
   *   Whether the top-level 'automerge' of 'renovate.json' is on, or NULL
   *   without the file. A missing or unreadable value counts as off, the
   *   default of Renovate, so an update never turns automerge on by itself.
   */
  public static function renovateAutomerge(): ?bool {
    if (!is_file('renovate.json')) {
      return NULL;
    }

    return (self::json('renovate.json')['automerge'] ?? FALSE) === TRUE;
  }

  /**
   * Discover how old a release is before Renovate offers it.
   *
   * @return string|null
   *   The top-level 'minimumReleaseAge' of 'renovate.json', or NULL when it is
   *   missing or is not a duration that 'ReleaseAge::error()' accepts.
   */
  public static function renovateMinimumReleaseAge(): ?string {
    $age = self::json('renovate.json')['minimumReleaseAge'] ?? NULL;

    return is_string($age) && ReleaseAge::error($age) === NULL ? $age : NULL;
  }

  /**
   * Discover the email address that the security policy names.
   *
   * @return string|null
   *   The address on the email line of 'SECURITY.md', or NULL when the file has
   *   no such line or the line holds no valid address.
   */
  public static function securityEmail(): ?string {
    if (preg_match('/^- Or email (\S+)\.\r?$/m', self::read('SECURITY.md'), $matches) !== 1) {
      return NULL;
    }

    return SecurityEmail::error($matches[1]) === NULL ? $matches[1] : NULL;
  }

  /**
   * Read a version that names a release.
   *
   * @param string $version
   *   The version.
   *
   * @return string|null
   *   The version, or NULL when it names no release, such as 'main' or a commit
   *   after a tag, whose archive any fork of the template can hold.
   */
  protected static function releaseVersion(string $version): ?string {
    return preg_match('/^\d+\.\d+\.\d+(?:-(?!(?:.*-)?\d+-g[0-9a-f]+$)|$)/', $version) === 1 ? Release::version($version) : NULL;
  }

  /**
   * Get the '.info.yml' file of the extension.
   *
   * @return string
   *   The file name.
   *
   * @throws \Exception
   *   When the project root holds no such file, or more than 1.
   */
  protected static function infoFile(): string {
    $files = self::infoFiles();

    if (count($files) !== 1) {
      throw new \Exception(sprintf('Expected 1 .info.yml file in the project root, found %d%s.', count($files), $files === [] ? '' : ': ' . implode(', ', $files)));
    }

    return $files[0];
  }

  /**
   * List the '.info.yml' files in the project root.
   *
   * @return list<string>
   *   The file names.
   */
  protected static function infoFiles(): array {
    return glob('*.info.yml') ?: [];
  }

  /**
   * Read a top-level value of an '.info.yml' file.
   *
   * @param string $info
   *   The content of the file.
   * @param string $key
   *   The key.
   *
   * @return string|null
   *   The value, or NULL when it is missing or empty.
   */
  protected static function infoValue(string $info, string $key): ?string {
    if (preg_match('/^([\'"]?)' . preg_quote($key, '/') . '\1[ \t]*:[ \t]*(.+)$/m', $info, $matches) !== 1) {
      return NULL;
    }

    $value = WorkflowReader::scalar($matches[2]);

    return $value === '' ? NULL : $value;
  }

  /**
   * Read a file of the project.
   *
   * @param string $file
   *   The file path.
   *
   * @return string
   *   The content, or an empty string when the file is missing.
   */
  protected static function read(string $file): string {
    return is_file($file) ? (string) file_get_contents($file) : '';
  }

  /**
   * Read a JSON file of the project.
   *
   * @param string $file
   *   The file path.
   *
   * @return array<int|string, mixed>
   *   The content, or an empty array when the file is missing or is not valid
   *   JSON, such as a 'renovate.json' with comments.
   */
  protected static function json(string $file): array {
    try {
      return Json::read($file) ?? [];
    }
    catch (\JsonException) {
      return [];
    }
  }

}
