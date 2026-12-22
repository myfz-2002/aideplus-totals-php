<?php
require_once __DIR__ . '/lib.php';

$config = stats_config();
$token = isset($_GET['token']) ? (string)$_GET['token'] : '';
if (!stats_hash_equals($config['admin_token'], $token)) {
    stats_set_http_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => false, 'error' => 'forbidden'));
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$days = isset($_GET['days']) ? (int)$_GET['days'] : null;
echo json_encode(stats_metrics($days));
