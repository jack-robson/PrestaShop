<?php

require '/var/www/html/config/config.inc.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$context = Context::getContext();
$cookie = $context->cookie;

if (!$cookie->isSessionAlive() || !(bool) $cookie->logged || (int) $cookie->id_customer <= 0) {
    http_response_code(401);
    echo json_encode(['authenticated' => false]);
    exit;
}

echo json_encode([
    'authenticated' => true,
    'customerId' => (int) $cookie->id_customer,
    'email' => (string) $cookie->email,
]);
