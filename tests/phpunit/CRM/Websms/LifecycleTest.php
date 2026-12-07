<?php

use Civi\Api4\OptionValue;

/**
 * The SMS provider option and provider records across enable, disable and
 * uninstall.
 *
 * @group headless
 */
class CRM_Websms_LifecycleTest extends CRM_Websms_Test_WebsmsTestCase {

  public function testInstallRegistersProviderOption(): void {
    $this->assertSame([
      'name' => 'websms',
      'label' => 'websms',
      'value' => 'websms.provider',
      'is_active' => TRUE,
    ], $this->getProviderOption());
  }

  public function testDisableAndEnableToggleProviders(): void {
    $providerId = $this->createProvider();

    websms_civicrm_disable();

    $this->assertFalse($this->getProviderOption()['is_active']);
    $this->assertSame('0', $this->getProvider($providerId)['is_active']);

    websms_civicrm_enable();

    $this->assertTrue($this->getProviderOption()['is_active']);
    $this->assertSame('1', $this->getProvider($providerId)['is_active']);
  }

  /**
   * Uninstall deletes providers named "websms", but providers are stored with
   * the option value "websms.provider" as their name, so they are kept.
   */
  public function testUninstallRemovesOptionButKeepsProviders(): void {
    $providerId = $this->createProvider();

    websms_civicrm_uninstall();

    $this->assertNull($this->getProviderOption());
    $this->assertSame(1, civicrm_api3('SmsProvider', 'getcount', ['id' => $providerId]));
  }

  private function getProviderOption(): ?array {
    $option = OptionValue::get(FALSE)
      ->addSelect('name', 'label', 'value', 'is_active')
      ->addWhere('option_group_id:name', '=', 'sms_provider_name')
      ->addWhere('name', '=', 'websms')
      ->execute()
      ->first();
    unset($option['id']);
    return $option;
  }

  private function getProvider(int $providerId): array {
    return civicrm_api3('SmsProvider', 'getsingle', ['id' => $providerId]);
  }

}
