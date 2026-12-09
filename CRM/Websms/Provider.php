<?php

use Civi\API\Exception\NotImplementedException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class CRM_Websms_Provider extends CRM_SMS_Provider {

  protected $providerInfo = [];

  public function __construct(array $provider) {
    if (!empty($provider['provider_id'])) {
      $this->providerInfo = CRM_SMS_BAO_SmsProvider::getProviderInfo($provider['provider_id']);
    }
  }

  /**
   * Core caches the instance per provider (CRM_SMS_Provider::singleton()).
   */
  public static function &singleton($providerParams = [], $force = FALSE) {
    $provider = new static($providerParams);
    return $provider;
  }

  /**
   * Send a text message.
   *
   * Errors are logged: smsapi ignores the errors core's sendSMS() reports.
   *
   * @return string
   *   The transfer ID
   *
   * @throws \CRM_Core_Exception
   *   If the recipient or message was rejected. Core's callers skip the
   *   recipient and continue.
   * @throws \RuntimeException
   *   If the provider can't be used (configuration, connection, HTTP errors,
   *   unexpected responses). Up to CiviCRM 6.21, mass SMS jobs stop and are
   *   resumed by the next run; later versions skip the recipient.
   */
  public function send($recipients, $header, $message, $jobID = NULL, $userID = NULL) {
    try {
      return $this->sendTextMessage($recipients, $message);
    }
    catch (Exception $e) {
      Civi::log()->error("[websms] Sending a message to {$recipients} failed: {$e->getMessage()}");
      throw $e;
    }
  }

  private function sendTextMessage(string $recipients, string $message): string {
    if (empty($this->providerInfo['password']) || empty($this->providerInfo['api_url'])) {
      throw new RuntimeException('password and api_url need to be set to use the websms provider');
    }
    $maxSmsPerMessage = (int) Civi::settings()->get('websms_max_sms_per_message');
    if ($maxSmsPerMessage < 1) {
      throw new RuntimeException('websms_max_sms_per_message must be at least 1');
    }
    $recipient = $this->stripPhone($recipients);
    if (!preg_match('/^[1-9][0-9]{0,14}$/', $recipient)) {
      throw new CRM_Core_Exception("Recipient '{$recipient}' is invalid: the API only accepts international numbers without prefix, e.g. 4367612345678");
    }

    try {
      $payload = json_encode([
        'recipientAddressList' => [$recipient],
        'messageContent' => $message,
        'maxSmsPerMessage' => $maxSmsPerMessage,
      ], JSON_THROW_ON_ERROR);
    }
    catch (JsonException $e) {
      throw new CRM_Core_Exception("The message can't be sent: {$e->getMessage()}");
    }

    $url = rtrim($this->providerInfo['api_url'], '/') . '/json/smsmessaging/text';
    try {
      $response = (new Client())->post($url, [
        'headers' => [
          'Authorization' => 'Bearer ' . $this->providerInfo['password'],
          'Content-Type' => 'application/json;charset=UTF-8',
        ],
        'body' => $payload,
        'http_errors' => FALSE,
        'timeout' => 10,
        'verify' => (bool) Civi::settings()->get('verifySSL'),
      ]);
    }
    catch (GuzzleException | InvalidArgumentException $e) {
      // InvalidArgumentException: malformed api_url
      throw new RuntimeException("Request to the websms API failed: {$e->getMessage()}", 0, $e);
    }

    $status = $response->getStatusCode();
    $body = (string) $response->getBody();
    if ($status === 401) {
      throw new RuntimeException('Authentication failed: invalid API token');
    }
    if ($status !== 200) {
      throw new RuntimeException("Unexpected HTTP status {$status}: {$body}");
    }
    $result = json_decode($body, TRUE);
    if (!isset($result['statusCode'])) {
      throw new RuntimeException("Unexpected response: {$body}");
    }
    $statusCode = (int) $result['statusCode'];
    $statusMessage = (string) ($result['statusMessage'] ?? '');
    if ($statusCode === 2000 || $statusCode === 2001) {
      if (!is_string($result['transferId'] ?? NULL)) {
        throw new RuntimeException("Unexpected response: {$body}");
      }
      Civi::log()->debug("[websms] Message {$result['transferId']} sent to {$recipients} with result {$statusCode}: '{$statusMessage}'");
      return $result['transferId'];
    }
    // Status codes 4000-4999: the recipient or message was rejected
    if ($statusCode >= 4000 && $statusCode < 5000) {
      throw new CRM_Core_Exception($statusMessage, $statusCode);
    }
    throw new RuntimeException("API error {$statusCode}: {$statusMessage}");
  }

  /**
   * Handle requests to core's callback page (civicrm/sms/callback).
   *
   * @deprecated
   *   Point LINK Mobility to civicrm/websms/webhook instead.
   */
  public function inbound() {
    CRM_Core_Error::deprecatedWarning('The websms callback civicrm/sms/callback is deprecated, use civicrm/websms/webhook instead.');
    CRM_Utils_System::sendJSONResponse($this->handleWebhook((string) file_get_contents('php://input'), $_GET));
  }

  /**
   * Process a notification (incoming message or delivery report).
   *
   * @param string $body
   *   The request body (JSON)
   * @param array $query
   *   Query parameters
   *
   * @return array
   *   The response for LINK Mobility, with statusCode and statusMessage. Any
   *   statusCode other than 2000 makes LINK Mobility retry.
   */
  public function handleWebhook(string $body, array $query): array {
    // Core's callback page can also find the provider by name, without
    // loading its settings (and key).
    if (empty($this->providerInfo)) {
      Civi::log()->warning('[websms] Notification for a provider without ID');
      return self::statusResponse(4000, 'Unknown provider');
    }
    $expectedKey = $this->providerInfo['api_params']['key'] ?? '';
    if ($expectedKey !== '') {
      $key = $query['key'] ?? NULL;
      if (!is_string($key) || $key === '') {
        Civi::log()->warning('[websms] Notification without authentication key');
        return self::statusResponse(4001, 'Missing authentication parameter "key"');
      }
      if (!hash_equals($expectedKey, $key)) {
        Civi::log()->warning('[websms] Notification with wrong authentication key');
        return self::statusResponse(4001, 'Wrong authentication key');
      }
    }

    try {
      $request = $this->parseRequest($body);
      if ($request['messageType'] === 'deliveryReport') {
        Civi::log()->info("[websms] Delivery report for message {$request['transferId']}: {$request['deliveryReportMessageStatus']}");
        return self::statusResponse(2000, 'ok');
      }
      $activity = $this->processInbound(
        $this->normalizePhone($request['senderAddress'], $request['senderAddressType']),
        $this->getBody($request),
        $this->normalizePhone($request['recipientAddress'], $request['recipientAddressType']),
        $request['notificationId']
      );
      return self::statusResponse(2000, 'ok activity_id=' . $activity->id);
    }
    catch (Exception $e) {
      Civi::log()->error("[websms] {$e->getMessage()}", ['request' => $body]);
      return self::statusResponse($e instanceof UnexpectedValueException ? 4000 : 5000, $e->getMessage());
    }
  }

  private static function statusResponse(int $code, string $message): array {
    return ['statusCode' => $code, 'statusMessage' => $message];
  }

  /**
   * Decode and validate a notification.
   *
   * @throws \UnexpectedValueException
   */
  private function parseRequest(string $body): array {
    if ($body === '') {
      throw new UnexpectedValueException('Empty request body');
    }
    $request = json_decode($body, TRUE);
    if (!is_array($request)) {
      throw new UnexpectedValueException('Request body is not a JSON object');
    }

    $messageType = $request['messageType'] ?? NULL;
    if ($messageType === 'deliveryReport') {
      $required = ['notificationId', 'transferId', 'deliveryReportMessageStatus'];
    }
    else {
      $required = [
        'messageType',
        'notificationId',
        'senderAddress',
        'senderAddressType',
        'recipientAddress',
        'recipientAddressType',
      ];
      if ($messageType === 'text') {
        $required[] = 'textMessageContent';
      }
    }
    $missingFields = array_filter($required, function ($field) use ($request) {
      return !isset($request[$field]) || $request[$field] === '';
    });
    if ($missingFields) {
      throw new UnexpectedValueException('Required fields are missing: ' . implode(', ', $missingFields));
    }
    $invalidFields = array_filter($required, function ($field) use ($request) {
      return !is_string($request[$field]);
    });
    if ($invalidFields) {
      throw new UnexpectedValueException('Fields must be strings: ' . implode(', ', $invalidFields));
    }

    if (!in_array($messageType, ['text', 'binary', 'deliveryReport'], TRUE)) {
      throw new UnexpectedValueException("Unknown messageType {$messageType}");
    }
    if ($messageType === 'deliveryReport') {
      return $request;
    }
    if ($request['senderAddressType'] !== 'international') {
      throw new UnexpectedValueException("Unknown senderAddressType {$request['senderAddressType']}");
    }
    if (!in_array($request['recipientAddressType'], ['international', 'national', 'shortcode'], TRUE)) {
      throw new UnexpectedValueException("Unknown recipientAddressType {$request['recipientAddressType']}");
    }
    return $request;
  }

  /**
   * The activity details for an incoming message.
   */
  private function getBody(array $request): string {
    if ($request['messageType'] === 'text') {
      return $request['textMessageContent'];
    }
    return '[unsupported binary message]';
  }

  /**
   * Format a phone number with com.cividesk.normalize, if it is enabled.
   *
   * Numbers that normalize considers invalid, or that PhoneNumber.parse fails
   * on (e.g. with a default country libphonenumber doesn't know), are
   * returned unchanged.
   *
   * @throws \Civi\API\Exception\NotImplementedException
   *   When normalize is older than 2.0 and has no PhoneNumber API.
   */
  private function normalizePhone(string $phone, string $type): string {
    if (!CRM_Extension_System::singleton()->getManager()->isEnabled('com.cividesk.normalize')) {
      return $phone;
    }
    try {
      // International numbers need a + prefix to be recognized as such
      $parsed = civicrm_api4('PhoneNumber', 'parse', [
        'phone' => $type === 'international' ? '+' . $phone : $phone,
        'checkPermissions' => FALSE,
      ])->single();
    }
    catch (NotImplementedException $e) {
      throw $e;
    }
    catch (CRM_Core_Exception $e) {
      Civi::log()->warning("[websms] Phone number not formatted: {$e->getMessage()}");
      return $phone;
    }
    return $parsed['valid'] ? $parsed['normalized'] : $phone;
  }

}
