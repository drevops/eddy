<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Template;

/**
 * The release that the build of the installer belongs to.
 */
class Release {

  /**
   * The template version, which the build of the installer sets.
   *
   * 'box.json' replaces the placeholder with 'development', and a release build
   * with the version of its tag, such as '5.0.0'. Code that runs from 'src/'
   * keeps the placeholder.
   */
  public const TEMPLATE_VERSION = '@eddy-version@';

  /**
   * The URL of the template archive of a release.
   *
   * A release build replaces the placeholder with the archive that the release
   * publishes, and any other build with an empty string.
   */
  public const TEMPLATE_ARCHIVE_URL = '@eddy-template-archive-url@';

  /**
   * The SHA-256 checksum of the archive in 'TEMPLATE_ARCHIVE_URL'.
   *
   * A release build replaces the placeholder with the checksum of the archive.
   */
  public const TEMPLATE_ARCHIVE_SHA256 = '@eddy-template-archive-sha256@';

  /**
   * The checksum files that a release publishes to verify the installer.
   *
   * The GPG verification downloads them next to the installer, so they do not
   * count against an empty directory.
   */
  public const CHECKSUM_FILES = ['SHA256SUMS', 'SHA256SUMS.asc'];

  /**
   * Read the template version that the build of the installer set.
   *
   * @param string $version
   *   The version, such as '5.0.0' or '5.0.0-3-g1a2b3c4'.
   *
   * @return string|null
   *   The version, or NULL for 'development', the placeholder of code that runs
   *   from 'src/', or any other value that is not a version.
   */
  public static function version(string $version): ?string {
    return $version !== 'development' && preg_match('/^[\w.+-]+$/', $version) === 1 ? $version : NULL;
  }

  /**
   * Build the URL of the GitHub archive of a template version.
   *
   * A commit after a tag has no tag of its own, so its archive is named after
   * the commit. A release is named by its tag ref, since GitHub also resolves
   * a bare name to a branch or to a commit of a fork.
   *
   * @param string|null $version
   *   The version, such as '5.0.0' or '5.0.0-3-g1a2b3c4', or NULL for the
   *   default branch.
   *
   * @return string
   *   The URL of the '.tar.gz' archive.
   */
  public static function archiveUrl(?string $version): string {
    $ref = $version ?? 'main';

    if (preg_match('/-\d+-g([0-9a-f]+)$/', $ref, $matches) === 1) {
      $ref = $matches[1];
    }
    elseif (preg_match('/^\d+\.\d+\.\d+/', $ref) === 1) {
      $ref = 'refs/tags/' . $ref;
    }

    return 'https://github.com/drevops/eddy/archive/' . $ref . '.tar.gz';
  }

  /**
   * Resolve the template archive to download and its checksum.
   *
   * 'INSTALL_TEMPLATE_ARCHIVE' takes precedence, with the checksum from
   * 'INSTALL_TEMPLATE_ARCHIVE_SHA256'. Otherwise the archive URL of a release
   * build comes with its checksum, and the GitHub archive of the version comes
   * with none.
   *
   * @param string|null $version
   *   The template version, or NULL for the default branch.
   * @param string $url
   *   The archive URL of a release build, an empty string, or the placeholder.
   * @param string $sha256
   *   The checksum of a release build, an empty string, or the placeholder.
   *
   * @return array{string, string|null}
   *   The URL or the path of the archive, and its SHA-256 checksum, or NULL
   *   when no checksum is known.
   *
   * @throws \Exception
   *   When a checksum is not a SHA-256 checksum, or a stamped URL comes without
   *   one.
   */
  public static function archive(?string $version, string $url, string $sha256): array {
    $override = (string) getenv('INSTALL_TEMPLATE_ARCHIVE');

    if ($override !== '') {
      $override_sha256 = (string) getenv('INSTALL_TEMPLATE_ARCHIVE_SHA256');
      $override_sha256 = $override_sha256 === '' ? NULL : self::archiveSha256($override_sha256, 'INSTALL_TEMPLATE_ARCHIVE_SHA256');

      return [$override, $override_sha256];
    }

    // A build other than a release sets an empty string, and code that runs
    // from 'src/' keeps the placeholder.
    if ($url === '' || str_starts_with($url, '@')) {
      return [self::archiveUrl($version), NULL];
    }

    return [$url, self::archiveSha256($sha256, 'The checksum of ' . $url)];
  }

  /**
   * Validate a SHA-256 checksum.
   *
   * @param string $sha256
   *   The checksum, in either case.
   * @param string $source
   *   What the checksum came from, for the error message.
   *
   * @return string
   *   The checksum in lowercase.
   *
   * @throws \Exception
   *   When the value is not 64 hexadecimal digits.
   */
  public static function archiveSha256(string $sha256, string $source): string {
    if (preg_match('/^[0-9a-fA-F]{64}$/D', $sha256) !== 1) {
      throw new \Exception(sprintf('%s is not a SHA-256 checksum: "%s".', $source, $sha256));
    }

    return strtolower($sha256);
  }

}
