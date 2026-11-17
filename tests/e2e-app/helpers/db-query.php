<?php

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$sql = $argv[1] ?? '';
if (empty($sql)) {
    echo json_encode([]);
    exit(0);
}

if (preg_match('/^\s*(insert|update|delete|drop|alter|create)\b/i', $sql)) {
    $results = \Illuminate\Support\Facades\DB::statement($sql);
    echo json_encode(['success' => (bool) $results]);
} else {
    $results = \Illuminate\Support\Facades\DB::select($sql);
    echo json_encode($results);
}
