<?php

namespace Drupal\newsroom\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\user\Entity\User;
use Drupal\workflows\Entity\Workflow;

/**
 * Filters for the audit trail. Submits by GET so results can be bookmarked.
 */
class AuditFilterForm extends FormBase {

  public function getFormId(): string {
    return 'newsroom_audit_filter';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $query = $this->getRequest()->query;
    $states = array_map(fn($state) => $state->label(), Workflow::load('editorial')->getTypePlugin()->getStates());
    $people = [];
    foreach (User::loadMultiple() as $user) {
      if ($user->id() && $user->hasPermission('access newsroom dashboard')) {
        $people[$user->id()] = $user->getDisplayName();
      }
    }
    $form['#method'] = 'get';
    $form['#attributes']['class'][] = 'newsroom-filters';
    $form['from'] = ['#type' => 'date', '#title' => $this->t('From'), '#value' => $query->get('from')];
    $form['to'] = ['#type' => 'date', '#title' => $this->t('To'), '#value' => $query->get('to')];
    $form['state'] = ['#type' => 'select', '#title' => $this->t('Moved to'), '#options' => $states, '#empty_option' => $this->t('Any'), '#value' => $query->get('state', '')];
    $form['person'] = ['#type' => 'select', '#title' => $this->t('Person'), '#options' => $people, '#empty_option' => $this->t('Anyone'), '#value' => $query->get('person', '')];
    $form['submit'] = ['#type' => 'submit', '#value' => $this->t('Filter'), '#name' => ''];
    $form['#after_build'][] = [self::class, 'stripTokens'];
    return $form;
  }

  public static function stripTokens(array $form): array {
    unset($form['form_build_id'], $form['form_id'], $form['form_token']);
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {}

}
