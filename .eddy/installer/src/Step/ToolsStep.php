<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Step;

use DrevOps\Eddy\Installer\Config\ClaudeSettings;
use DrevOps\Eddy\Installer\Config\RenovateConfig;
use DrevOps\Eddy\Installer\InstallSettings;
use DrevOps\Eddy\Installer\Options\Tools;
use DrevOps\Eddy\Installer\Template\Files;
use DrevOps\Eddy\Installer\Utils\Filesystem;
use DrevOps\Eddy\Installer\Utils\Strings;

/**
 * Removes the unselected development tools.
 */
class ToolsStep implements StepInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): string {
    return 'Removing the unselected tools';
  }

  /**
   * Remove the unselected development tools, and configure Renovate.
   *
   * @param \DrevOps\Eddy\Installer\InstallSettings $settings
   *   The settings of the installation.
   *
   * @return string
   *   The removed tools.
   */
  public function run(InstallSettings $settings): string {
    self::removeTools($settings->toolsRemove);

    RenovateConfig::setAutomerge($settings->renovateAutomerge);
    RenovateConfig::setMinimumReleaseAge($settings->renovateMinimumReleaseAge);

    $removed = array_intersect_key(Tools::options(), array_flip(Tools::withDependents($settings->toolsRemove)));

    return $removed === [] ? 'Kept every tool' : 'Removed ' . Strings::joinList($removed);
  }

  /**
   * Remove deselected development tools from the project.
   *
   * Removing a tool strips its '#;< DEV_<TOOL> ... #;> DEV_<TOOL>' blocks from
   * every project file. Markers for kept tools are stripped later by
   * 'Files::removeMarkerLines()'.
   *
   * It also removes the tool's files and directories listed in
   * 'Tools::specs()', and the Claude permissions for its commands. The text in
   * the tool's 'replacements' is rewritten.
   *
   * The 'AGENTS.md' note on the quality tools that run in the build names only
   * the languages of the PHP and JavaScript linters that stay.
   *
   * '.eddy/CLAUDE.md' lists the steps for adding a tool.
   *
   * @param array<string> $tools_remove
   *   The machine names of the tools to remove.
   */
  public static function removeTools(array $tools_remove): void {
    $tools_remove = Tools::withDependents($tools_remove);
    $specs = Tools::specs();
    $commands = [];

    foreach ($tools_remove as $tool) {
      if (!isset($specs[$tool])) {
        continue;
      }

      $spec = $specs[$tool];

      Files::removeBlocks($spec['token']);

      $commands = [...$commands, ...($spec['commands'] ?? [])];

      foreach ($spec['files'] as $file) {
        @unlink($file);
      }

      foreach ($spec['dirs'] as $dir) {
        Filesystem::removeDir($dir);
      }

      foreach ($spec['replacements'] ?? [] as $search => $replacement) {
        Files::replace($search, $replacement);
      }
    }

    ClaudeSettings::removeCommands($commands);

    // The NodeJS lint step of CI covers ESLint and Stylelint, so it goes only
    // when both are gone.
    $nodejs_lint = array_diff(['eslint', 'stylelint'], $tools_remove) !== [];

    if (!$nodejs_lint) {
      Files::removeBlocks('DEV_NODEJS_LINT');
    }

    $php_lint = array_diff(['phpcs', 'phpstan', 'rector', 'twigcs', 'twigstan', 'composer_normalize'], $tools_remove) !== [];

    if (!$php_lint && !$nodejs_lint && in_array('cspell', $tools_remove, TRUE)) {
      Files::removeBlocks('DEV_LINT');
    }

    // '#;< DEV_NO_RELEASE_DRAFTER' marks the release steps that replace the
    // draft release of Release Drafter.
    if (!in_array('release_drafter', $tools_remove, TRUE)) {
      Files::removeBlocks('DEV_NO_RELEASE_DRAFTER');
    }

    $languages = ['PHP' => $php_lint, 'JavaScript' => $nodejs_lint];
    Files::replace(self::qualityToolsNote(array_keys($languages)), self::qualityToolsNote(array_keys(array_filter($languages))));

    self::removeNpm($tools_remove);
  }

  /**
   * Render the 'AGENTS.md' note on the quality tools that run in the build.
   *
   * @param array<string> $languages
   *   The languages of the quality tools, such as 'PHP', in the order the note
   *   names them.
   *
   * @return string
   *   The note line with its line break, or an empty string for no languages.
   */
  public static function qualityToolsNote(array $languages): string {
    if ($languages === []) {
      return '';
    }

    return '- The ' . Strings::joinList($languages) . ' quality tools run from within the `build/` directory' . "\n";
  }

  /**
   * Remove the npm steps when no selected tool runs on npm.
   *
   * Without any tool from 'Tools::npm()' nothing runs npm, so the '#;< DEV_NPM'
   * blocks go, and the 'DEBUG' note in 'AGENTS.md' stops naming npm.
   *
   * @param array<string> $tools_remove
   *   The machine names of the tools to remove.
   */
  public static function removeNpm(array $tools_remove): void {
    if (array_diff(Tools::npm(), $tools_remove) !== []) {
      return;
    }

    Files::removeBlocks('DEV_NPM');
    Files::replace('(Composer, npm, Drush)', '(Composer, Drush)');
  }

}
