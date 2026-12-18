<?php

/**
 * @file
 * Builds the content type, workflow, roles, languages and views.
 *
 * Run once on a fresh site: drush php:script 1-structure.php
 */

use Drupal\block\Entity\Block;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\editor\Entity\Editor;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\image\Entity\ImageStyle;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\search\Entity\SearchPage;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;
use Drupal\workflows\Entity\Workflow;

$etm = \Drupal::entityTypeManager();

// Languages. English has no prefix, French lives under /fr.
if (!ConfigurableLanguage::load('fr')) {
  ConfigurableLanguage::createFromLangcode('fr')->save();
}
\Drupal::configFactory()->getEditable('language.negotiation')
  ->set('url.prefixes', ['en' => '', 'fr' => 'fr'])->save();

// Vocabularies.
foreach (['topics' => 'Topics', 'units' => 'Units'] as $vid => $name) {
  Vocabulary::create(['vid' => $vid, 'name' => $name])->save();
}

// Text format: only the elements an article needs.
FilterFormat::create([
  'format' => 'article',
  'name' => 'Article',
  'filters' => [
    'filter_html' => [
      'id' => 'filter_html', 'provider' => 'filter', 'status' => TRUE, 'weight' => -10,
      'settings' => [
        'allowed_html' => '<p> <br> <strong> <em> <a href hreflang> <ul> <ol start> <li> <blockquote> <h2> <h3>',
        'filter_html_help' => FALSE, 'filter_html_nofollow' => FALSE,
      ],
    ],
  ],
])->save();
Editor::create([
  'format' => 'article',
  'editor' => 'ckeditor5',
  'settings' => [
    'toolbar' => ['items' => ['heading', '|', 'bold', 'italic', 'link', '|', 'bulletedList', 'numberedList', 'blockQuote', '|', 'undo', 'redo']],
    'plugins' => [
      'ckeditor5_heading' => ['enabled_headings' => ['heading2', 'heading3']],
      'ckeditor5_list' => ['properties' => ['reversed' => FALSE, 'startIndex' => TRUE, 'styles' => FALSE], 'multiBlock' => TRUE],
    ],
  ],
  'image_upload' => ['status' => FALSE],
])->save();

// News content type.
NodeType::create([
  'type' => 'news', 'name' => 'News article',
  'description' => 'Dated public communication, such as a press release or announcement.',
  'new_revision' => TRUE, 'display_submitted' => FALSE, 'preview_mode' => 1,
])->save();

$field = function (string $entity, string $bundle, string $name, string $type, string $label, array $o = []): void {
  if (!FieldStorageConfig::loadByName($entity, $name)) {
    FieldStorageConfig::create([
      'entity_type' => $entity, 'field_name' => $name, 'type' => $type,
      'cardinality' => $o['cardinality'] ?? 1, 'settings' => $o['storage'] ?? [],
    ])->save();
  }
  FieldConfig::create([
    'entity_type' => $entity, 'bundle' => $bundle, 'field_name' => $name, 'label' => $label,
    'description' => $o['help'] ?? '', 'settings' => $o['settings'] ?? [],
    'required' => $o['required'] ?? FALSE, 'translatable' => $o['translatable'] ?? FALSE,
  ])->save();
};
$terms = fn(string $vid) => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => [$vid => $vid]]];

