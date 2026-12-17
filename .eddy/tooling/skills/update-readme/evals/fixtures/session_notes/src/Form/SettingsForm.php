<?php

declare(strict_types=1);

namespace Drupal\session_notes\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures the length and the retention of session notes.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'session_notes_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['session_notes.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('session_notes.settings');

    $form['max_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum note length'),
      '#description' => $this->t('The number of characters a note can hold.'),
      '#min' => 1,
      '#default_value' => $config->get('max_length'),
    ];

    $form['retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep notes for'),
      '#field_suffix' => $this->t('days'),
      '#description' => $this->t('Cron deletes older notes.'),
      '#min' => 1,
      '#default_value' => $config->get('retention_days'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('session_notes.settings')
      ->set('max_length', (int) $form_state->getValue('max_length'))
      ->set('retention_days', (int) $form_state->getValue('retention_days'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
