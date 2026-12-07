<?php

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Receives notifications (incoming messages, delivery reports) from LINK
 * Mobility at civicrm/websms/webhook?provider_id=<id>&key=<key>.
 */
class CRM_Websms_Page_Webhook {

  public static function handle(ServerRequestInterface $request): ResponseInterface {
    $query = $request->getQueryParams();
    $provider = self::getProvider($query['provider_id'] ?? NULL);
    if (!$provider) {
      Civi::log()->warning('[websms] Notification for an unknown or inactive provider');
      return self::createResponse(['statusCode' => 4000, 'statusMessage' => 'Unknown provider']);
    }
    return self::createResponse($provider->handleWebhook((string) $request->getBody(), $query));
  }

  private static function createResponse(array $status): ResponseInterface {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode($status));
  }

  /**
   * The active websms provider with the given ID.
   *
   * @param mixed $providerId
   */
  private static function getProvider($providerId): ?CRM_Websms_Provider {
    if (!is_string($providerId) || !CRM_Utils_Rule::positiveInteger($providerId)) {
      return NULL;
    }
    $isActiveWebsmsProvider = (bool) \Civi\Api4\SmsProvider::get(FALSE)
      ->selectRowCount()
      ->addWhere('id', '=', (int) $providerId)
      ->addWhere('name', '=', 'websms.provider')
      ->addWhere('is_active', '=', TRUE)
      ->execute()
      ->countMatched();
    if (!$isActiveWebsmsProvider) {
      return NULL;
    }
    try {
      return CRM_SMS_Provider::singleton(['provider_id' => (int) $providerId]);
    }
    catch (CRM_Core_Exception $e) {
      // The websms provider type (option value) is disabled
      return NULL;
    }
  }

}
