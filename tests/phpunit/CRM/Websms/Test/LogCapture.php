<?php

use Psr\Log\AbstractLogger;

/**
 * Collects messages logged through Civi::log() while active.
 *
 * Replaces the channels of core's log manager (a private property), so only
 * use it where the log output is the behaviour under test.
 */
class CRM_Websms_Test_LogCapture extends AbstractLogger {

  public array $records = [];

  private array $originalChannels = [];

  public static function start(): self {
    $capture = new self();
    $manager = \Civi::container()->get('psr_log_manager');
    $capture->originalChannels = \Closure::bind(function () {
      return $this->channels;
    }, $manager, get_class($manager))();
    \Closure::bind(function ($logger) {
      $this->channels = ['default' => $logger];
    }, $manager, get_class($manager))($capture);
    return $capture;
  }

  public function stop(): void {
    $manager = \Civi::container()->get('psr_log_manager');
    $original = $this->originalChannels;
    \Closure::bind(function () use ($original) {
      $this->channels = $original;
    }, $manager, get_class($manager))();
  }

  public function log($level, $message, array $context = []): void {
    $this->records[] = ['level' => $level, 'message' => (string) $message];
  }

  /**
   * Messages logged with the given level.
   */
  public function getMessages(string $level): array {
    return array_values(array_column(array_filter($this->records, function ($record) use ($level) {
      return $record['level'] === $level;
    }), 'message'));
  }

}