$field('node', 'news', 'field_kind', 'list_string', 'Type', [
  'required' => TRUE,
  'storage' => ['allowed_values' => ['news' => 'News', 'press' => 'Press release', 'notice' => 'Service notice']],
]);
$field('node', 'news', 'field_lead', 'string_long', 'Lead paragraph', ['translatable' => TRUE, 'help' => 'Two or three sentences: what happened and who it matters to.']);
$field('node', 'news', 'field_image', 'image', 'Main image', [
  'translatable' => TRUE,
  'storage' => ['uri_scheme' => 'public'],
  'settings' => [
    'file_extensions' => 'png jpg jpeg webp', 'file_directory' => 'news', 'max_filesize' => '8 MB',
    'alt_field' => TRUE, 'alt_field_required' => TRUE, 'title_field' => FALSE, 'min_resolution' => '1200x675',
  ],
]);
$field('node', 'news', 'field_image_credit', 'link', 'Photo credit', ['settings' => ['title' => 2, 'link_type' => 16], 'help' => 'Who took the photo and its licence, with a link to the source.']);
$field('node', 'news', 'body', 'text_long', 'Article text', ['translatable' => TRUE, 'settings' => ['allowed_formats' => ['article']]]);
$field('node', 'news', 'field_topic', 'entity_reference', 'Topic', ['storage' => ['target_type' => 'taxonomy_term'], 'settings' => $terms('topics')]);
$field('node', 'news', 'field_unit', 'entity_reference', 'Unit', ['required' => TRUE, 'storage' => ['target_type' => 'taxonomy_term'], 'settings' => $terms('units')]);
$field('node', 'news', 'field_meta_description', 'string', 'Meta description', ['translatable' => TRUE, 'storage' => ['max_length' => 255], 'help' => '120 to 155 characters: one sentence on what the reader will find.']);
$field('node', 'news', 'field_keywords', 'string', 'Keywords', ['translatable' => TRUE, 'cardinality' => 5, 'storage' => ['max_length' => 60], 'help' => '3 to 5 terms, in the words your readers use.']);
$field('node', 'news', 'field_tier', 'list_string', 'Main audience', ['storage' => ['allowed_values' => ['1' => 'Tier 1', '2' => 'Tier 2', '3' => 'Tier 3']]]);
$field('node', 'news', 'field_content_owner', 'entity_reference', 'Content owner', [
  'storage' => ['target_type' => 'user'],
  'settings' => ['handler' => 'default:user', 'handler_settings' => ['include_anonymous' => FALSE]],
]);
$field('node', 'news', 'field_review_date', 'datetime', 'Review date', ['storage' => ['datetime_type' => 'date'], 'help' => 'At most 24 months from now. Never shown to the public.']);
$field('node', 'news', 'field_translation_requested', 'boolean', 'French translation requested', ['settings' => ['on_label' => 'Yes', 'off_label' => 'No']]);
$field('user', 'user', 'field_unit', 'entity_reference', 'Unit', ['storage' => ['target_type' => 'taxonomy_term'], 'settings' => $terms('units')]);

// Edit form, in the order an editor writes.
$form = EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'news', 'mode' => 'default', 'status' => TRUE]);
$widgets = [
  'title' => ['string_textfield', ['size' => 70]],
  'field_kind' => ['options_select', []],
  'field_lead' => ['string_textarea', ['rows' => 3]],
  'field_image' => ['image_image', ['preview_image_style' => 'news_card', 'progress_indicator' => 'throbber']],
  'field_image_credit' => ['link_default', []],
  'body' => ['text_textarea', ['rows' => 14]],
  'field_topic' => ['options_select', []],
  'field_unit' => ['options_select', []],
  'field_meta_description' => ['string_textfield', ['size' => 90]],
  'field_keywords' => ['string_textfield', ['size' => 40]],
  'field_tier' => ['options_select', []],
  'field_content_owner' => ['entity_reference_autocomplete', ['match_operator' => 'CONTAINS', 'match_limit' => 10, 'size' => 40]],
  'field_review_date' => ['datetime_default', []],
  'field_translation_requested' => ['boolean_checkbox', ['display_label' => TRUE]],
  'langcode' => ['language_select', ['include_locked' => FALSE]],
];

// Image styles.
foreach (['news_small' => [400, 225], 'news_card' => [800, 450], 'news_lead' => [1600, 900]] as $name => [$width, $height]) {
  $style = ImageStyle::create(['name' => $name, 'label' => $name]);
  $style->addImageEffect(['id' => 'image_scale_and_crop', 'data' => ['width' => $width, 'height' => $height, 'anchor' => 'center-center'], 'weight' => 1]);
  $style->addImageEffect(['id' => 'image_convert', 'data' => ['extension' => 'webp'], 'weight' => 2]);
  $style->save();
}
$weight = 0;
foreach ($widgets as $name => [$type, $settings]) {
  $form->setComponent($name, ['type' => $type, 'settings' => $settings, 'weight' => $weight++, 'region' => 'content']);
}
$form->setComponent('moderation_state', ['type' => 'moderation_state_default', 'weight' => 90, 'region' => 'content']);
foreach (['uid', 'created', 'promote'] as $hidden) {
  $form->removeComponent($hidden);
}
$form->save();

