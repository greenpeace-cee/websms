<?php

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Country;
use GuzzleHttp\Psr7\ServerRequest;

/**
 * Notifications from LINK Mobility posted to civicrm/websms/webhook, and to
 * core's deprecated SMS callback page (civicrm/sms/callback).
 *
 * @group headless
 */
class CRM_Websms_InboundTest extends CRM_Websms_Test_WebsmsTestCase {

  private const TEXT_MESSAGE = [
    'messageType' => 'text',
    'notificationId' => '9eca31715a1c896cbc1b',
    'senderAddress' => '436801234567',
    'senderAddressType' => 'international',
    'recipientAddress' => '0800911971',
    'recipientAddressType' => 'national',
    'textMessageContent' => 'message content',
  ];

  /**
   * As documented by LINK Mobility: no address types.
   */
  private const DELIVERY_REPORT = [
    'messageType' => 'deliveryReport',
    'notificationId' => '050f9005180a2a212469',
    'transferId' => '005c94d5c1000ac11e4a',
    'senderAddress' => '436801234567',
    'recipientAddress' => '0800911971',
    'deliveryReportMessageStatus' => 'delivered',
    'sentOn' => '2013-05-27T13:36:00.000+02:00',
    'deliveredOn' => '2013-05-27T13:36:05.000+02:00',
    'deliveredAs' => 'sms',
  ];

  private int $providerId;

  private int $recipientContactId;

  /**
   * @var CRM_SMS_Message[]
   */
  private array $inboundMessages = [];

  private ?Exception $inboundException = NULL;

  public function setUp(): void {
    parent::setUp();
    $this->providerId = $this->createProvider();
    $this->recipientContactId = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('display_name', '0800911971')
      ->addChain('phone', \Civi\Api4\Phone::create(FALSE)
        ->addValue('contact_id', '$id')
        ->addValue('phone', '0800911971')
      )
      ->execute()
      ->single()['id'];
  }

  public function hook_civicrm_inboundSMS(&$message): void {
    $this->inboundMessages[] = clone $message;
    if ($this->inboundException) {
      throw $this->inboundException;
    }
  }

  public function testRoute(): void {
    $route = CRM_Core_Menu::get('civicrm/websms/webhook');

    $this->assertSame(['CRM_Websms_Page_Webhook', 'handle'], $route['page_callback']);
    $this->assertSame([['*always allow*'], 'and'], $route['access_arguments']);
    $this->assertNotEmpty($route['is_public']);
  }

  public function testTextMessageCreatesInboundActivity(): void {
    $response = $this->postWebhook(self::TEXT_MESSAGE);

    $activity = $this->getInboundActivities()[0];
    $this->assertSame(['statusCode' => 2000, 'statusMessage' => 'ok activity_id=' . $activity['id']], $response);
    $this->assertSame('message content', $activity['details']);
    $this->assertSame('9eca31715a1c896cbc1b', $activity['result']);
    $this->assertSame('Completed', $activity['status_id:name']);
    $this->assertSame($this->recipientContactId, (int) $activity['source_contact_id']);
    $sender = Contact::get(FALSE)
      ->addWhere('id', 'IN', $activity['target_contact_id'])
      ->addSelect('phone_primary.phone')
      ->execute()
      ->single();
    $this->assertSame('436801234567', $sender['phone_primary.phone']);
  }

  /**
   * The message as hook_civicrm_inboundSMS listeners see it (uimods matches
   * contacts by from and to).
   */
  public function testInboundSmsHookReceivesMessage(): void {
    $this->postWebhook(self::TEXT_MESSAGE);

    $this->assertCount(1, $this->inboundMessages);
    $message = $this->inboundMessages[0];
    $this->assertSame('message content', $message->body);
    $this->assertSame('9eca31715a1c896cbc1b', $message->trackID);
    if (self::isExtensionInstalled('com.cividesk.normalize')) {
      $this->assertSame('+43 680 1234567', $message->from);
    }
    else {
      $this->assertSame('436801234567', $message->from);
    }
    $this->assertSame('0800911971', $message->to);
    $this->assertSame($message->from, $this->getInboundActivities()[0]['phone_number']);
  }

