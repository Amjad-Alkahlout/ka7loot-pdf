<?php

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$jobId = $argv[1] ?? '';
$fileId = $argv[2] ?? '';
$token = $argv[3] ?? '';
$arabicName = $argv[4] ?? 'تقرير_الميزانية_2026.pdf';

if (empty($jobId) || empty($fileId) || empty($token)) {
    echo json_encode(['error' => 'missing_parameters']);
    exit(1);
}

$storage = app(\App\Services\File\FileStorageManager::class);
$jobDir = $storage->getJobDirectory($jobId);
file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'output.pdf', "%PDF-1.4\n%test\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

\Illuminate\Support\Facades\DB::table('file_jobs')->insert([
    'id' => $jobId,
    'tool_type' => 'merge-pdf',
    'status' => 'completed',
    'download_token' => $token,
    'expires_at' => now()->addHour()->toDateTimeString(),
    'created_at' => now()->toDateTimeString(),
    'updated_at' => now()->toDateTimeString(),
]);

\Illuminate\Support\Facades\DB::table('processed_files')->insert([
    'id' => $fileId,
    'file_job_id' => $jobId,
    'stored_filename' => 'output.pdf',
    'original_name' => $arabicName,
    'mime_type' => 'application/pdf',
    'original_size_bytes' => 100,
    'processed_size_bytes' => 100,
    'download_count' => 0,
    'created_at' => now()->toDateTimeString(),
    'updated_at' => now()->toDateTimeString(),
]);

echo json_encode(['success' => true, 'dir' => $jobDir]);