// View modes. Templates read the fields directly, so displays stay minimal.
foreach (['lead' => 'Lead story', 'list' => 'News list', 'headline' => 'Headline'] as $mode => $label) {
  EntityViewMode::create(['id' => "node.$mode", 'targetEntityType' => 'node', 'label' => $label, 'status' => TRUE])->save();
}
foreach (['default', 'teaser', 'lead', 'list', 'headline'] as $mode) {
  $display = EntityViewDisplay::load("node.news.$mode")
    ?? EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => 'news', 'mode' => $mode, 'status' => TRUE]);
  foreach (array_keys($display->getComponents()) as $component) {
    $display->removeComponent($component);
  }
  $display->setComponent('field_lead', ['type' => 'basic_string', 'label' => 'hidden', 'weight' => 0]);
  if ($mode === 'default') {
    $display->setComponent('body', ['type' => 'text_default', 'label' => 'hidden', 'weight' => 1]);
    $display->setComponent('content_moderation_control', ['weight' => -20]);
  }
  $display->save();
}

// Workflow.
$states = [
  'draft' => ['Draft', FALSE, FALSE],
  'unit_review' => ['Unit approval', FALSE, FALSE],
  'editorial_review' => ['Editorial review', FALSE, FALSE],
  'changes_requested' => ['Changes requested', FALSE, FALSE],
  'published' => ['Published', TRUE, TRUE],
  'archived' => ['Archived', FALSE, TRUE],
];
$transitions = [
  'create_new_draft' => ['Save as draft', ['draft', 'changes_requested', 'published'], 'draft'],
  'submit' => ['Submit for unit approval', ['draft', 'changes_requested'], 'unit_review'],
  'approve_unit' => ['Approve for the unit', ['unit_review'], 'editorial_review'],
  'return_unit' => ['Ask for changes (unit)', ['unit_review'], 'changes_requested'],
  'return_editorial' => ['Ask for changes (editorial)', ['editorial_review'], 'changes_requested'],
  'publish' => ['Publish', ['editorial_review', 'published'], 'published'],
  'archive' => ['Archive', ['published'], 'archived'],
  'restore' => ['Restore from archive', ['archived'], 'published'],
];
$settings = ['states' => [], 'transitions' => [], 'entity_types' => ['node' => ['news']], 'default_moderation_state' => 'draft'];
$i = 0;
foreach ($states as $id => [$label, $published, $default]) {
  $settings['states'][$id] = ['label' => $label, 'published' => $published, 'default_revision' => $default, 'weight' => $i++];
}
foreach ($transitions as $id => [$label, $from, $to]) {
  $settings['transitions'][$id] = ['label' => $label, 'from' => $from, 'to' => $to, 'weight' => $i++];
}
Workflow::create(['id' => 'editorial', 'label' => 'Editorial', 'type' => 'content_moderation', 'type_settings' => $settings])->save();

// Translation settings.
foreach ([['node', 'news'], ['taxonomy_term', 'topics'], ['taxonomy_term', 'units'], ['menu_link_content', 'menu_link_content']] as [$type, $bundle]) {
  ContentLanguageSettings::loadByEntityTypeBundle($type, $bundle)
    ->setDefaultLangcode('en')->setLanguageAlterable(FALSE)
    ->setThirdPartySetting('content_translation', 'enabled', TRUE)->save();
}

