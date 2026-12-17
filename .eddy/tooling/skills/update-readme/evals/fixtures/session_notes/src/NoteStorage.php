<?php

declare(strict_types=1);

namespace Drupal\session_notes;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Stores the private notes that users add to nodes.
 */
class NoteStorage {

  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
  ) {
  }

  /**
   * Saves a note of a user on a node.
   */
  public function save(int $nid, int $uid, string $text): void {
    $this->database->insert('session_notes')
      ->fields([
        'nid' => $nid,
        'uid' => $uid,
        'text' => $text,
        'created' => $this->time->getRequestTime(),
      ])
      ->execute();
  }

  /**
   * Loads the notes that a user added to a node, newest first.
   *
   * @return array<int, object>
   *   The notes, each with 'text' and 'created'.
   */
  public function loadForNode(int $nid, int $uid): array {
    return $this->database->select('session_notes', 'n')
      ->fields('n', ['text', 'created'])
      ->condition('nid', $nid)
      ->condition('uid', $uid)
      ->orderBy('created', 'DESC')
      ->execute()
      ->fetchAll();
  }

  /**
   * Deletes the notes older than a number of days.
   */
  public function deleteOlderThan(int $days): int {
    return (int) $this->database->delete('session_notes')
      ->condition('created', $this->time->getRequestTime() - $days * 86400, '<')
      ->execute();
  }

}
