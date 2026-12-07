<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class CRM_Websms_Provider extends CRM_SMS_Provider {


  protected $providerInfo = [];

  static private $_singleton;

  public function __construct(array $provider) {
    if (!empty($provider['provider_id'])) {
      $this->providerInfo = CRM_SMS_BAO_Provider::getProviderInfo($provider['provider_id']);
    }
  }

  public static function &singleton($providerParams = [], $force = FALSE) {
    if (!isset(self::$_singleton)) {
      self::$_singleton = new self($providerParams);
    }
    return self::$_singleton;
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
   *   unexpected responses). Mass SMS jobs stop and are resumed by the next
   *   run.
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

  public function inbound() {
    CRM_Utils_System::setHttpHeader('Content-Type', 'application/json');
    $this->processInboundRequest($this->getRequest());
  }

  public function processInboundRequest(array $request) {
    // if "key" is set in the provider's api_params, check for a match against
    // the key GET/POST parameter
    if (!empty($this->providerInfo['api_params']['key'])) {
      $key = $this->retrieve('key', 'String', FALSE);
      if (empty($key)) {
        $this->sendStatusResponse(4001, 'Missing authentication parameter "key"');
      }
      if (!hash_equals($this->providerInfo['api_params']['key'], $key)) {
        $this->sendStatusResponse(4001, 'Wrong authentication key');
      }
    }

    try {
      $this->validateRequest($request);
      $activity = parent::processInbound(
        $this->normalizePhone($request['senderAddress'], $request['senderAddressType']),
        $this->getBody($request),
        $this->normalizePhone($request['recipientAddress'], $request['recipientAddressType']),
        $request['notificationId']
      );
      $this->sendStatusResponse(2000, 'ok activity_id=' . $activity->id);
    }
    catch (Exception $e) {
      $errorCode = $e instanceof UnexpectedValueException ? 4000 : 5000;
      $request = file_get_contents('php://input');
      Civi::log()->error("[websms] {$e->getMessage()}", ['request' => $request]);
      $this->sendStatusResponse($errorCode, $e->getMessage());
    }
  }

  private function sendStatusResponse($code, $message) {
    echo json_encode([
      'statusCode'    => $code,
      'statusMessage' => $message,
    ]);
    CRM_Utils_System::civiExit();
  }

  /**
   * Parse and return request parameters
   *
   * @return array
   * @throws \Exception
   */
  private function getRequest() {
    $request = file_get_contents('php://input');
    if (empty($request)) {
      throw new Exception('Empty POST body provided');
    }

    // TODO: use JSON_THROW_ON_ERROR
    $request = json_decode($request, TRUE);
    if (is_null($request)) {
      throw new Exception('Invalid JSON in POST body. Error was: ' . json_last_error());
    }

    return $request;
  }

  /**
   * Validate request parameters
   *
   * @param array $request
   *
   * @throws \UnexpectedValueException
   */
  private function validateRequest(array $request) {
    $required = [
      'messageType',
      'notificationId',
      'senderAddress',
      'senderAddressType',
      'recipientAddress',
      'recipientAddressType',
    ];

    if (!empty($request['messageType']) && $request['messageType'] == 'text') {
      $required[] = 'textMessageContent';
    }
    if (!empty($request['messageType']) && $request['messageType'] == 'deliveryReport') {
      $required[] = 'deliveryReportMessageStatus';
      $required[] = 'transferId';
    }

    $missingFields = [];
    foreach ($required as $field) {
      if (empty($request[$field])) {
        $missingFields[] = $field;
      }
    }

    if (count($missingFields) > 0) {
      throw new UnexpectedValueException(
        'Required fields are missing: ' . implode(', ', $missingFields)
      );
    }

    if (!in_array($request['messageType'], ['text', 'binary', 'deliveryReport'])) {
      throw new UnexpectedValueException("Unknown messageType {$request['messageType']}");
    }

    if ($request['senderAddressType'] != 'international') {
      throw new UnexpectedValueException("Unknown senderAddressType {$request['senderAddressType']}");
    }

    if (!in_array($request['recipientAddressType'], ['international', 'national', 'shortcode'])) {
      throw new UnexpectedValueException("Unknown recipientAddressType {$request['recipientAddressType']}");
    }
  }

  /**
   * Extract the message body from message $request
   *
   * @param array $request
   *
   * @return string
   */
  private function getBody(array $request) {
    switch ($request['messageType']) {
      case 'text':
        return $request['textMessageContent'];

      case 'binary':
        return '[unsupported binary message]';

      case 'deliveryReport':
        return "Delivery report for message {$request['transferId']}: {$request['deliveryReportMessageStatus']}";

      default:
        throw new UnexpectedValueException("Invalid messageType {$request['messageType']}");
    }
  }

  /**
   * Normalize phone number using com.cividesk.normalize (if installed)
   *
   * @param $phone
   * @param $type
   *
   * @return string
   */
  private function normalizePhone($phone, $type) {
    if (class_exists('CRM_Utils_Normalize')) {
      $tempPhone = $phone;
      // international numbers need a + prefix to be recognized by normalize
      if ($type == 'international') {
        $tempPhone = '+' . $tempPhone;
      }
      // normalize_phone() reads phone_type_id to pick a phone type
      $normalizedPhone = ['phone' => $tempPhone, 'phone_type_id' => NULL];
      $normalize = CRM_Utils_Normalize::singleton();
      if ($normalize->normalize_phone($normalizedPhone)) {
        $phone = $normalizedPhone['phone'];
      }
    }
    return $phone;
  }

}