// Roles. Nobody but the site owner account bypasses the workflow.
$t = fn(string ...$ids) => array_map(fn($id) => "use editorial transition $id", $ids);
$editor = [
  'access content', 'access content overview', 'access newsroom dashboard', 'view the administration theme', 'access toolbar', 'access administration pages',
  'create news content', 'edit any news content', 'view any unpublished content', 'view latest version',
  'view news revisions', 'use text format article', 'create content translations', 'update content translations', 'translate news node',
];
$roles = [
  'contributor' => ['Contributor', array_merge($editor, $t('create_new_draft', 'submit'))],
  'unit_approver' => ['Unit approver', array_merge($editor, $t('create_new_draft', 'submit', 'approve_unit', 'return_unit'))],
  'content_manager' => ['Content manager', array_merge($editor, $t('create_new_draft', 'submit', 'return_editorial', 'publish', 'archive', 'restore'), [
    'work across all units', 'view newsroom audit trail', 'revert news revisions', 'edit terms in topics', 'create terms in topics',
  ])],
  'web_admin' => ['Web administrator', [
    'access content', 'access newsroom dashboard', 'view the administration theme', 'access toolbar', 'access administration pages',
    'administer menu', 'administer taxonomy', 'administer users', 'administer url aliases', 'access site reports', 'administer languages',
    'view any unpublished content', 'view latest version', 'view news revisions', 'view newsroom audit trail', 'delete any news content',
  ]],
];
$known = array_keys(\Drupal::service('user.permissions')->getPermissions());
foreach ($roles as $id => [$label, $permissions]) {
  if ($missing = array_diff($permissions, $known)) {
    print "Skipped unknown permissions for $id: " . implode(', ', $missing) . "\n";
  }
  $role = Role::create(['id' => $id, 'label' => $label]);
  array_map([$role, 'grantPermission'], array_intersect($permissions, $known));
  $role->save();
}
foreach (['anonymous', 'authenticated'] as $id) {
  $role = Role::load($id);
  foreach (['access content', 'search content', 'view media'] as $permission) {
    if (in_array($permission, $known, TRUE)) {
      $role->grantPermission($permission);
    }
  }
  $role->save();
}

