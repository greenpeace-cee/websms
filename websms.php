<?php

use Civi\Api4\SmsProvider;

require_once 'websms.civix.php';

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function websms_civicrm_config(&$config) {
  _websms_civix_civicrm_config($config);

  if (isset(Civi::$statics[__FUNCTION__])) {
    return;
  }
  Civi::$statics[__FUNCTION__] = 1;
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function websms_civicrm_install() {
  _websms_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_uninstall().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_uninstall
 */
function websms_civicrm_uninstall() {
  SmsProvider::delete(FALSE)
    ->addWhere('name', '=', 'websms.provider')
    ->execute();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function websms_civicrm_enable() {
  SmsProvider::update(FALSE)
    ->addWhere('name', '=', 'websms.provider')
    ->addValue('is_active', TRUE)
    ->execute();
  _websms_civix_civicrm_enable();
}

/**
 * Implements hook_civicrm_disable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_disable
 */
function websms_civicrm_disable() {
  SmsProvider::update(FALSE)
    ->addWhere('name', '=', 'websms.provider')
    ->addValue('is_active', FALSE)
    ->execute();
}
