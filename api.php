<?php
// 加密统计接口：只接受 AES-256-CBC + HMAC-SHA256 密文，不接收明文设备 ID
require_once __DIR__ . '/lib.php';

try {
    if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
        throw new Exception('POST required');
    }

    $req = stats_read_request();
    $v = isset($req['v']) ? (string)$req['v'] : '';
    $iv = isset($req['iv']) ? (string)$req['iv'] : '';
    $data = isset($req['data']) ? (string)$req['data'] : '';
    $mac = isset($req['mac']) ? (string)$req['mac'] : '';

    if ($v !== '1' || $iv === '' || $data === '' || $mac === '') {
        throw new Exception('bad request');
    }

    $key = stats_key();
    $expect = stats_mac('1', $iv, $data, $key);
    if (!stats_hash_equals($expect, $mac)) {
        throw new Exception('bad mac');
    }

    $plain = stats_decrypt_payload($data, $iv, $key);
    if ($plain === false) {
        throw new Exception('decrypt failed');
    }

    $payload = json_decode($plain, true);
    if (!is_array($payload)) {
        throw new Exception('bad payload');
    }

    $metrics = stats_handle_batch($payload);
    stats_send_encrypted($metrics, 200);
} catch (Exception $e) {
    stats_send_encrypted(array('ok' => false, 'error' => $e->getMessage()), 400);
}
