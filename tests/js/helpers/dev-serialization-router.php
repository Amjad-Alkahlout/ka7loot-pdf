<?php

$uri = $_SERVER['REQUEST_URI'] ?? '';

if (str_contains($uri, '/dev-slow')) {
    sleep(2);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'slow_done', 'time' => microtime(true)]);
    exit;
}

if (str_contains($uri, '/dev-fast')) {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'fast_done', 'time' => microtime(true)]);
    exit;
}

http_response_code(404);
echo 'Not Found';
