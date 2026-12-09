<?php

use Civi\Test\HeadlessInterface;
use Civi\Core\HookInterface;
use Civi\Test\TransactionalInterface;

/**
 * Base class for headless websms tests.
 *
 * All tests share one environment: websms plus every optional extension in
 * OPTIONAL_EXTENSIONS that is present on disk. Tests whose results depend on
 * an optional extension check isExtensionInstalled().
 *
 * @group headless
 */
abstract class CRM_Websms_Test_WebsmsTestCase extends \PHPUnit\Framework\TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {

  /**
   * Extensions websms integrates with when they are enabled, but does not
   * require.
   *
   * - com.cividesk.normalize: formats the phone numbers of inbound messages
   */
  public const OPTIONAL_EXTENSIONS = [
    'com.cividesk.normalize',
  ];

  public function setUpHeadless() {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->install(self::getAvailableOptionalExtensions())
      ->apply();
  }

  /**
   * Optional extensions that are present in the extension directories.
   *
   * Set WEBSMS_TEST_WITHOUT_OPTIONAL_EXTENSIONS=1 to test without them.
   */
  private static function getAvailableOptionalExtensions(): array {
    if (getenv('WEBSMS_TEST_WITHOUT_OPTIONAL_EXTENSIONS')) {
      return [];
    }
    $container = \CRM_Extension_System::singleton()->getFullContainer();
    $available = [];
    foreach (self::OPTIONAL_EXTENSIONS as $key) {
      try {
        $container->getPath($key);
        $available[] = $key;
      }
      catch (\CRM_Extension_Exception_MissingException $e) {
        // not available
      }
    }
    return $available;
  }

  protected static function isExtensionInstalled(string $key): bool {
    return \CRM_Extension_System::singleton()->getManager()->getStatus($key) === \CRM_Extension_Manager::STATUS_INSTALLED;
  }

  public function setUp(): void {
    parent::setUp();
    // Core caches provider instances in a static property.
    $reset = function () {
      self::$_singleton = [];
    };
    \Closure::bind($reset, NULL, CRM_SMS_Provider::class)();
  }

  public function tearDown(): void {
    foreach (['provider_id', 'provider', 'key'] as $param) {
      unset($_REQUEST[$param], $_GET[$param], $_POST[$param]);
    }
    parent::tearDown();
  }

  /**
   * Create an SMS provider the way the admin form does.
   *
   * Core caches provider settings per ID for the whole request: pass the final
   * values here rather than updating the provider later.
   *
   * @return int
   *   Provider ID
   */
  protected function createProvider(array $params = []): int {
    return \Civi\Api4\SmsProvider::create(FALSE)
      ->setValues($params + [
        'name' => 'websms.provider',
        'title' => 'websms',
        'username' => 'websms',
        'password' => 'secret-token',
        'api_type:name' => 'http',
        'api_url' => 'https://api.websms.com/',
        'api_params' => 'key=hunter2',
        'is_active' => TRUE,
      ])
      ->execute()
      ->single()['id'];
  }

}
