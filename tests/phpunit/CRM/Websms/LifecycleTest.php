<?php

use Civi\Api4\SmsProvider;

/**
 * SMS providers across enable, disable and uninstall.
 *
 * @group headless
 */
class CRM_Websms_LifecycleTest extends CRM_Websms_Test_WebsmsTestCase {

  public function testDisableAndEnableToggleProviders(): void {
    $providerId = $this->createProvider();
    $otherActiveId = $this->createProvider(['name' => 'CiviTestSMSProvider']);
    $otherInactiveId = $this->createProvider(['name' => 'CiviTestSMSProvider', 'is_active' => FALSE]);

    websms_civicrm_disable();

    $this->assertFalse($this->isProviderActive($providerId));
    $this->assertTrue($this->isProviderActive($otherActiveId));

    websms_civicrm_enable();

    $this->assertTrue($this->isProviderActive($providerId));
    $this->assertFalse($this->isProviderActive($otherInactiveId));
  }

  public function testUninstallRemovesProviders(): void {
    $providerId = $this->createProvider();
    $otherProviderId = $this->createProvider(['name' => 'CiviTestSMSProvider']);

    websms_civicrm_uninstall();

    $remaining = SmsProvider::get(FALSE)->addWhere('id', 'IN', [$providerId, $otherProviderId])->execute()->column('id');
    $this->assertSame([$otherProviderId], $remaining);
  }

  private function isProviderActive(int $providerId): bool {
    return SmsProvider::get(FALSE)
      ->addSelect('is_active')
      ->addWhere('id', '=', $providerId)
      ->execute()
      ->single()['is_active'];
  }

}
