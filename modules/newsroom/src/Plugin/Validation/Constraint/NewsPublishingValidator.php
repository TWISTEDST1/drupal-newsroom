<?php

namespace Drupal\newsroom\Plugin\Validation\Constraint;

use Drupal\Component\Utility\Html;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\newsroom\Hook\NewsroomHooks;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the NewsPublishing constraint.
 *
 * Runs on entity validation, so the edit form and APIs follow the same rules.
 */
class NewsPublishingValidator extends ConstraintValidator implements ContainerInjectionInterface {

  private const FORWARD = ['unit_review', 'editorial_review', 'published'];

  private const VAGUE_LINKS = [
    'click here', 'here', 'read more', 'more', 'link',
    'cliquez ici', 'ici', 'lire la suite', 'en savoir plus', 'lien',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'), $container->get('current_user'));
  }

  public function validate(mixed $node, Constraint $constraint): void {
    if (!$node instanceof NodeInterface || $node->bundle() !== 'news') {
      return;
    }
    $state = $node->get('moderation_state')->value;
    $this->checkUnit($node);

    if ($state === 'changes_requested' && trim((string) $node->getRevisionLogMessage()) === '') {
      $this->fail('revision_log', 'Explain what needs to change so the contributor can act on it.');
    }
    if (!in_array($state, self::FORWARD, TRUE)) {
      return;
    }
    $this->checkSeparation($node, $state);
    $this->checkMetadata($node);
    $this->checkBody($node);
  }

  /**
   * Keeps contributors and approvers inside their own unit.
   */
  private function checkUnit(NodeInterface $node): void {
    if ($this->currentUser->hasPermission('work across all units')) {
      return;
    }
    $unit = NewsroomHooks::userUnit($this->currentUser);
    if (!$unit || $unit !== (int) $node->get('field_unit')->target_id) {
      $this->fail('field_unit', 'You can only save news for your own unit.');
    }
  }

  /**
   * The person who submitted a change cannot also approve it.
   */
  private function checkSeparation(NodeInterface $node, string $state): void {
    if ($state !== 'editorial_review' || $node->isNew()) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $vid = $storage->getLatestTranslationAffectedRevisionId($node->id(), $node->language()->getId()) ?? $storage->getLatestRevisionId($node->id());
    $latest = $storage->loadRevision($vid);
    if ($latest && (int) $latest->getRevisionUserId() === (int) $this->currentUser->id()) {
      $this->fail('moderation_state', 'You submitted this change, so someone else in your unit has to approve it.');
    }
  }

  private function checkMetadata(NodeInterface $node): void {
    $this->checkLength('title', (string) $node->getTitle(), 50, 60, 'The page title');
    $this->checkLength('field_meta_description', (string) $node->get('field_meta_description')->value, 120, 155, 'The meta description');

    $keywords = [];
    foreach ($node->get('field_keywords') as $item) {
      $keywords[] = trim((string) $item->value);
    }
    $count = count(array_filter($keywords));
    if ($count < 3 || $count > 5) {
      $this->fail('field_keywords', 'Add 3 to 5 keywords. You have @count.', ['@count' => $count]);
    }
    $required = [
      'field_tier' => 'Choose the main audience.',
      'field_topic' => 'Choose a topic.',
      'field_lead' => 'Write a lead paragraph.',
      'field_content_owner' => 'Name the content owner.',
      'field_review_date' => 'Set a review date.',
    ];
    foreach ($required as $field => $message) {
      if ($node->get($field)->isEmpty()) {
        $this->fail($field, $message);
      }
    }
    $review = $node->get('field_review_date')->value;
    if ($review && $review > date('Y-m-d', strtotime('+24 months'))) {
      $this->fail('field_review_date', 'The review date can be at most 24 months away.');
    }
    if (!$node->get('field_translation_requested')->value) {
      $this->fail('field_translation_requested', 'Confirm that the French translation has been requested.');
    }
  }

  private function checkBody(NodeInterface $node): void {
    if ($node->get('body')->isEmpty()) {
      $this->fail('body', 'Write the article text.');
      return;
    }
    $xpath = new \DOMXPath(Html::load($node->get('body')->value));
    $level = 1;
    foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $heading) {
      $next = (int) substr($heading->nodeName, 1);
      if ($next === 1) {
        $this->fail('body', 'The page title is the only main heading. Change "@text" to Heading 2.', ['@text' => trim($heading->textContent)]);
      }
      elseif ($next > $level + 1) {
        $this->fail('body', 'The heading "@text" skips a level.', ['@text' => trim($heading->textContent)]);
      }
      $level = $next;
    }
    foreach ($xpath->query('//a') as $link) {
      $text = trim($link->textContent);
      if (in_array(mb_strtolower(rtrim($text, '.…')), self::VAGUE_LINKS, TRUE)) {
        $this->fail('body', 'The link "@text" does not say where it goes. Use the title of the destination page.', ['@text' => $text]);
      }
    }
  }

  private function checkLength(string $path, string $value, int $min, int $max, string $label): void {
    $length = mb_strlen(trim($value));
    if ($length < $min || $length > $max) {
      $this->fail($path, '@label needs @min to @max characters. It has @length.', [
        '@label' => $label,
        '@min' => $min,
        '@max' => $max,
        '@length' => $length,
      ]);
    }
  }

  private function fail(string $path, string $message, array $arguments = []): void {
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    $this->context->buildViolation((string) t($message, $arguments))->atPath($path)->addViolation();
  }

}