// Views.
$filter = fn(string $id, string $table, string $plugin, array $more = []) => [
  'id' => $id, 'table' => $table, 'field' => $id, 'plugin_id' => $plugin, 'relationship' => 'none', 'group_type' => 'group',
  'operator' => '=', 'value' => '1', 'group' => 1, 'exposed' => FALSE,
] + [];
$data = 'node_field_data';
$base = [
  'status' => $filter('status', $data, 'boolean'),
  'type' => ['operator' => 'in', 'value' => ['news' => 'news']] + $filter('type', $data, 'bundle'),
  'default_langcode' => $filter('default_langcode', $data, 'boolean'),
];
$age = fn(string $operator) => ['created' => ['operator' => $operator, 'value' => ['min' => '', 'max' => '', 'value' => '-24 months', 'type' => 'offset']] + $filter('created', $data, 'date')];
$exposed = fn(string $label, string $id) => ['exposed' => TRUE, 'expose' => [
  'operator_id' => $id . '_op', 'label' => $label, 'description' => '', 'use_operator' => FALSE, 'operator' => $id . '_op',
  'identifier' => $id, 'required' => FALSE, 'remember' => FALSE, 'multiple' => FALSE, 'reduce' => FALSE,
]];
$browse = [
  'field_topic_target_id' => ['operator' => 'or', 'value' => [], 'vid' => 'topics', 'type' => 'select', 'hierarchy' => FALSE, 'limit' => TRUE, 'error_message' => TRUE]
    + $exposed('Topic', 'topic') + $filter('field_topic_target_id', 'node__field_topic', 'taxonomy_index_tid'),
  'field_kind_value' => ['operator' => 'or', 'value' => []] + $exposed('Type', 'kind') + $filter('field_kind_value', 'node__field_kind', 'list_field'),
];
$row = fn(string $mode) => ['type' => 'entity:node', 'options' => ['view_mode' => $mode]];
$pager = fn(string $type, int $count) => ['type' => $type, 'options' => ['items_per_page' => $count, 'offset' => 0] + ($type === 'full' ? ['pagination_heading_level' => 'h2'] : [])];
$display = fn(string $id, string $plugin, string $title, array $options, int $position) => [
  'id' => $id, 'display_plugin' => $plugin, 'display_title' => $title, 'position' => $position, 'display_options' => $options,
];
$column = fn(string $id, string $table, string $plugin, string $label, array $more) => $more + [
  'id' => $id, 'table' => $table, 'field' => $id, 'plugin_id' => $plugin, 'relationship' => 'none', 'label' => $label, 'exclude' => FALSE,
];
View::create([
  'id' => 'news', 'label' => 'News', 'module' => 'views', 'base_table' => $data, 'base_field' => 'nid',
  'display' => [
    'default' => $display('default', 'default', 'Default', [
      'title' => 'News',
      'access' => ['type' => 'perm', 'options' => ['perm' => 'access content']],
      'cache' => ['type' => 'tag', 'options' => []],
      'query' => ['type' => 'views_query', 'options' => []],
      'rendering_language' => '***LANGUAGE_language_interface***',
      'exposed_form' => ['type' => 'basic', 'options' => ['submit_button' => 'Filter', 'reset_button' => FALSE]],
      'pager' => $pager('some', 6), 'style' => ['type' => 'default'], 'row' => $row('teaser'),
      'filters' => $base,
      'sorts' => ['created' => ['id' => 'created', 'table' => $data, 'field' => 'created', 'plugin_id' => 'date', 'relationship' => 'none', 'order' => 'DESC', 'granularity' => 'second']],
      'empty' => ['area_text_custom' => ['id' => 'area_text_custom', 'table' => 'views', 'field' => 'area_text_custom', 'plugin_id' => 'text_custom', 'empty' => TRUE, 'content' => 'No news matches these filters. Choose another topic or type.']],
    ], 0),
    'page_news' => $display('page_news', 'page', 'News page', [
      'path' => 'news',
      'defaults' => ['filters' => FALSE, 'filter_groups' => FALSE, 'pager' => FALSE, 'row' => FALSE, 'style' => FALSE],
      'filters' => $base + $age('>') + $browse, 'pager' => $pager('full', 10), 'row' => $row('list'), 'style' => ['type' => 'default'],
    ], 3),
    'page_topic' => $display('page_topic', 'page', 'Topic page', [
      'path' => 'taxonomy/term/%',
      'defaults' => ['filters' => FALSE, 'filter_groups' => FALSE, 'pager' => FALSE, 'row' => FALSE, 'style' => FALSE, 'arguments' => FALSE],
      'filters' => $base, 'pager' => $pager('full', 12), 'row' => $row('list'), 'style' => ['type' => 'default'],
      'arguments' => ['tid' => [
        'id' => 'tid', 'table' => 'taxonomy_index', 'field' => 'tid', 'plugin_id' => 'taxonomy_index_tid', 'relationship' => 'none',
        'default_action' => 'not found', 'title_enable' => TRUE, 'title' => '{{ arguments.tid }}', 'specify_validation' => TRUE,
        'validate' => ['type' => 'entity:taxonomy_term', 'fail' => 'not found'],
        'validate_options' => ['bundles' => ['topics' => 'topics'], 'access' => TRUE, 'operation' => 'view', 'multiple' => 0],
        'break_phrase' => FALSE, 'add_table' => FALSE, 'require_value' => FALSE, 'reduce_duplicates' => FALSE,
      ]],
    ], 5),
    'page_archive' => $display('page_archive', 'page', 'Archive page', [
      'path' => 'news/archive', 'title' => 'News archive',
      'defaults' => ['title' => FALSE, 'filters' => FALSE, 'filter_groups' => FALSE, 'pager' => FALSE, 'row' => FALSE, 'style' => FALSE, 'fields' => FALSE, 'sorts' => FALSE],
      'filters' => $base + $age('<='), 'pager' => $pager('full', 25), 'row' => ['type' => 'fields'], 'sorts' => [],
      'style' => ['type' => 'table', 'options' => [
        'columns' => ['title' => 'title', 'created' => 'created', 'field_topic' => 'field_topic'], 'default' => 'created', 'order' => 'desc', 'sticky' => FALSE, 'caption' => '',
        'info' => ['title' => ['sortable' => TRUE, 'default_sort_order' => 'asc'], 'created' => ['sortable' => TRUE, 'default_sort_order' => 'desc'], 'field_topic' => ['sortable' => TRUE, 'default_sort_order' => 'asc']],
      ]],
      'fields' => [
        'title' => $column('title', $data, 'field', 'Title', ['type' => 'string', 'settings' => ['link_to_entity' => TRUE], 'entity_type' => 'node', 'entity_field' => 'title']),
        'created' => $column('created', $data, 'field', 'Date', ['type' => 'timestamp', 'settings' => ['date_format' => 'custom', 'custom_date_format' => 'j F Y', 'timezone' => ''], 'entity_type' => 'node', 'entity_field' => 'created']),
        'field_topic' => $column('field_topic', 'node__field_topic', 'field', 'Topic', ['type' => 'entity_reference_label', 'settings' => ['link' => FALSE]]),
      ],
    ], 4),
  ],
])->save();

