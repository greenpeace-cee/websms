<?php

/**
 * A local HTTP server standing in for the websms API.
 *
 * Runs PHP's built-in web server with fake-api-router.php, which records every
 * request and answers with the response set by respond().
 */
class CRM_Websms_Test_FakeApi {

  /**
   * @var resource
   */
  private $process;

  private string $dir;

  private int $port;

  public function __construct() {
    $this->dir = sys_get_temp_dir() . '/websms-fake-api-' . bin2hex(random_bytes(6));
    mkdir($this->dir);
    $this->port = self::findFreePort();
    $command = [
      PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/fake-api-router.php',
    ];
    $command = implode(' ', array_map('escapeshellarg', $command));
    $env = ['WEBSMS_FAKE_API_DIR' => $this->dir] + getenv();
    $this->process = proc_open('exec ' . $command, [
      0 => ['file', '/dev/null', 'r'],
      1 => ['file', $this->dir . '/server.log', 'a'],
      2 => ['file', $this->dir . '/server.log', 'a'],
    ], $pipes, NULL, $env);
    // Also stop the server if PHPUnit exits without tearDownAfterClass().
    register_shutdown_function([$this, 'stop']);
    try {
      $this->waitUntilReady();
    }
    catch (RuntimeException $e) {
      $log = (string) @file_get_contents($this->dir . '/server.log');
      $this->stop();
      throw new RuntimeException($e->getMessage() . ': ' . $log);
    }
    $this->reset();
  }

  public function getUrl(): string {
    return "http://127.0.0.1:{$this->port}/";
  }

  /**
   * Clear recorded requests and answer with a successful send response.
   */
  public function reset(): void {
    @unlink($this->dir . '/requests.jsonl');
    $this->respond(200, [
      'statusCode' => 2000,
      'statusMessage' => 'OK',
      'transferId' => '005c94d5c1000ac11e4a',
      'clientMessageId' => NULL,
      'smsCount' => 1,
    ]);
  }

  /**
   * Set the response for the following requests.
   *
   * @param int $status
   *   HTTP status
   * @param array|string $body
   *   Arrays are sent as JSON.
   * @param string $contentType
   */
  public function respond(int $status, $body, string $contentType = 'application/json;charset=UTF-8'): void {
    file_put_contents($this->dir . '/response.json', json_encode([
      'status' => $status,
      'content_type' => $contentType,
      'body' => is_array($body) ? json_encode($body) : $body,
    ]));
  }

  /**
   * Requests received since the last reset().
   *
   * @return array[]
   *   Each with keys method, uri, headers (lowercase names) and body.
   */
  public function getRequests(): array {
    $file = $this->dir . '/requests.jsonl';
    if (!file_exists($file)) {
      return [];
    }
    $lines = array_filter(explode("\n", file_get_contents($file)));
    return array_map(function ($line) {
      return json_decode($line, TRUE);
    }, array_values($lines));
  }

  public function stop(): void {
    if (is_resource($this->process)) {
      proc_terminate($this->process);
      proc_close($this->process);
    }
    if (is_dir($this->dir)) {
      foreach (glob($this->dir . '/*') as $file) {
        unlink($file);
      }
      rmdir($this->dir);
    }
  }

  private static function findFreePort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($socket, FALSE);
    fclose($socket);
    return (int) substr($name, strrpos($name, ':') + 1);
  }

  private function waitUntilReady(): void {
    for ($i = 0; $i < 50; $i++) {
      if (!proc_get_status($this->process)['running']) {
        throw new RuntimeException('Fake websms API exited');
      }
      $connection = @fsockopen('127.0.0.1', $this->port);
      if ($connection) {
        fclose($connection);
        return;
      }
      usleep(100000);
    }
    throw new RuntimeException('Fake websms API did not start');
  }

}