  /**
   * Numbers that normalize considers invalid stay as sent.
   */
  public function testInvalidSenderNumberIsKept(): void {
    if (!self::isExtensionInstalled('com.cividesk.normalize')) {
      $this->markTestSkipped('com.cividesk.normalize is not installed');
    }
    $this->postWebhook(['senderAddress' => '4312'] + self::TEXT_MESSAGE);

    $this->assertSame('4312', $this->inboundMessages[0]->from);
  }

  /**
   * Numbers stay as sent if normalize doesn't know the default country.
   */
  public function testUnknownDefaultCountryKeepsNumbers(): void {
    if (!self::isExtensionInstalled('com.cividesk.normalize')) {
      $this->markTestSkipped('com.cividesk.normalize is not installed');
    }
    $originalCountry = Civi::settings()->get('defaultContactCountry');
    // libphonenumber has no region AQ (Antarctica)
    $this->setDefaultContactCountry(Country::get(FALSE)
      ->addWhere('iso_code', '=', 'AQ')
      ->execute()
      ->single()['id']);
    $log = CRM_Websms_Test_LogCapture::start();
    try {
      $response = $this->postWebhook(self::TEXT_MESSAGE);
    }
    finally {
      $log->stop();
      $this->setDefaultContactCountry($originalCountry);
    }

    $this->assertSame(2000, $response['statusCode']);
    $this->assertSame('436801234567', $this->inboundMessages[0]->from);
    $this->assertSame('0800911971', $this->inboundMessages[0]->to);
    $warnings = $log->getMessages('warning');
    $this->assertCount(2, $warnings);
    foreach ($warnings as $warning) {
      $this->assertStringStartsWith('[websms] Phone number not formatted: ', $warning);
      $this->assertStringContainsString('AQ', $warning);
    }
  }

  /**
   * An enabled normalize without the PhoneNumber API (older than 2.0) fails
   * the notification, so it is retried.
   */
  public function testMissingPhoneNumberApiIsReported(): void {
    if (!self::isExtensionInstalled('com.cividesk.normalize')) {
      $this->markTestSkipped('com.cividesk.normalize is not installed');
    }
    $listener = function ($event) {
      if ($event->getApiRequestSig() === '4.phonenumber.parse') {
        throw new \Civi\API\Exception\NotImplementedException('API (PhoneNumber, parse) does not exist');
      }
    };
    Civi::dispatcher()->addListener('civi.api.prepare', $listener);
    try {
      $response = $this->postWebhook(self::TEXT_MESSAGE);
    }
    finally {
      Civi::dispatcher()->removeListener('civi.api.prepare', $listener);
    }

    $this->assertSame(['statusCode' => 5000, 'statusMessage' => 'API (PhoneNumber, parse) does not exist'], $response);
    $this->assertSame([], $this->getInboundActivities());
  }

  public static function messageDetailsProvider(): array {
    return [
      'binary' => [
        [
          'messageType' => 'binary',
          'userDataHeaderPresent' => FALSE,
          'binaryMessageContent' => ['AAEC'],
        ] + self::TEXT_MESSAGE,
        '[unsupported binary message]',
      ],
      'text "0"' => [
        ['textMessageContent' => '0'] + self::TEXT_MESSAGE,
        '0',
      ],
    ];
  }

  /**
   * @dataProvider messageDetailsProvider
   */
  public function testMessageDetails(array $request, string $expectedDetails): void {
    $response = $this->postWebhook($request);

    $this->assertSame(2000, $response['statusCode']);
    $activities = $this->getInboundActivities();
    $this->assertCount(1, $activities);
    $this->assertSame($expectedDetails, $activities[0]['details']);
  }

  public function testDeliveryReportIsConfirmedAndLogged(): void {
    $log = CRM_Websms_Test_LogCapture::start();
    try {
      $response = $this->postWebhook(self::DELIVERY_REPORT);
    }
    finally {
      $log->stop();
    }

    $this->assertSame(['statusCode' => 2000, 'statusMessage' => 'ok'], $response);
    $this->assertSame(['[websms] Delivery report for message 005c94d5c1000ac11e4a: delivered'], $log->getMessages('info'));
    $this->assertSame([], $this->getInboundActivities());
  }

