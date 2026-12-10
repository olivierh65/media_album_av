<?php

namespace Drupal\media_album_av_phash\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Batch-computes perceptual hashes for image medias.
 *
 * Hashing is done from the medium derivative (~10 ms/image once the
 * derivative exists). Missing derivatives are generated when requested
 * (one-time cost per image, S3-aware via media_album_s3 when present).
 */
class PerceptualHashBatchForm extends FormBase {

  /**
   * The perceptual hash service.
   *
   * @var \Drupal\media_album_av_phash\Service\PerceptualHashService
   */
  protected $hashService;

  /**
   * Constructs a PerceptualHashBatchForm.
   */
  public function __construct(PerceptualHashService $hash_service) {
    $this->hashService = $hash_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('media_album_av_phash.hash'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_phash_batch_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    if (!$this->hashService->isAvailable()) {
      $form['unavailable'] = [
        '#markup' => $this->t('La librairie intervention/imagehash est absente (composer require intervention/imagehash).'),
      ];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['back_to_dashboard'] = [
        '#type' => 'link',
        '#title' => $this->t('Retour au dashboard'),
        '#url' => \Drupal\Core\Url::fromRoute('media_album_av.dashboard'),
        '#attributes' => ['class' => ['button']],
      ];
      return $form;
    }
    $bundles = ['' => $this->t('Tous les bundles image')];
    foreach ($this->hashService->imageBundles() as $bundle) {
      $bundles[$bundle] = $bundle;
    }
    $form['bundle'] = [
      '#type' => 'select',
      '#title' => $this->t('Bundle média'),
      '#options' => $bundles,
      '#default_value' => '',
    ];
    $form['only_missing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Seulement les médias sans empreinte'),
      '#default_value' => TRUE,
    ];
    $form['generate_derivatives'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Générer le dérivé medium si absent (coût unique par image)'),
      '#default_value' => TRUE,
      '#description' => $this->t("Le hash est calculé depuis le dérivé medium. Sans génération, seuls les médias dont le dérivé existe déjà sont traités."),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['back_to_dashboard'] = [
      '#type' => 'link',
      '#title' => $this->t('Retour au dashboard'),
      '#url' => \Drupal\Core\Url::fromRoute('media_album_av.dashboard'),
      '#attributes' => ['class' => ['button']],
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Calculer les empreintes'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $bundle = (string) $form_state->getValue('bundle');
    $only_missing = (bool) $form_state->getValue('only_missing');
    $generate = (bool) $form_state->getValue('generate_derivatives');
    $query = \Drupal::entityQuery('media')->accessCheck(FALSE);
    if ($bundle !== '') {
      $bundles = [$bundle];
    }
    else {
      $bundles = $this->hashService->imageBundles();
    }
    $query->condition('bundle', $bundles, 'IN');
    $ids = array_values($query->execute());
    $operations = [];
    foreach (array_chunk($ids, 20) as $chunk) {
      $operations[] = [static::class . '::processChunk', [$chunk, $generate, $only_missing]];
    }
    $batch = [
      'title' => $this->t('Calcul des empreintes perceptuelles'),
      'operations' => $operations,
      'finished' => [static::class . '::processFinished'],
      'progressive' => TRUE,
      'file' => str_replace(\Drupal::root() . '/', '', __FILE__),
    ];
    batch_set($batch);
  }

  /**
   * Batch operation: hashes a chunk of medias.
   */
  public static function processChunk(array $ids, bool $generate, bool $only_missing, array &$context) {
    $context['results']['processed'] = $context['results']['processed'] ?? 0;
    $context['results']['hashed'] = $context['results']['hashed'] ?? 0;
    $context['results']['skipped'] = $context['results']['skipped'] ?? 0;
    $context['results']['errors'] = $context['results']['errors'] ?? 0;
    /** @var \Drupal\media_album_av_phash\Service\PerceptualHashService $service */
    $service = \Drupal::service('media_album_av_phash.hash');
    $storage = \Drupal::entityTypeManager()->getStorage('media');
    foreach ($ids as $mid) {
      $context['results']['processed']++;
      try {
        $media = $storage->load($mid);
        if (!$media) {
          $context['results']['errors']++;
          continue;
        }
        if ($only_missing && $service->getMediaHash($media) !== NULL) {
          $context['results']['skipped']++;
          continue;
        }
        $hash = $service->computeAndStore($media, $generate, FALSE);
        if ($hash !== NULL) {
          $context['results']['hashed']++;
        }
        else {
          $context['results']['skipped']++;
        }
      }
      catch (\Throwable $e) {
        $context['results']['errors']++;
        \Drupal::logger('media_album_av_phash')->warning('Hash batch failed for media @mid: @msg', [
          '@mid' => $mid,
          '@msg' => $e->getMessage(),
        ]);
      }
    }
    $context['message'] = t('@processed médias traités…', ['@processed' => $context['results']['processed']]);
  }

  /**
   * Batch finished callback.
   */
  public static function processFinished($success, $results, $operations) {
    if ($success) {
      \Drupal::messenger()->addStatus(t('Empreintes perceptuelles : @hashed calculées, @skipped ignorées, @errors erreurs (sur @processed traités).', [
        '@hashed' => $results['hashed'] ?? 0,
        '@skipped' => $results['skipped'] ?? 0,
        '@errors' => $results['errors'] ?? 0,
        '@processed' => $results['processed'] ?? 0,
      ]));
    }
    else {
      \Drupal::messenger()->addError(t("Le calcul des empreintes a échoué ou a été interrompu."));
    }
  }

}
