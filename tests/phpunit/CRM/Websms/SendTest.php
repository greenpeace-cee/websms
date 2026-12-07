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

  public function testEachProviderUsesItsOwnSettings(): void {
    $otherProviderId = $this->createProvider(['api_url' => self::$api->getUrl(), 'password' => 'other-token']);

    $this->getProvider()->send('436801234567', [], 'Hello');
    CRM_SMS_Provider::singleton(['provider_id' => $otherProviderId])->send('436801234567', [], 'Hello');

    $headers = array_column(self::$api->getRequests(), 'headers');
    $this->assertSame(['Bearer secret-token', 'Bearer other-token'], array_column($headers, 'authorization'));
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
   * The API only accepts international numbers without prefix.
   *
   * @dataProvider rejectedRecipientProvider
   */
  public function testRejectedRecipientIsNotSent(string $recipient): void {
    [$exception] = $this->sendAndCatch($recipient);

    $this->assertInstanceOf(CRM_Core_Exception::class, $exception);
    $this->assertStringStartsWith("Recipient '", $exception->getMessage());
    $this->assertSame([], self::$api->getRequests());
  }

  public function errorProvider(): array {
    return [
      'rejected recipient' => [
        ['statusCode' => 4019, 'statusMessage' => 'Invalid recipient'],
        200,
        TRUE,
        'Invalid recipient',
      ],
      'API internal error' => [
        ['statusCode' => 5000, 'statusMessage' => 'Internal error'],
        200,
        FALSE,
        'API error 5000: Internal error',
      ],
      'unreadable response' => [
        'Connection established',
        200,
        FALSE,
        'Unexpected response: Connection established',
      ],
      'invalid token' => [
        '',
        401,
        FALSE,
        'Authentication failed: invalid API token',
      ],
      'server error' => [
        'Internal Server Error',
        500,
        FALSE,
        'Unexpected HTTP status 500: Internal Server Error',
      ],
      'transfer ID not a string' => [
        ['statusCode' => 2000, 'statusMessage' => 'OK', 'transferId' => ['x']],
        200,
        FALSE,
        'Unexpected response: {"statusCode":2000,"statusMessage":"OK","transferId":["x"]}',
      ],
      'success without transfer ID' => [
        ['statusCode' => 2000, 'statusMessage' => 'OK'],
        200,
        FALSE,
        'Unexpected response: {"statusCode":2000,"statusMessage":"OK"}',
      ],
    ];
  }

  /**
   * Rejections throw CRM_Core_Exception, provider errors RuntimeException.
   *
   * @dataProvider errorProvider
   *
   * @param array|string $body
   * @param int $status
   * @param bool $isRejection
   * @param string $expectedMessage
   */
  public function testErrorIsThrownAndLogged($body, int $status, bool $isRejection, string $expectedMessage): void {
    self::$api->respond($status, $body);

    [$exception, $log] = $this->sendAndCatch('+43 680 1234567');

    $this->assertSame($isRejection ? CRM_Core_Exception::class : RuntimeException::class, $exception ? get_class($exception) : NULL);
    $this->assertSame($expectedMessage, $exception->getMessage());
    $this->assertSame(["[websms] Sending a message to +43 680 1234567 failed: {$expectedMessage}"], $log);
  }

  public function configurationErrorProvider(): array {
    return [
      'no token' => [
        ['password' => ''],
        5,
        'password and api_url need to be set to use the websms provider',
      ],
      'no SMS per message' => [
        [],
        0,
        'websms_max_sms_per_message must be at least 1',
      ],
    ];
  }

  /**
   * Configuration errors are provider errors: nothing is sent.
   *
   * @dataProvider configurationErrorProvider
   */
  public function testConfigurationError(array $providerParams, int $maxSmsPerMessage, string $expectedMessage): void {
    $this->providerId = $this->createProvider($providerParams + ['api_url' => self::$api->getUrl()]);
    \Civi::settings()->set('websms_max_sms_per_message', $maxSmsPerMessage);

    [$exception, $log] = $this->sendAndCatch('436801234567');

    $this->assertSame(RuntimeException::class, $exception ? get_class($exception) : NULL);
    $this->assertSame($expectedMessage, $exception->getMessage());
    $this->assertSame(["[websms] Sending a message to 436801234567 failed: {$expectedMessage}"], $log);
    $this->assertSame([], self::$api->getRequests());
  }

  public static function requestErrorProvider(): array {
    return [
      // Nothing listens on port 9 (discard) of the loopback interface.
      'connection refused' => ['http://127.0.0.1:9/'],
      'malformed URL' => ['http:///json'],
    ];
  }

  /**
   * @dataProvider requestErrorProvider
   */
  public function testRequestErrorIsProviderError(string $apiUrl): void {
    $this->providerId = $this->createProvider(['api_url' => $apiUrl]);

    [$exception] = $this->sendAndCatch('436801234567');

    $this->assertSame(RuntimeException::class, $exception ? get_class($exception) : NULL);
    $this->assertStringStartsWith('Request to the websms API failed: ', $exception->getMessage());
  }

  public function testInvalidUtf8IsRejected(): void {
    [$exception] = $this->sendAndCatch('436801234567', "Gr\xFC\xDFe");

    $this->assertInstanceOf(CRM_Core_Exception::class, $exception);
    $this->assertStringStartsWith("The message can't be sent: ", $exception->getMessage());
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

  public function testSendSmsReportsApiError(): void {
    self::$api->respond(200, ['statusCode' => 4019, 'statusMessage' => 'Invalid recipient']);
    $contactId = $this->createContactWithMobile('+43 680 1234567');

    [$sent, , $successCount] = $this->sendSms($contactId, '+43 680 1234567', 'Hello');

    $this->assertSame(['Invalid recipient'], $sent);
    $this->assertSame(0, $successCount);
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
    $this->assertSame(2, $this->countDeliveries($mailingId));
  }

  /**
   * A failed recipient is skipped, the job continues with the next one.
   */
  public function testMassSmsContinuesAfterApiError(): void {
    self::$api->respond(200, ['statusCode' => 4019, 'statusMessage' => 'Invalid recipient']);
    $contactIds = [
      $this->createContactWithMobile('+43 680 1111111'),
      $this->createContactWithMobile('+43 680 2222222'),
    ];
    $mailingId = $this->scheduleMassSms($contactIds, 'Hello');

    civicrm_api3('Job', 'process_sms', []);

    $this->assertCount(2, self::$api->getRequests());
    $this->assertSame(0, $this->countDeliveries($mailingId));
    $this->assertSame('Complete', $this->getJobStatus($mailingId));
  }

  /**
   * A provider error stops the job, so the next run sends the rest.
   */
  public function testMassSmsStopsOnProviderError(): void {
    self::$api->respond(401, '');
    $contactIds = [
      $this->createContactWithMobile('+43 680 1111111'),
      $this->createContactWithMobile('+43 680 2222222'),
    ];
    $mailingId = $this->scheduleMassSms($contactIds, 'Hello');

    $exception = NULL;
    try {
      civicrm_api3('Job', 'process_sms', []);
    }
    catch (CRM_Core_Exception $e) {
      $exception = $e;
    }

    $this->assertNotNull($exception);
    $this->assertStringContainsString('Authentication failed', $exception->getMessage());
    $this->assertCount(1, self::$api->getRequests());
    $this->assertSame('Running', $this->getJobStatus($mailingId));

    self::$api->reset();
    civicrm_api3('Job', 'process_sms', []);

    $this->assertCount(2, self::$api->getRequests());
    $this->assertSame(2, $this->countDeliveries($mailingId));
    $this->assertSame('Complete', $this->getJobStatus($mailingId));
  }

  /**
   * Send a message and return the exception and the error messages logged.
   */
  private function sendAndCatch(string $recipient, string $message = 'Hello'): array {
    $exception = NULL;
    $log = CRM_Websms_Test_LogCapture::start();
    try {
      $this->getProvider()->send($recipient, [], $message);
    }
    catch (Exception $e) {
      $exception = $e;
    }
    finally {
      $log->stop();
    }
    return [$exception, $log->getMessages('error')];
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

  private function getJobStatus(int $mailingId): string {
    return CRM_Core_DAO::singleValueQuery('
      SELECT status FROM civicrm_mailing_job
      WHERE mailing_id = %1 AND parent_id IS NULL', [1 => [$mailingId, 'Integer']]);
  }

  private function countDeliveries(int $mailingId): int {
    return (int) CRM_Core_DAO::singleValueQuery('
      SELECT COUNT(*) FROM civicrm_mailing_event_delivered d
      INNER JOIN civicrm_mailing_event_queue q ON q.id = d.event_queue_id
      INNER JOIN civicrm_mailing_job j ON j.id = q.job_id
      WHERE j.mailing_id = %1', [1 => [$mailingId, 'Integer']]);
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
