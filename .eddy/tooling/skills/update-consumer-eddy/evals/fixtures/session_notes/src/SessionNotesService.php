<?php

declare(strict_types=1);

namespace Drupal\session_notes;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Provides the sanitized text configured for the session_notes module.
 */
class SessionNotesService {

  /**
   * Constructs a new SessionNotesService instance.
   */
  public function __construct(
    /**
     * The config factory.
     */
    protected ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * Returns the configured text with HTML tags stripped.
   *
   * @return string
   *   The 'text' value of 'session_notes.settings', sanitized, or an empty
   *   string when 'text' is not set.
   */
  public function getText(): string {
    $text = $this->configFactory->get('session_notes.settings')->get('text') ?? '';

    return static::sanitize($text);
  }

  /**
   * Returns the number of days that cron keeps a note.
   *
   * @return int
   *   The 'retention_days' value of 'session_notes.settings', or 30 when it is
   *   not set.
   */
  public function getRetentionDays(): int {
    return (int) ($this->configFactory->get('session_notes.settings')->get('retention_days') ?? 30);
  }

  /**
   * Sanitizes text.
   *
   * @param string $string
   *   The string to be cleaned.
   *
   * @return string
   *   The sanitized string.
   */
  public static function sanitize(string $string): string {
    return strip_tags($string);
  }

}
