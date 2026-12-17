<?php

declare(strict_types=1);

namespace Drupal\session_notes\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\node\NodeInterface;
use Drupal\session_notes\NoteStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds a private note to a node, below its content.
 */
class NoteForm extends FormBase {

  public function __construct(
    protected NoteStorage $storage,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('session_notes.storage'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'session_notes_note';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    $form_state->set('nid', (int) $node?->id());

    $form['text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Add a note'),
      '#description' => $this->t('Only you can see your notes.'),
      '#rows' => 3,
      '#required' => TRUE,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save note'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $max_length = (int) $this->config('session_notes.settings')->get('max_length');

    if (mb_strlen((string) $form_state->getValue('text')) > $max_length) {
      $form_state->setErrorByName('text', $this->t('A note can hold up to @count characters.', ['@count' => $max_length]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->storage->save((int) $form_state->get('nid'), (int) $this->currentUser()->id(), (string) $form_state->getValue('text'));
    $this->messenger()->addStatus($this->t('Your note has been saved.'));
  }

}