// Clean URLs in both languages.
\Drupal::configFactory()->getEditable('pathauto.settings')->set('transliterate', TRUE)->set('reduce_ascii', FALSE)->set('case', TRUE)->set('separator', '-')->set('ignore_words', '')->set('max_length', 120)->set('max_component_length', 120)->save();
foreach (['en' => 'news', 'fr' => 'actualites'] as $langcode => $prefix) {
  $pattern = PathautoPattern::create(['id' => "news_$langcode", 'label' => "News $langcode", 'type' => 'canonical_entities:node', 'pattern' => "/$prefix/[node:title]", 'weight' => 0]);
  $pattern->addSelectionCondition(['id' => 'entity_bundle:node', 'bundles' => ['news' => 'news'], 'negate' => FALSE, 'context_mapping' => ['node' => 'node']]);
  $pattern->addSelectionCondition(['id' => 'language', 'langcodes' => [$langcode => $langcode], 'negate' => FALSE, 'context_mapping' => ['language' => 'node:langcode:language']]);
  $pattern->addRelationship('node:langcode:language', t('Language'));
  $pattern->save();
}
foreach (['en' => 'topics', 'fr' => 'themes'] as $langcode => $prefix) {
  $pattern = PathautoPattern::create(['id' => "topics_$langcode", 'label' => "Topics $langcode", 'type' => 'canonical_entities:taxonomy_term', 'pattern' => "/$prefix/[term:name]", 'weight' => 0]);
  $pattern->addSelectionCondition(['id' => 'entity_bundle:taxonomy_term', 'bundles' => ['topics' => 'topics'], 'negate' => FALSE, 'context_mapping' => ['taxonomy_term' => 'taxonomy_term']]);
  $pattern->addSelectionCondition(['id' => 'language', 'langcodes' => [$langcode => $langcode], 'negate' => FALSE, 'context_mapping' => ['language' => 'taxonomy_term:langcode:language']]);
  $pattern->addRelationship('taxonomy_term:langcode:language', t('Language'));
  $pattern->save();
}
foreach (['/news' => '/actualites', '/news/archive' => '/actualites/archives', '/home' => '/accueil'] as $path => $alias) {
  PathAlias::create(['path' => $path, 'alias' => $alias, 'langcode' => 'fr'])->save();
}

// Menu, managed by the web administrator. Topics are added with the content.
foreach ([['All news', 'Toutes les actualités', '/news', -10], ['Archive', 'Archives', '/news/archive', 10]] as [$en, $fr, $uri, $weight]) {
  $link = MenuLinkContent::create(['title' => $en, 'link' => ['uri' => "internal:$uri"], 'menu_name' => 'main', 'weight' => $weight, 'langcode' => 'en']);
  $link->save();
  $link->addTranslation('fr', ['title' => $fr])->save();
}

// Search.
SearchPage::load('node_search')->set('label', 'News')->set('path', 'news')->save();
\Drupal::configFactory()->getEditable('search.settings')->set('default_page', 'node_search')->save();

