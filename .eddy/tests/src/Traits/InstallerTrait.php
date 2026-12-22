<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Traits;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\ProcessTrait;
use Symfony\Component\Process\Process;

/**
 * Runs the installer that Box builds, with its answers in the environment.
 */
trait InstallerTrait {

  use InstallerHelpTrait;
  use ProcessTrait;

  /**
   * Run the installer in the root of a copy of the template.
   *
   * @param array<string, string> $answers
   *   The variables that answer the prompts, such as 'INSTALL_NAME'. A prompt
   *   without its variable takes its default.
   * @param string|null $dir
   *   The root of the copy, or NULL for the SUT.
   */
  protected function installerRun(array $answers, ?string $dir = NULL): void {
    $dir ??= self::$sut;
    File::copy(self::builtInstallerPath(), $dir . '/install.php');

    $cwd = $this->processCwd;
    $this->processCwd = $dir;
    // A token of the host would add the GitHub questions.
    $this->processRun('php', [$dir . '/install.php'], [], $answers + ['EDDY_GITHUB_TOKEN' => FALSE], 300, 120);
    $this->processCwd = $cwd;
  }

  /**
   * Get the help of the installer.
   */
  protected static function installerHelp(): string {
    $process = new Process([PHP_BINARY, self::builtInstallerPath(), '--help']);
    $process->mustRun();

    return str_replace("\r\n", "\n", $process->getOutput());
  }

  /**
   * The installer that Box builds, which a release ships.
   *
   * 'composer build-installer' builds it, as the CI jobs that run it do.
   */
  protected static function builtInstallerPath(): string {
    $dir = self::rootDir() . '/.eddy/installer';
    $path = $dir . '/build/install.php';

    if (!File::exists($path)) {
      throw new \RuntimeException(sprintf('%s is missing. Build it with "composer --working-dir=.eddy/tests build-installer".', $path));
    }

    $sources = [$dir . '/bin/installer.php', $dir . '/box.json', $dir . '/composer.json', $dir . '/composer.lock', ...File::scandir($dir . '/src')];
    $newest = max(array_map(static fn(string $source): int => (int) filemtime($source), $sources));

    if ((int) filemtime($path) < $newest) {
      throw new \RuntimeException(sprintf('%s is older than its source. Build it again with "composer --working-dir=.eddy/tests build-installer".', $path));
    }

    return $path;
  }

}
