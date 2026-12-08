<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Service;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\media_album_av\Service\SecureTokenService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;
use Drupal\Core\Site\Settings;

/**
 * Tests the SecureTokenService.
 *
 * Covers the v1 audit fixes:
 * - SEC-18: legacy raw-HMAC tokens (no payload) are rejected.
 * - SEC-19: nonces are single-use (replay of a captured URL fails).
 * - SEC-14/15: tokens can be bound to an exact ?file= value.
 * - SEC-20: TTL is configurable and clamped.
 * - SEC-21: key derivation uses a domain separator + hash.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\SecureTokenService
 */
class SecureTokenServiceTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
    protected function setUp(): void {
    parent::setUp();
    // Initialize the static Settings singleton so that
    // Settings::getHashSalt() works in the test methods below.
    $test_settings = new Settings(['hash_salt' => 'test-hash-salt']);
    // Touch the instance so the "useless instantiation" is not reported.
    $test_settings->get('hash_salt');
  }

  /**
   * Builds a service with an in-memory nonce store.
   *
   * @param array $settings
   *   media_album_av.settings values.
   * @param array $nonces
   *   Pre-seen nonce keys (by reference, updated by the service).
   *
   * @return \Drupal\media_album_av\Service\SecureTokenService
   *   The service under test.
   */
  protected function buildService(array $settings = [], array &$nonces = []): SecureTokenService {
    $private_key = $this->createMock(PrivateKey::class);
    $private_key->method('get')->willReturn('test-private-key');

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(static fn ($key) => $settings[$key] ?? NULL);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')
      ->with('media_album_av.settings')
      ->willReturn($config);

    $store = $this->createMock(KeyValueStoreExpirableInterface::class);
    $store->method('has')
      ->willReturnCallback(static function ($key) use (&$nonces) {
        return isset($nonces[$key]);
      });
    $store->method('setWithExpire')
      ->willReturnCallback(static function ($key, $value, $expire) use (&$nonces) {
        $nonces[$key] = $value;
      });
    $kv_factory = $this->createMock(KeyValueExpirableFactoryInterface::class);
    $kv_factory->method('get')
      ->with('media_album_av.secure_token_nonce')
      ->willReturn($store);

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $lock->method('release')->willReturn(TRUE);

    return new SecureTokenService($private_key, $factory, $kv_factory, $lock);
  }

  /**
   * Builds a request carrying a token.
   */
  protected function buildRequest(string $token, string $render_id, ?string $file = NULL): Request {
    $query = ['s_t' => $token, 's_id' => $render_id];
    if ($file !== NULL) {
      $query['file'] = $file;
    }
    return new Request($query);
  }

  /**
   * Builds an account stub.
   */
  protected function buildAccount(int $uid): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    return $account;
  }

  /**
   * A fresh token validates.
   *
   * @covers ::generateToken
   * @covers ::validateToken
   */
  public function testFreshTokenValidates(): void {
    $nonces = [];
    $service = $this->buildService([], $nonces);
    $account = $this->buildAccount(7);
    $token = $service->generateToken('render-1', $account);
    $this->assertTrue($service->validateToken($this->buildRequest($token, 'render-1'), $account));
  }

  /**
   * SEC-19: replaying a captured token fails (nonce single-use).
   *
   * @covers ::validateToken
   */
  public function testReplayIsRejected(): void {
    $nonces = [];
    $service = $this->buildService([], $nonces);
    $account = $this->buildAccount(7);
    $token = $service->generateToken('render-1', $account);
    $request = $this->buildRequest($token, 'render-1');
    $this->assertTrue($service->validateToken($request, $account));
    // Same token presented again: nonce already claimed.
    $this->assertFalse($service->validateToken($request, $account));
  }

  /**
   * SEC-18: legacy raw-HMAC tokens are rejected.
   *
   * @covers ::validateToken
   */
  public function testLegacyTokenRejected(): void {
    $nonces = [];
    $service = $this->buildService([], $nonces);
    $account = $this->buildAccount(7);
    $legacy = hash('sha256', 'render-1');
    $this->assertFalse($service->validateToken($this->buildRequest($legacy, 'render-1'), $account));
  }

  /**
   * SEC-14/15: a file-bound token only validates for that exact file.
   *
   * @covers ::generateToken
   * @covers ::validateToken
   */
  public function testFileBinding(): void {
    $nonces = [];
    $service = $this->buildService([], $nonces);
    $account = $this->buildAccount(7);
    $file = 'album-files/photo.jpg';
    $token = $service->generateToken('render-1', $account, $file);

    // Exact file: valid (fresh nonce per token, use separate services).
    $nonces_a = [];
    $service_a = $this->buildService([], $nonces_a);
    $token_a = $service_a->generateToken('render-1', $account, $file);
    $this->assertTrue($service_a->validateToken($this->buildRequest($token_a, 'render-1', $file), $account, $file));

    // Mutated file (traversal): invalid.
    $nonces_b = [];
    $service_b = $this->buildService([], $nonces_b);
    $token_b = $service_b->generateToken('render-1', $account, $file);
    $this->assertFalse($service_b->validateToken($this->buildRequest($token_b, 'render-1', '../../settings.php'), $account, '../../settings.php'));

    // Unbound token presented where a binding is required: invalid.
    $nonces_c = [];
    $service_c = $this->buildService([], $nonces_c);
    $token_c = $service_c->generateToken('render-1', $account);
    $this->assertFalse($service_c->validateToken($this->buildRequest($token_c, 'render-1', $file), $account, $file));
  }

  /**
   * SEC-20: TTL is configurable and clamped to [60, 86400].
   *
   * @covers ::getTokenTtl
   */
  public function testTtlConfiguration(): void {
    $nonces = [];
    $this->assertSame(3600, $this->buildService([], $nonces)->getTokenTtl());
    $this->assertSame(900, $this->buildService(['secure_token_ttl' => 900], $nonces)->getTokenTtl());
    $this->assertSame(60, $this->buildService(['secure_token_ttl' => 5], $nonces)->getTokenTtl());
    $this->assertSame(86400, $this->buildService(['secure_token_ttl' => 999999], $nonces)->getTokenTtl());
  }

  /**
   * SEC-20: an expired token is rejected (ttl enforcement).
   *
   * Builds a correctly signed token whose timestamp is older than the TTL,
   * so the expiry branch (time() - ts > ttl) is actually exercised.
   *
   * @covers ::validateToken
   */
  public function testExpiredTokenRejected(): void {
    $nonces = [];
    $service = $this->buildService([], $nonces);
    $account = $this->buildAccount(7);

    $payload = [
      'rid' => 'render-1',
      'uid' => 7,
      'ts' => time() - (SecureTokenService::DEFAULT_TOKEN_TTL + 60),
      'nonce' => Crypt::randomBytesBase64(16),
    ];
    $payload_b64 = base64_encode(Json::encode($payload));
    $key = SecureTokenService::deriveKey('test-private-key', 'test-hash-salt');
    $token = $payload_b64 . '.' . Crypt::hmacBase64($payload_b64, $key);

    $this->assertFalse($service->validateToken($this->buildRequest($token, 'render-1'), $account));
  }

  /**
   * SEC-21: key derivation separates private key and hash salt.
   *
   * @covers ::deriveKey
   */
  public function testKeyDerivation(): void {
    $a = SecureTokenService::deriveKey('key', 'salt');
    $b = SecureTokenService::deriveKey('key', 'salt');
    $c = SecureTokenService::deriveKey('keys', 'alt');
    $this->assertSame($a, $b);
    // 'key' . 'salt' vs 'keys' . 'alt' collide under bare concatenation
    // but must differ with the separator.
    $this->assertNotSame($a, $c);
    $this->assertSame(hash('sha256', 'key|salt'), $a);
  }

  /**
   * Tokens for another user or render do not validate.
   *
   * @covers ::validateToken
   */
  public function testWrongUserOrRenderRejected(): void {
    $nonces = [];
    $service = $this->buildService([], $nonces);
    $token = $service->generateToken('render-1', $this->buildAccount(7));
    // Wrong render_id.
    $this->assertFalse($service->validateToken($this->buildRequest($token, 'render-2'), $this->buildAccount(7)));
    // Wrong user (fresh token to avoid nonce interference).
    $nonces2 = [];
    $service2 = $this->buildService([], $nonces2);
    $token2 = $service2->generateToken('render-1', $this->buildAccount(7));
    $this->assertFalse($service2->validateToken($this->buildRequest($token2, 'render-1'), $this->buildAccount(9)));
  }

}