  public static function invalidRequestProvider(): array {
    return [
      'empty body' => [
        '',
        'Empty request body',
      ],
      'invalid JSON' => [
        '{"messageType": ',
        'Request body is not a JSON object',
      ],
      'JSON string' => [
        '"text"',
        'Request body is not a JSON object',
      ],
      'empty object' => [
        '{}',
        'Required fields are missing: messageType, notificationId, senderAddress, senderAddressType, recipientAddress, recipientAddressType',
      ],
      'text without content' => [
        json_encode(['textMessageContent' => ''] + self::TEXT_MESSAGE),
        'Required fields are missing: textMessageContent',
      ],
      'delivery report without status' => [
        json_encode(array_diff_key(self::DELIVERY_REPORT, ['deliveryReportMessageStatus' => 1])),
        'Required fields are missing: deliveryReportMessageStatus',
      ],
      'text as array' => [
        json_encode(['textMessageContent' => ['message']] + self::TEXT_MESSAGE),
        'Fields must be strings: textMessageContent',
      ],
      'numbers as numbers' => [
        json_encode(['senderAddress' => 436801234567, 'notificationId' => 1] + self::TEXT_MESSAGE),
        'Fields must be strings: notificationId, senderAddress',
      ],
      'message type as array' => [
        json_encode(['messageType' => ['text']] + self::TEXT_MESSAGE),
        'Fields must be strings: messageType',
      ],
      'unknown message type' => [
        json_encode(['messageType' => 'mms'] + self::TEXT_MESSAGE),
        'Unknown messageType mms',
      ],
      'national sender' => [
        json_encode(['senderAddressType' => 'national'] + self::TEXT_MESSAGE),
        'Unknown senderAddressType national',
      ],
      'unknown recipient address type' => [
        json_encode(['recipientAddressType' => 'alphanumeric'] + self::TEXT_MESSAGE),
        'Unknown recipientAddressType alphanumeric',
      ],
    ];
  }

  /**
   * @dataProvider invalidRequestProvider
   */
  public function testInvalidRequestIsRejected(string $body, string $expectedMessage): void {
    $response = $this->postWebhook($body);

    $this->assertSame(['statusCode' => 4000, 'statusMessage' => $expectedMessage], $response);
    $this->assertSame([], $this->getInboundActivities());
  }

  public static function authenticationProvider(): array {
    return [
      'missing key' => [
        ['key' => NULL],
        'key=hunter2',
        ['statusCode' => 4001, 'statusMessage' => 'Missing authentication parameter "key"'],
      ],
      'key as array' => [
        ['key' => ['hunter2']],
        'key=hunter2',
        ['statusCode' => 4001, 'statusMessage' => 'Missing authentication parameter "key"'],
      ],
      'wrong key' => [
        ['key' => 'wrong'],
        'key=hunter2',
        ['statusCode' => 4001, 'statusMessage' => 'Wrong authentication key'],
      ],
      'no key configured' => [
        ['key' => NULL],
        'other=value',
        NULL,
      ],
      'no key configured, key sent' => [
        ['key' => 'anything'],
        'other=value',
        NULL,
      ],
    ];
  }

  /**
   * @dataProvider authenticationProvider
   *
   * @param array $query
   * @param string $apiParams
   *   The provider's API parameters
   * @param array|null $expectedResponse
   *   NULL if the message is accepted
   */
  public function testAuthentication(array $query, string $apiParams, ?array $expectedResponse): void {
    $this->providerId = $this->createProvider(['api_params' => $apiParams]);

    $response = $this->postWebhook(self::TEXT_MESSAGE, $query);

    if ($expectedResponse) {
      $this->assertSame($expectedResponse, $response);
      $this->assertSame([], $this->getInboundActivities());
    }
    else {
      $this->assertSame(2000, $response['statusCode']);
      $this->assertCount(1, $this->getInboundActivities());
    }
  }

  public static function unknownProviderProvider(): array {
    return [
      'no provider ID' => [['provider_id' => NULL]],
      'not a number' => [['provider_id' => 'abc']],
      'no such provider' => [['provider_id' => '999999999']],
      'inactive provider' => [['is_active' => 0]],
      'other provider type' => [['name' => 'CiviTestSMSProvider']],
    ];
  }

  /**
   * @dataProvider unknownProviderProvider
   *
   * @param array $params
   *   Query parameters, or the values of a provider to create
   */
  public function testUnknownProviderIsRejected(array $params): void {
    $query = [];
    if (array_key_exists('provider_id', $params)) {
      $query = $params;
    }
    else {
      $this->providerId = $this->createProvider($params);
    }

    $response = $this->postWebhook(self::TEXT_MESSAGE, $query);

    $this->assertSame(['statusCode' => 4000, 'statusMessage' => 'Unknown provider'], $response);
    $this->assertSame([], $this->getInboundActivities());
  }