// Theme and blocks.
\Drupal::service('theme_installer')->install(['claro', 'newsroom_theme']);
\Drupal::configFactory()->getEditable('system.theme')->set('default', 'newsroom_theme')->set('admin', 'claro')->save();
\Drupal::configFactory()->getEditable('node.settings')->set('use_admin_theme', TRUE)->save();
foreach ($etm->getStorage('block')->loadByProperties(['theme' => 'newsroom_theme']) as $block) {
  $block->delete();
}
$blocks = [
  ['nt_menu', 'system_menu_block:main', 'sections', ['label' => 'Main navigation', 'label_display' => '0', 'level' => 1, 'depth' => 1]],
  ['nt_language', 'language_block:language_interface', 'header', ['label' => 'Language', 'label_display' => '0']],
  ['nt_search', 'search_form_block', 'header', ['label' => 'Search', 'label_display' => '0', 'page_id' => 'node_search']],
  ['nt_messages', 'system_messages_block', 'content', ['label_display' => '0']],
  ['nt_title', 'page_title_block', 'content', ['label_display' => '0']],
  ['nt_tabs', 'local_tasks_block', 'content', ['label_display' => '0', 'primary' => TRUE, 'secondary' => FALSE]],
  ['nt_footer', 'system_menu_block:main', 'footer', ['label' => 'Topics', 'label_display' => '0', 'level' => 1, 'depth' => 1]],
  ['nt_content', 'system_main_block', 'content', ['label_display' => '0']],
];
foreach ($blocks as $i => [$id, $plugin, $region, $config]) {
  Block::create(['id' => $id, 'theme' => 'newsroom_theme', 'plugin' => $plugin, 'region' => $region, 'weight' => $i, 'settings' => $config])->save();
}

// Metadata and structured data.
$tags = \Drupal::configFactory()->getEditable('metatag.metatag_defaults.global');
$tags->set('tags', ['title' => '[site:name] - [current-page:title]', 'canonical_url' => '[current-page:url]'] + ($tags->get('tags') ?? []))->save();
$etm->getStorage('metatag_defaults')->create(['id' => 'node__news', 'label' => 'Content: News article', 'tags' => [
  'title' => '[site:name] - [node:title]',
  'description' => '[node:field_meta_description]',
  'canonical_url' => '[node:url]',
  'schema_article_type' => 'NewsArticle',
  'schema_article_headline' => '[node:title]',
  'schema_article_description' => '[node:field_meta_description]',
  'schema_article_date_published' => '[node:created:html_datetime]',
  'schema_article_date_modified' => '[node:changed:html_datetime]',
  'schema_article_main_entity_of_page' => '[node:url]',
]])->save();

// Site settings.
$config = \Drupal::configFactory();
$config->getEditable('system.site')->set('name', 'Meridian Postal Network')->set('slogan', '')->set('mail', 'newsroom@example.com')->set('page.front', '/home')->save();
$config->getEditable('user.settings')->set('register', 'admin_only')->save();
$config->getEditable('system.performance')->set('css.preprocess', TRUE)->set('js.preprocess', TRUE)->set('cache.page.max_age', 300)->save();
$config->getEditable('system.logging')->set('error_level', 'hide')->save();
$config->getEditable('system.date')->set('timezone.default', 'UTC')->save();

// Sitemap: news only.
$generator = \Drupal::service('simple_sitemap.entity_manager');
$generator->enableEntityType('node')->setBundleSettings('node', 'news', ['index' => TRUE, 'priority' => 0.5, 'changefreq' => 'weekly']);

// French labels for configuration.
$fr = \Drupal::service('language.config_factory_override');
$override = function (string $name, array $values) use ($fr): void {
  $o = $fr->getOverride('fr', $name);
  foreach ($values as $key => $value) {
    $o->set($key, $value);
  }
  $o->save();
};
$override('views.view.news', [
  'display.default.display_options.title' => 'Actualités',
  'display.default.display_options.exposed_form.options.submit_button' => 'Filtrer',
  'display.default.display_options.empty.area_text_custom.content' => 'Aucune actualité ne correspond à ces filtres. Choisissez un autre thème ou un autre type.',
  'display.page_news.display_options.filters.field_topic_target_id.expose.label' => 'Thème',
  'display.page_news.display_options.filters.field_kind_value.expose.label' => 'Type',
  'display.page_archive.display_options.title' => 'Archives des actualités',
  'display.page_archive.display_options.fields.title.label' => 'Titre',
  'display.page_archive.display_options.fields.created.label' => 'Date',
  'display.page_archive.display_options.fields.field_topic.label' => 'Thème',
]);
$override('field.storage.node.field_kind', ['settings.allowed_values' => [['label' => 'Actualité'], ['label' => 'Communiqué de presse'], ['label' => 'Avis de service']]]);

drupal_flush_all_caches();
print "Structure ready.\n";
