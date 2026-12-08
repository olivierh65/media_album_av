<?php

namespace Drupal\media_album_av\Service;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Service for generating and validating secure HMAC tokens for file downloads.
 *
 * The token payload includes:
 * - render_id: unique identifier for this render.
 * - uid: user ID (stable across sessions).
 * - timestamp: generation time for expiration checking.
 * - nonce: random value, single-use (stored server-side, SEC-19).
 * - file: optional bound file target (SEC-14/15) — the token only validates
 *   for the exact ?file= value it was issued for.
 *
 * Legacy raw-HMAC tokens (no payload, no expiry) are rejected (SEC-18).
 */
class SecureTokenService {

  /**
   * Default token TTL in seconds (1 hour).
   */
  const DEFAULT_TOKEN_TTL = 3600;

  /**
   * Maximum accepted token TTL in seconds (24 hours).
   */
  const MAX_TOKEN_TTL = 86400;

  /**
   * The private key service.
   *
   * @var \Drupal\Core\PrivateKey
   */
  private PrivateKey $privateKey;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  private ConfigFactoryInterface $configFactory;

  /**
   * Expirable key/value store for used nonces.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface
   */
  private KeyValueExpirableFactoryInterface $keyValueExpirableFactory;

  /**
   * Lock backend guarding the nonce has()+setWithExpire() pair (v2-2).
   *
   * @var \Drupal\Core\Lock\LockBackendInterface
   */
  private LockBackendInterface $lock;

  /**
   * Constructs a SecureTokenService object.
   */
  public function __construct(PrivateKey $private_key, ConfigFactoryInterface $config_factory, KeyValueExpirableFactoryInterface $key_value_expirable_factory, LockBackendInterface $lock) {
    $this->privateKey = $private_key;
    $this->configFactory = $config_factory;
    $this->keyValueExpirableFactory = $key_value_expirable_factory;
    $this->lock = $lock;
  }

  /**
   * Gets the configured token TTL in seconds.
   *
   * @return int
   *   TTL clamped to [60, MAX_TOKEN_TTL].
   */
  public function getTokenTtl(): int {
    $ttl = (int) $this->configFactory->get('media_album_av.settings')->get('secure_token_ttl');
    if ($ttl <= 0) {
      $ttl = self::DEFAULT_TOKEN_TTL;
    }
    return max(60, min(self::MAX_TOKEN_TTL, $ttl));
  }

  /**
   * Generates a secure token for a given render ID and user.
   *
   * @param string $render_id
   *   Unique identifier for this render.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   * @param string|null $file
   *   Optional file target the token is bound to (exact ?file= value).
   *
   * @return string
   *   The generated token (base64 encoded JSON payload + HMAC).
   */
  public function generateToken(string $render_id, AccountInterface $account, ?string $file = NULL): string {
    $payload = [
      'rid' => $render_id,
      'uid' => $account->id(),
      'ts' => time(),
      'nonce' => Crypt::randomBytesBase64(16),
    ];
    if ($file !== NULL && $file !== '') {
      $payload['file'] = $file;
    }

    $payload_b64 = base64_encode(\Drupal\Component\Serialization\Json::encode($payload));
    $hmac = $this->calculateHmac($payload_b64);

    return $payload_b64 . '.' . $hmac;
  }

  /**
   * Validates a token from a request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request containing s_t (token) and s_id (render_id) parameters.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user account.
   * @param string|null $file
   *   Optional file target the token must be bound to. When the token
   *   carries a 'file' claim, it must match exactly; when the caller passes
   *   a $file but the token has no claim, validation fails (fail closed).
   *
   * @return bool
   *   TRUE if token is valid, FALSE otherwise.
   */
  public function validateToken(Request $request, AccountInterface $account, ?string $file = NULL): bool {
    $token = $request->query->get('s_t');
    $render_id = $request->query->get('s_id');

    if (!$token || !$render_id) {
      return FALSE;
    }

    // Legacy raw-HMAC tokens (no payload, no expiry) are rejected (SEC-18).
    if (!str_contains($token, '.')) {
      return FALSE;
    }

    return $this->validateNewFormatToken($token, $render_id, $account, $file);
  }

  /**
   * Validates new format token (payload.hmac).
   */
  private function validateNewFormatToken(string $token, string $render_id, AccountInterface $account, ?string $file = NULL): bool {
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
      return FALSE;
    }

    [$payload_b64, $hmac] = $parts;

    // Verify HMAC.
    if (!hash_equals($this->calculateHmac($payload_b64), $hmac)) {
      return FALSE;
    }

    // Decode payload.
    $payload_json = base64_decode($payload_b64, TRUE);
    if ($payload_json === FALSE) {
      return FALSE;
    }