  public function testProcessingErrorIsReported(): void {
    $this->inboundException = new RuntimeException('Something broke');

    $response = $this->postWebhook(self::TEXT_MESSAGE);

    $this->assertSame(['statusCode' => 5000, 'statusMessage' => 'Something broke'], $response);
    $this->assertSame([], $this->getInboundActivities());
  }

  public function testLegacyCallbackDelegatesToWebhook(): void {
    $response = $this->postLegacyCallback(json_encode(self::TEXT_MESSAGE), [
      'provider_id' => (string) $this->providerId,
      'key' => 'hunter2',
    ]);

    $activity = $this->getInboundActivities()[0];
    $this->assertSame(['statusCode' => 2000, 'statusMessage' => 'ok activity_id=' . $activity['id']], $response);
  }

  public function testLegacyCallbackChecksKey(): void {
    $response = $this->postLegacyCallback(json_encode(self::TEXT_MESSAGE), [
      'provider_id' => (string) $this->providerId,
      'key' => 'wrong',
    ]);

    $this->assertSame(['statusCode' => 4001, 'statusMessage' => 'Wrong authentication key'], $response);
  }

  /**
   * Core's callback page also finds the provider by name, without an ID.
   */
  public function testLegacyCallbackRejectsProviderName(): void {
    $response = $this->postLegacyCallback(json_encode(self::TEXT_MESSAGE), [
      'provider' => 'websms.provider',
    ]);

    $this->assertSame(['statusCode' => 4000, 'statusMessage' => 'Unknown provider'], $response);
    $this->assertSame([], $this->getInboundActivities());
    $this->assertSame([], $this->inboundMessages);
  }

  /**
   * Post a notification to civicrm/websms/webhook and return the response.
   *
   * @param array|string $body
   *   Arrays are sent as JSON.
   * @param array $query
   *   Query parameters, merged with provider_id and the correct key. NULL
   *   values are left out.
   */
  private function postWebhook($body, array $query = []): array {
    $query = array_filter($query + [
      'provider_id' => (string) $this->providerId,
      'key' => 'hunter2',
    ], function ($value) {
      return $value !== NULL;
    });
    $request = (new ServerRequest('POST', '/civicrm/websms/webhook', [], is_array($body) ? json_encode($body) : $body))
      ->withQueryParams($query);

    $response = CRM_Websms_Page_Webhook::handle($request);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
    return json_decode((string) $response->getBody(), TRUE);
  }

  /**
   * Post to core's callback page and return the response.
   */
  private function postLegacyCallback(string $body, array $query): array {
    foreach ($query as $name => $value) {
      $_GET[$name] = $_REQUEST[$name] = $value;
    }
    // Ignore the deprecation of the callback itself, pass on everything else.
    $previous = set_error_handler(function (...$args) use (&$previous) {
      if (str_contains($args[1], 'The websms callback civicrm/sms/callback is deprecated')) {
        return TRUE;
      }
      return $previous ? $previous(...$args) : FALSE;
    }, E_USER_DEPRECATED);
    try {
      CRM_Websms_Test_PhpInputStream::run($body, function () {
        (new CRM_SMS_Page_Callback())->run();
      });
      $this->fail('The callback page did not send a response');
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      // In tests, sendJSONResponse() throws with the response as error data.
      return array_diff_key($e->errorData, ['error_code' => TRUE]);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Set the default country, and make normalize read it again.
   */
  private function setDefaultContactCountry($countryId): void {
    Civi::settings()->set('defaultContactCountry', $countryId);
    unset(Civi::$statics['CRM_Core_BAO_Country::defaultContactCountry']);
    \Closure::bind(function () {
      self::$_singleton = NULL;
    }, NULL, CRM_Utils_Normalize::class)();
  }

  private function getInboundActivities(): array {
    return (array) Activity::get(FALSE)
      ->addSelect('id', 'details', 'result', 'phone_number', 'status_id:name', 'source_contact_id', 'target_contact_id')
      ->addWhere('activity_type_id:name', '=', 'Inbound SMS')
      ->addOrderBy('id')
      ->execute();
  }

}
