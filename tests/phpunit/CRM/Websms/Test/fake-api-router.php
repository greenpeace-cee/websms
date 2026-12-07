<?php

/**
 * Router script for CRM_Websms_Test_FakeApi (PHP built-in web server).
 */

$dir = getenv('WEBSMS_FAKE_API_DIR');
file_put_contents($dir . '/requests.jsonl', json_encode([
  'method' => $_SERVER['REQUEST_METHOD'],
  'uri' => $_SERVER['REQUEST_URI'],
  'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
  'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);

$response = json_decode(file_get_contents($dir . '/response.json'), TRUE);
http_response_code($response['status']);
header('Content-Type: ' . $response['content_type']);
echo $response['body'];
