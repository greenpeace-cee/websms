<?php

use Civi\Api4\Activity;
use Civi\Api4\Contact;

/**
 * Inbound messages posted to core's SMS callback page (civicrm/sms/callback).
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
    $this->recipientContactId = (int) civicrm_api3('Contact', 'create', [
      'contact_type' => 'Individual',
      'display_name' => '0800911971',
      'api.Phone.create' => ['phone' => '0800911971'],
    ])['id'];
  }

  public function hook_civicrm_inboundSMS(&$message): void {
    $this->inboundMessages[] = clone $message;
    if ($this->inboundException) {
      throw $this->inboundException;
    }
  }

  public function testTextMessageCreatesInboundActivity(): void {
    $response = $this->postCallback(self::TEXT_MESSAGE);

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
    $this->postCallback(self::TEXT_MESSAGE);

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

  public function messageTypeProvider(): array {
    return [
      'binary' => [
        [
          'messageType' => 'binary',
          'userDataHeaderPresent' => FALSE,
          'binaryMessageContent' => ['AAEC'],
        ] + self::TEXT_MESSAGE,
        '[unsupported binary message]',
      ],
      'delivery report with address types' => [
        self::DELIVERY_REPORT + [
          'senderAddressType' => 'international',
          'recipientAddressType' => 'national',
        ],
        'Delivery report for message 005c94d5c1000ac11e4a: delivered',
      ],
    ];
  }

  /**
   * @dataProvider messageTypeProvider
   */
  public function testMessageTypeDetails(array $request, string $expectedDetails): void {
    $response = $this->postCallback($request);

    $this->assertSame(2000, $response['statusCode']);
    $activities = $this->getInboundActivities();
    $this->assertCount(1, $activities);
    $this->assertSame($expectedDetails, $activities[0]['details']);
  }

  public function invalidRequestProvider(): array {
    return [
      'empty object' => [
        [],
        'Required fields are missing: messageType, notificationId, senderAddress, senderAddressType, recipientAddress, recipientAddressType',
      ],
      'text without content' => [
        array_diff_key(self::TEXT_MESSAGE, ['textMessageContent' => 1]),
        'Required fields are missing: textMessageContent',
      ],
      // LINK Mobility sends no address types with delivery reports.
      'delivery report as documented' => [
        self::DELIVERY_REPORT,
        'Required fields are missing: senderAddressType, recipientAddressType',
      ],
      'delivery report without status' => [
        array_diff_key(self::DELIVERY_REPORT, ['deliveryReportMessageStatus' => 1]) + [
          'senderAddressType' => 'international',
          'recipientAddressType' => 'national',
        ],
        'Required fields are missing: deliveryReportMessageStatus',
      ],
      'unknown message type' => [
        ['messageType' => 'mms'] + self::TEXT_MESSAGE,
        'Unknown messageType mms',
      ],
      'national sender' => [
        ['senderAddressType' => 'national'] + self::TEXT_MESSAGE,
        'Unknown senderAddressType national',
      ],
      'unknown recipient address type' => [
        ['recipientAddressType' => 'alphanumeric'] + self::TEXT_MESSAGE,
        'Unknown recipientAddressType alphanumeric',
      ],
    ];
  }

  /**
   * @dataProvider invalidRequestProvider
   */
  public function testInvalidRequestIsRejected(array $request, string $expectedMessage): void {
    $response = $this->postCallback($request);

    $this->assertSame(['statusCode' => 4000, 'statusMessage' => $expectedMessage], $response);
    $this->assertSame([], $this->getInboundActivities());
  }

  public function authenticationProvider(): array {
    return [
      'missing key' => [
        ['key' => NULL],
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

    $response = $this->postCallback(self::TEXT_MESSAGE, $query);

    if ($expectedResponse) {
      $this->assertSame($expectedResponse, $response);
      $this->assertSame([], $this->getInboundActivities());
    }
    else {
      $this->assertSame(2000, $response['statusCode']);
      $this->assertCount(1, $this->getInboundActivities());
    }
  }

  public function testProcessingErrorIsReported(): void {
    $this->inboundException = new RuntimeException('Something broke');

    $response = $this->postCallback(self::TEXT_MESSAGE);

    $this->assertSame(['statusCode' => 5000, 'statusMessage' => 'Something broke'], $response);
    $this->assertSame([], $this->getInboundActivities());
  }

  public function unparseableBodyProvider(): array {
    return [
      'empty body' => ['', 'Empty POST body provided'],
      'invalid JSON' => ['{"messageType": ', 'Invalid JSON in POST body. Error was: 4'],
    ];
  }

  /**
   * The exception escapes the provider: there is no JSON response.
   *
   * @dataProvider unparseableBodyProvider
   */
  public function testUnparseableBodyThrows(string $body, string $expectedMessage): void {
    $this->expectException(Exception::class);
    $this->expectExceptionMessage($expectedMessage);
    $this->postRawCallback($body, []);
  }

  /**
   * Post a JSON request to the callback page and return the response.
   *
   * @param array $request
   * @param array $query
   *   Query parameters, merged with provider_id and the correct key. NULL
   *   values are left out.
   */
  private function postCallback(array $request, array $query = []): array {
    $output = $this->postRawCallback(json_encode($request), $query);
    // In tests civiExit() throws instead of exiting. After a successful
    // response, the provider catches that exception and appends a second
    // response with statusCode 5000, which never happens outside tests.
    $responses = preg_split('/(?<=\})(?=\{)/', $output);
    return json_decode($responses[0], TRUE);
  }

  private function postRawCallback(string $body, array $query): string {
    $query += ['provider_id' => $this->providerId, 'key' => 'hunter2'];
    foreach ($query as $name => $value) {
      if ($value !== NULL) {
        $_GET[$name] = $_REQUEST[$name] = (string) $value;
      }
    }
    ob_start();
    try {
      CRM_Websms_Test_PhpInputStream::run($body, function () {
        (new CRM_SMS_Page_Callback())->run();
      });
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      // civiExit() after the response
    }
    finally {
      $output = ob_get_clean();
    }
    return $output;
  }

  private function getInboundActivities(): array {
    return (array) Activity::get(FALSE)
      ->addSelect('id', 'details', 'result', 'phone_number', 'status_id:name', 'source_contact_id', 'target_contact_id')
      ->addWhere('activity_type_id:name', '=', 'Inbound SMS')
      ->addOrderBy('id')
      ->execute();
  }

}
