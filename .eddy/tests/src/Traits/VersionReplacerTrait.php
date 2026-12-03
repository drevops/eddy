<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Traits;

use AlexSkrypnyk\File\Replacer\Replacement;
use AlexSkrypnyk\File\Replacer\Replacer;

/**
 * Replaces the versions and digests that change without a template edit.
 *
 * Renovate and upstream releases move pinned versions, action commits, image
 * digests and runner labels, so a snapshot holds placeholders for them.
 */
trait VersionReplacerTrait {

  /**
   * Replace the versions and digests in every file of a directory.
   *
   * @param string $dir
   *   The directory.
   */
  protected static function replaceVersions(string $dir): void {
    self::versionReplacer()->replaceInDir($dir);
  }

  /**
   * Build the replacer of the versions and digests.
   *
   * @return \AlexSkrypnyk\File\Replacer\Replacer
   *   The replacer.
   */
  protected static function versionReplacer(): Replacer {
    $constraint = '(?:\^|~|>=|<=|!=|>|<|=)?v?\d+(?:\.(?:\d+|x|\*))*(?:-[\w.]+)?(?:@\w+)?';

    // Registered before the library patterns, so its catch-all 'semver'
    // cannot replace part of a value and leave the rest.
    $replacer = Replacer::create()
      ->addReplacement(Replacement::create('docker_sha256_digest', '/@sha256:[a-f0-9]{64}/', '@' . Replacement::HASH))
      ->addReplacement(Replacement::create('runner_image', '/\b(ubuntu|macos|windows)-\d+(?:\.\d+)?\b/', '${1}-' . Replacement::VERSION))
      ->addReplacement(Replacement::create('json_constraint_list', '/": "' . $constraint . '(?:(?:\s*\|\|?\s*|\s*,\s*|\s+)' . $constraint . ')+"/', '": "' . Replacement::VERSION . '"'))
      ->addReplacement(Replacement::create('sqlite_tarball', '/sqlite-autoconf-\d+/', 'sqlite-autoconf-' . Replacement::VERSION))
      ->addVersionReplacements()
      // Overrides the library 'semver' in place, so 3 parts of an IPv4
      // address, such as '172.17.0' in '172.17.0.1', are not a version.
      ->addReplacement(Replacement::create('semver', '/(?<![\d.])(?:\^|~)?v?\d+\.\d+\.\d+(?!\.?\d)(?:(?:-|@)[\w.-]+)?/'));

    // Every pattern runs on every file, as a limit skips the patterns that
    // come after it once a file matches enough of them.
    return $replacer->setMaxReplacements(0);
  }

}
