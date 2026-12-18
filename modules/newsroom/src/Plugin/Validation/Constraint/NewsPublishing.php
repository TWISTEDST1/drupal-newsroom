<?php

namespace Drupal\newsroom\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Enforces the editorial rules before a news item can move forward.
 */
#[Constraint(
  id: 'NewsPublishing',
  label: new TranslatableMarkup('News publishing rules', [], ['context' => 'Validation']),
  type: ['entity:node'],
)]
class NewsPublishing extends SymfonyConstraint {}
