<?php

/**
 * @file
 * Answer the installer's download of a release that isn't published yet.
 *
 * 'update-assets.php --version' runs the recorded installer with this file as
 * 'auto_prepend_file'. A read of 'RELEASE_STUB_URL' returns the content of
 * 'RELEASE_STUB_FILE', and a read of any other 'https' URL fails.
 */

declare(strict_types=1);

// phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
// phpcs:disable Squiz.Classes.ClassFileName.NoMatch

/**
 * Stream wrapper that serves 1 URL from a local file.
 */
final class ReleaseStub {

  /**
   * The stream context, which PHP sets.
   *
   * @var resource|null
   */
  public $context;

  /**
   * The local file.
   *
   * @var resource
   */
  protected $file;

  /**
   * Open the local file in place of the URL.
   */
  public function stream_open(string $path): bool {
    $file = $path === getenv('RELEASE_STUB_URL') ? fopen((string) getenv('RELEASE_STUB_FILE'), 'rb') : FALSE;

    if ($file === FALSE) {
      return FALSE;
    }

    // A download takes long enough to end a step of the recording, and a local
    // read does not.
    sleep(1);
    $this->file = $file;

    return TRUE;
  }

  /**
   * Read from the local file.
   */
  public function stream_read(int $count): string {
    return (string) fread($this->file, max(1, $count));
  }

  /**
   * Check for the end of the local file.
   */
  public function stream_eof(): bool {
    return feof($this->file);
  }

  /**
   * Describe the local file.
   *
   * @return array<int|string, int>|false
   *   The result of 'fstat()'.
   */
  public function stream_stat(): array|false {
    return fstat($this->file);
  }

  /**
   * Close the local file.
   */
  public function stream_close(): void {
    fclose($this->file);
  }

}

stream_wrapper_unregister('https');
stream_wrapper_register('https', ReleaseStub::class, STREAM_IS_URL);
