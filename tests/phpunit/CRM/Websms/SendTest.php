<?php

use Civi\Api4\Activity;
use Civi\Api4\Contact;

/**
 * Sending messages, directly and through core (smsapi's Sms.send and mass SMS).
 *
 * @group headless
 */
class CRM_Websms_SendTest extends CRM_Websms_Test_WebsmsTestCase {

  private static CRM_Websms_Test_FakeApi $api;

  private int $providerId;

  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::$api = new CRM_Websms_Test_FakeApi();
  }

  public static function tearDownAfterClass(): void {
    if (isset(self::$api)) {
      self::$api->stop();
    }
    parent::tearDownAfterClass();
  }

  public function setUp(): void {
    parent::setUp();
    self::$api->reset();
    $this->providerId = $this->createProvider(['api_url' => self::$api->getUrl()]);
  }

  public function testSendPostsTextMessage(): void {
    $transferId = $this->getProvider()->send('+43 680 1234567', ['provider_id' => $this->providerId], 'Hello');

    $this->assertSame('005c94d5c1000ac11e4a', $transferId);
    $requests = self::$api->getRequests();
    $this->assertCount(1, $requests);
    $this->assertSame('POST', $requests[0]['method']);
    $this->assertSame('/json/smsmessaging/text', $requests[0]['uri']);
    $this->assertSame('Bearer secret-token', $requests[0]['headers']['authorization']);
    $this->assertSame('application/json;charset=UTF-8', $requests[0]['headers']['content-type']);
    $this->assertSame([
      'maxSmsPerMessage' => 5,
      'messageContent' => 'Hello',
      'recipientAddressList' => ['436801234567'],
    ], $this->getSentMessages()[0]);
  }

  public function testMaxSmsPerMessageSetting(): void {
    \Civi::settings()->set('websms_max_sms_per_message', 2);

    $this->getProvider()->send('436801234567', [], 'Hello');

    $this->assertSame(2, $this->getSentMessages()[0]['maxSmsPerMessage']);
  }

  public function recipientProvider(): array {
    return [
      'international with spaces' => ['+43 680 1234567', '436801234567'],
      // core's stripPhone() removes leading 1s (North American trunk prefix)
      'North American' => ['+1 202 555 0123', '2025550123'],
    ];
  }

  /**
   * @dataProvider recipientProvider
   */
  public function testRecipientFormat(string $recipient, string $expectedRecipient): void {
    $this->getProvider()->send($recipient, [], 'Hello');

    $this->assertSame([$expectedRecipient], $this->getSentMessages()[0]['recipientAddressList']);
  }

  public function rejectedRecipientProvider(): array {
    return [
      'international with 00 prefix' => ['0043 680 1234567'],
      'national' => ['0680 1234567'],
    ];
  }

  /**
   * The SDK only accepts international numbers without prefix.
   *
   * @dataProvider rejectedRecipientProvider
   */
  public function testRejectedRecipientIsNotSent(string $recipient): void {
    $exception = NULL;
    try {
      $this->getProvider()->send($recipient, [], 'Hello');
    }
    catch (Exception $e) {
      $exception = $e;
    }

    $this->assertInstanceOf(WebSmsCom_ParameterValidationException::class, $exception);
    $this->assertSame([], self::$api->getRequests());
  }

  public function errorProvider(): array {
    return [
      'API error' => [
        200,
        ['statusCode' => 4019, 'statusMessage' => 'Invalid recipient'],
        WebSmsCom_ApiException::class,
        'Invalid recipient',
      ],
      'invalid token' => [
        401,
        '',
        WebSmsCom_AuthorizationFailedException::class,
        'Authentication failed. Invalid access token.',
      ],
      'server error' => [
        500,
        'Internal Server Error',
        WebSmsCom_HttpConnectionException::class,
        "Response HTTP Status: 500\nInternal Server Error",
      ],
    ];
  }

  /**
   * Errors are SDK exceptions, not CRM_Core_Exception.
   *
   * @dataProvider errorProvider
   *
   * @param int $status
   * @param array|string $body
   * @param string $expectedException
   * @param string $expectedMessage
   */
  public function testApiErrorThrowsSdkException(int $status, $body, string $expectedException, string $expectedMessage): void {
    self::$api->respond($status, $body);

    $exception = NULL;
    try {
      $this->getProvider()->send('436801234567', [], 'Hello');
    }
    catch (Exception $e) {
      $exception = $e;
    }

    $this->assertInstanceOf($expectedException, $exception);
    $this->assertNotInstanceOf(CRM_Core_Exception::class, $exception);
    $this->assertSame($expectedMessage, $exception->getMessage());
  }

  public function testMissingCredentialsThrow(): void {
    $this->providerId = $this->createProvider(['api_url' => self::$api->getUrl(), 'password' => '']);

    $exception = NULL;
    try {
      $this->getProvider()->send('436801234567', [], 'Hello');
    }
    catch (Exception $e) {
      $exception = $e;
    }

    $this->assertInstanceOf(Exception::class, $exception);
    $this->assertSame(Exception::class, get_class($exception));
    $this->assertSame('password and api_url need to be set to use the websms provider', $exception->getMessage());
    $this->assertSame([], self::$api->getRequests());
  }

  /**
   * Core's single SMS, as sent by smsapi's Sms.send API.
   */
  public function testSendSmsActivity(): void {
    $contactId = $this->createContactWithMobile('+43 680 1234567');

    [$sent, $activityId] = $this->sendSms($contactId, '+43 680 1234567', 'Hello {contact.first_name}');

    $this->assertTrue($sent);
    $this->assertSame([
      'maxSmsPerMessage' => 5,
      'messageContent' => 'Hello Anna',
      'recipientAddressList' => ['436801234567'],
    ], $this->getSentMessages()[0]);
    $activity = Activity::get(FALSE)
      ->addSelect('activity_type_id:name', 'target_contact_id')
      ->addWhere('id', '=', $activityId)
      ->execute()
      ->single();
    $this->assertSame('SMS', $activity['activity_type_id:name']);
    $this->assertSame([$contactId], array_map('intval', $activity['target_contact_id']));
  }

  /**
   * Core only catches CRM_Core_Exception, so SDK exceptions reach the caller.
   */
  public function testSendSmsApiErrorEscapes(): void {
    self::$api->respond(200, ['statusCode' => 4019, 'statusMessage' => 'Invalid recipient']);
    $contactId = $this->createContactWithMobile('+43 680 1234567');

    $this->expectException(WebSmsCom_ApiException::class);
    $this->sendSms($contactId, '+43 680 1234567', 'Hello');
  }

  public function testMassSms(): void {
    $contactIds = [
      $this->createContactWithMobile('+43 680 1111111'),
      $this->createContactWithMobile('+43 680 2222222'),
    ];
    $mailingId = $this->scheduleMassSms($contactIds, 'Hello {contact.first_name}');

    civicrm_api3('Job', 'process_sms', []);

    $sent = $this->getSentMessages();
    usort($sent, function ($a, $b) {
      return $a['recipientAddressList'] <=> $b['recipientAddressList'];
    });
    $this->assertSame([
      ['maxSmsPerMessage' => 5, 'messageContent' => 'Hello Anna', 'recipientAddressList' => ['436801111111']],
      ['maxSmsPerMessage' => 5, 'messageContent' => 'Hello Anna', 'recipientAddressList' => ['436802222222']],
    ], $sent);
    $this->assertSame(2, (int) CRM_Core_DAO::singleValueQuery('
      SELECT COUNT(*) FROM civicrm_mailing_event_delivered d
      INNER JOIN civicrm_mailing_event_queue q ON q.id = d.event_queue_id
      INNER JOIN civicrm_mailing_job j ON j.id = q.job_id
      WHERE j.mailing_id = %1', [1 => [$mailingId, 'Integer']]));
  }

  /**
   * Mass SMS (CRM_Mailing_BAO_SMSJob) only catches CRM_Core_Exception: an SDK
   * exception aborts the job after the first recipient.
   */
  public function testMassSmsApiErrorAbortsJob(): void {
    self::$api->respond(200, ['statusCode' => 4019, 'statusMessage' => 'Invalid recipient']);
    $contactIds = [
      $this->createContactWithMobile('+43 680 1111111'),
      $this->createContactWithMobile('+43 680 2222222'),
    ];
    $this->scheduleMassSms($contactIds, 'Hello');

    try {
      civicrm_api3('Job', 'process_sms', []);
      $this->fail('Expected an exception');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertStringContainsString('Invalid recipient', $e->getMessage());
    }
    $this->assertCount(1, self::$api->getRequests());
  }

  /**
   * JSON bodies of the requests to the API, with sorted keys.
   */
  private function getSentMessages(): array {
    return array_map(function ($request) {
      $message = json_decode($request['body'], TRUE);
      ksort($message);
      return $message;
    }, self::$api->getRequests());
  }

  private function getProvider(): CRM_SMS_Provider {
    return CRM_SMS_Provider::singleton(['provider_id' => $this->providerId]);
  }

  private function createContactWithMobile(string $phone): int {
    return (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Anna')
      ->addValue('last_name', 'Example')
      ->addChain('phone', \Civi\Api4\Phone::create(FALSE)
        ->addValue('contact_id', '$id')
        ->addValue('phone', $phone)
        ->addValue('phone_type_id:name', 'Mobile')
        ->addValue('is_primary', TRUE)
      )
      ->execute()
      ->first()['id'];
  }

  /**
   * Send one SMS the way smsapi's Sms.send does.
   *
   * @return array
   *   [$sent, $activityId, $success] from CRM_Activity_BAO_Activity::sendSMS()
   */
  private function sendSms(int $contactId, string $phone, string $text): array {
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['send SMS'];
    $contactDetails = [
      $contactId => [
        'contact_id' => $contactId,
        'phone_id' => 0,
        'phone' => $phone,
        'phone_type_id' => CRM_Core_PseudoConstant::getKey('CRM_Core_BAO_Phone', 'phone_type_id', 'Mobile'),
      ],
    ];
    $activityParams = [
      'html_message' => $text,
      'text_message' => $text,
      'sms_text_message' => $text,
      'activity_subject' => 'Test SMS',
    ];
    $smsParams = ['provider_id' => $this->providerId];
    $contactIds = [$contactId];
    return CRM_Activity_BAO_Activity::sendSMS($contactDetails, $activityParams, $smsParams, $contactIds, $contactId);
  }

  private function scheduleMassSms(array $contactIds, string $text): int {
    // Mass SMS has no opt-out link or postal address.
    \Civi::settings()->set('disable_mandatory_tokens_check', TRUE);
    $groupId = (int) civicrm_api3('Group', 'create', ['title' => 'SMS recipients ' . uniqid()])['id'];
    foreach ($contactIds as $contactId) {
      civicrm_api3('GroupContact', 'create', ['group_id' => $groupId, 'contact_id' => $contactId]);
    }
    return (int) civicrm_api3('Mailing', 'create', [
      'name' => 'Mass SMS',
      'subject' => 'Mass SMS',
      'header_id' => '',
      'footer_id' => '',
      'sms_provider_id' => $this->providerId,
      'body_text' => $text,
      'groups' => ['include' => [$groupId]],
      'scheduled_date' => 'now',
      'scheduled_id' => $contactIds[0],
      'created_id' => $contactIds[0],
    ])['id'];
  }

}