    $payload = \Drupal\Component\Serialization\Json::decode($payload_json);
    if (!is_array($payload)) {
      return FALSE;
    }

    // Verify render_id matches.
    if (($payload['rid'] ?? '') !== $render_id) {
      return FALSE;
    }

    // Verify user ID matches.
    if (($payload['uid'] ?? 0) !== $account->id()) {
      return FALSE;
    }

    // Verify timestamp (token not expired).
    $timestamp = $payload['ts'] ?? 0;
    if (time() - $timestamp > $this->getTokenTtl()) {
      return FALSE;
    }

    // Verify nonce exists and is single-use (SEC-19: replay protection).
    $nonce = $payload['nonce'] ?? '';
    if (empty($nonce) || !$this->claimNonce($render_id, (string) $nonce)) {
      return FALSE;
    }

    // Verify file binding (SEC-14/15): a token issued for a file only
    // validates for that exact file; a caller that requires a file binding
    // rejects tokens without a claim (fail closed).
    $bound_file = $payload['file'] ?? NULL;
    if ($file !== NULL) {
      if ($bound_file === NULL || !hash_equals((string) $bound_file, $file)) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Claims a nonce as used (single-use replay protection).
   *
   * v2-2 : has() + setWithExpire() n'est pas atomique. Un verrou par nonce
   * sérialise la paire pour deux requêtes concurrentes (sub-ms) qui
   * présenteraient le même token : la seconde voit le nonce déjà posé et est
   * rejetée. En cas de contention (verrou non acquis), on refuse (fail closed)
   * plutôt que de risquer un replay.
   *
   * @param string $render_id
   *   Render ID scoping the nonce.
   * @param string $nonce
   *   Nonce value.
   *
   * @return bool
   *   TRUE if the nonce was fresh (now claimed), FALSE if already seen.
   */
  private function claimNonce(string $render_id, string $nonce): bool {
    $store = $this->keyValueExpirableFactory->get('media_album_av.secure_token_nonce');
    $key = $render_id . ':' . $nonce;
    $lock_id = 'media_album_av_nonce:' . hash('sha256', $key);
    if (!$this->lock->acquire($lock_id, 2.0)) {
      return FALSE;
    }
    try {
      if ($store->has($key)) {
        return FALSE;
      }
      $store->setWithExpire($key, time(), $this->getTokenTtl());
      return TRUE;
    }
    finally {
      $this->lock->release($lock_id);
    }
  }

  /**
   * Calculates HMAC for a payload using stable key.
   *
   * Key derivation uses a domain separator and a hash (SEC-21) so an unset
   * private key cannot collapse the key to just the hash salt.
   */
  private function calculateHmac(string $data): string {
    return Crypt::hmacBase64($data, self::deriveKey($this->privateKey->get(), Settings::getHashSalt()));
  }

  /**
   * Derives the HMAC key from the private key and hash salt.
   *
   * @param string|null $private_key
   *   The private key (may be empty before install).
   * @param string|null $hash_salt
   *   The hash salt.
   *
   * @return string
   *   Hex-encoded derived key.
   */
  public static function deriveKey(?string $private_key, ?string $hash_salt): string {
    return hash('sha256', (string) $private_key . '|' . (string) $hash_salt);
  }

  /**
   * Static helper to calculate HMAC using stable key.
   *
   * @deprecated Use the media_album_av.secure_token service instead, so
   *   token fixes (expiry, nonce store, key derivation) apply to all callers.
   *
   * @param string $data
   *   The data to HMAC.
   *
   * @return string
   *   The HMAC.
   */
  public static function calculateHmacStatic(string $data): string {
    @trigger_error('SecureTokenService::calculateHmacStatic() is deprecated, use the media_album_av.secure_token service instead.', E_USER_DEPRECATED);
    $private_key = \Drupal::service('private_key')->get();
    $hash_salt = Settings::getHashSalt();

    return Crypt::hmacBase64($data, self::deriveKey($private_key, $hash_salt));
  }

  /**
   * Static helper to generate a token for a render ID and user.
   *
   * @deprecated Use the media_album_av.secure_token service instead, so
   *   token fixes (expiry, nonce store, key derivation) apply to all callers.
   *
   * @param string $render_id
   *   Unique identifier for this render.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   * @param string|null $file
   *   Optional file target the token is bound to.
   *
   * @return string
   *   The generated token (base64 encoded JSON payload + HMAC).
   */
  public static function generateTokenStatic(string $render_id, AccountInterface $account, ?string $file = NULL): string {
    @trigger_error('SecureTokenService::generateTokenStatic() is deprecated, use the media_album_av.secure_token service instead.', E_USER_DEPRECATED);
    return \Drupal::service('media_album_av.secure_token')->generateToken($render_id, $account, $file);
  }

}
