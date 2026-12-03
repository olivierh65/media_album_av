<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\Field\FieldType;

use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\TypedData\DataDefinition;

/**
 * Field type for media reference with per-album access control.
 *
 * @FieldType(
 *   id = "media_album_media_reference",
 *   label = @Translation("Media Album Media Reference"),
 *   description = @Translation("Entity reference to media with per-album access roles/users."),
 *   category = @Translation("Reference"),
 *   default_widget = "media_album_media_reference_widget",
 *   default_formatter = "entity_reference_label",
 *   list_class = "\Drupal\Core\Field\EntityReferenceFieldItemList",
 *   constraints = {
 *     "EntityReference" = {}
 *   }
 * )
 */
class MediaAlbumMediaReference extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition) {
    $schema = parent::schema($field_definition);
    $schema['columns']['target_id']['type'] = 'int';
    $schema['columns']['target_id']['not null'] = FALSE;
    $schema['columns']['target_id']['description'] = 'The ID of the target entity.';

    // Additional columns for access control.
    $schema['columns']['allowed_roles'] = [
      'type' => 'text',
      'size' => 'medium',
      'not null' => FALSE,
      'description' => 'JSON array of role IDs allowed to view this media in this album.',
    ];
    $schema['columns']['allowed_users'] = [
      'type' => 'text',
      'size' => 'medium',
      'not null' => FALSE,
      'description' => 'JSON array of user IDs allowed to view this media in this album.',
    ];

    $schema['indexes'] = [
      'target_id' => ['target_id'],
    ];

    return $schema;
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty() {
    $value = $this->get('target_id')->getValue();
    return $value === NULL || $value === '' || $value === 0;
  }

  /**
   * {@inheritdoc}
   */
  protected function setTargetId($target_id) {
    parent::setTargetId($target_id);
    return $this;
  }

  /**
   * Get allowed roles as array.
   */
  public function getAllowedRoles(): array {
    $value = $this->get('allowed_roles')->getValue();
    if (empty($value)) {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Set allowed roles from array.
   */
  public function setAllowedRoles(array $roles): self {
    $this->set('allowed_roles', $roles ? json_encode($roles) : NULL);
    return $this;
  }

  /**
   * Get allowed users as array.
   */
  public function getAllowedUsers(): array {
    $value = $this->get('allowed_users')->getValue();
    if (empty($value)) {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Set allowed users from array.
   */
  public function setAllowedUsers(array $users): self {
    $this->set('allowed_users', $users ? json_encode($users) : NULL);
    return $this;
  }

  /**
   * Check if current user has access to this media in this album.
   */
  public function access(\Drupal\Core\Session\AccountInterface $account): bool {
    // Empty restrictions = public.
    $roles = $this->getAllowedRoles();
    $users = $this->getAllowedUsers();

    if (empty($roles) && empty($users)) {
      return TRUE;
    }

    // Check user IDs.
    if (!empty($users) && in_array($account->id(), $users, TRUE)) {
      return TRUE;
    }

    // Check roles.
    if (!empty($roles)) {
      $account_roles = $account->getRoles();
      foreach ($roles as $role) {
        if (in_array($role, $account_roles, TRUE)) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition) {
    $properties = parent::propertyDefinitions($field_definition);

    $properties['allowed_roles'] = DataDefinition::create('string')
      ->setLabel(t('Allowed roles'))
      ->setDescription('JSON array of role IDs allowed to view this media in this album.');

    $properties['allowed_users'] = DataDefinition::create('string')
      ->setLabel(t('Allowed users'))
      ->setDescription('JSON array of user IDs allowed to view this media in this album.');

    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public function onChange() {
    parent::onChange();
    // Ensure JSON encoding when values are set via setValue().
    $raw_roles = $this->get('allowed_roles')->getValue();
    if (is_array($raw_roles)) {
      $this->set('allowed_roles', json_encode($raw_roles));
    }
    $raw_users = $this->get('allowed_users')->getValue();
    if (is_array($raw_users)) {
      $this->set('allowed_users', json_encode($raw_users));
    }
  }
}