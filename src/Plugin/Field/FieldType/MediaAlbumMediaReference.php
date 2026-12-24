<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\Field\FieldType;

use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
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
 * )
 */
class MediaAlbumMediaReference extends EntityReferenceItem {

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition) {
    $schema = parent::schema($field_definition);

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
    // Per-album gallery visibility flag. Replaces the former global
    // gallery flag on the media entity (removed in update 10314): a
    // media can be hidden in one album while staying visible in
    // another.
    $schema['columns']['in_album_gallery'] = [
      'type' => 'int',
      'size' => 'tiny',
      'not null' => FALSE,
      'default' => 1,
      'description' => 'Whether this media is shown in this album gallery (1 = visible, 0 = hidden).',
    ];
    // Public visibility flag: TRUE exposes the media publicly in this album
    // (including anonymous), without requiring the linked roles/users or the
    // standard media view permission. FALSE/NULL keeps the standard rules.
    $schema['columns']['visu_public'] = [
      'type' => 'int',
      'size' => 'tiny',
      'not null' => FALSE,
      'default' => NULL,
      'description' => 'Whether this media is publicly visible in this album (1 = public, 0/NULL = standard rules).',
    ];

    return $schema;
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty() {
    return parent::isEmpty() && empty($this->getAllowedRoles()) && empty($this->getAllowedUsers()) && $this->isInAlbumGallery() && !$this->isVisuPublic();
  }

  /**
   * Whether this media is visible in this album's gallery.
   *
   * NULL (never set) means visible, preserving backward compatibility with
   * rows created before the column existed.
   */
  public function isInAlbumGallery(): bool {
    $value = $this->get('in_album_gallery')->getValue();
    if ($value === NULL || $value === '') {
      return TRUE;
    }
    return (bool) $value;
  }

  /**
   * Set the per-album gallery visibility flag.
   */
  public function setInAlbumGallery(bool $visible): self {
    $this->set('in_album_gallery', $visible ? 1 : 0);
    return $this;
  }

  /**
   * Whether this media is publicly visible in this album.
   *
   * TRUE means the media is exposed publicly (including anonymous) in this
   * album regardless of allowed_roles/allowed_users and standard media view
   * access. FALSE or NULL keeps the standard rules.
   */
  public function isVisuPublic(): bool {
    $value = $this->get('visu_public')->getValue();
    return $value !== NULL && $value !== '' && (bool) $value;
  }

  /**
   * Set the per-album public visibility flag.
   */
  public function setVisuPublic(bool $public): self {
    $this->set('visu_public', $public ? 1 : NULL);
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
    if ($this->isVisuPublic()) {
      return TRUE;
    }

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

    $properties['in_album_gallery'] = DataDefinition::create('boolean')
      ->setLabel(t('Show in album gallery'))
      ->setDescription('Whether this media is shown in this album gallery.');

    $properties['visu_public'] = DataDefinition::create('boolean')
      ->setLabel(t('Publicly visible'))
      ->setDescription('Whether this media is publicly visible in this album.');

    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public function setValue($values, $notify = TRUE) {
    // Normaliser target_id avant que le parent ne tente de l'écrire dans
    // la propriété 'entity' : un tableau (autocomplétion imbriquée, bouton
    // "add more", etc.) provoque "Value is not a valid entity."
    if (is_array($values) && array_key_exists('target_id', $values)) {
      $target_id = $values['target_id'];
      while (is_array($target_id) && isset($target_id['target_id'])) {
        $target_id = $target_id['target_id'];
      }
      if (is_array($target_id)) {
        $target_id = reset($target_id) ?: NULL;
        if (is_array($target_id) && isset($target_id['target_id'])) {
          $target_id = $target_id['target_id'];
        }
      }
      if ($target_id !== NULL && !is_scalar($target_id) && !($target_id instanceof \Drupal\Core\Entity\EntityInterface)) {
        $target_id = NULL;
      }
      $values['target_id'] = $target_id;
    }
    parent::setValue($values, $notify);
  }

  /**
   * {@inheritdoc}
   */
  public function onChange($property_name, $notify = TRUE) {
    parent::onChange($property_name, $notify);
    // Normalize array values to JSON strings before storage.
    foreach (['allowed_roles', 'allowed_users'] as $property) {
      $raw = $this->get($property)->getValue();
      if (is_array($raw)) {
        $this->set($property, $raw ? json_encode(array_values($raw)) : NULL, FALSE);
      }
    }
  }
}