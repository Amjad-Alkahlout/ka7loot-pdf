<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use setasign\Fpdi\Fpdi;

$action = $argv[1] ?? null;

if ($action === 'make-images') {
    $targetDir = $argv[2];
    $count = (int) ($argv[3] ?? 6);
    $prefix = $argv[4] ?? 'img';

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }

    $formats = ['jpg', 'png', 'webp'];
    $files = [];

    for ($i = 0; $i < $count; $i++) {
        $format = $formats[$i % count($formats)];
        $filename = sprintf('%s_%03d.%s', $prefix, $i + 1, $format);
        $filepath = $targetDir . '/' . $filename;

        // Distinct dimension and colors
        $w = 300 + ($i * 50);
        $h = 200 + ($i * 40);
        $im = imagecreatetruecolor($w, $h);

        $r = ($i * 47) % 256;
        $g = ($i * 83) % 256;
        $b = ($i * 127) % 256;
        $bg = imagecolorallocate($im, $r, $g, $b);
        imagefilledrectangle($im, 0, 0, $w, $h, $bg);

        $textColor = imagecolorallocate($im, 255 - $r, 255 - $g, 255 - $b);
        imagestring($im, 5, 20, 20, "Image #" . ($i + 1) . " ({$format}) {$w}x{$h}", $textColor);

        if ($format === 'jpg') {
            imagejpeg($im, $filepath, 85);
        } elseif ($format === 'png') {
            imagepng($im, $filepath);
        } elseif ($format === 'webp') {
            imagewebp($im, $filepath, 85);
        }
        imagedestroy($im);
        $files[] = $filepath;
    }

    echo json_encode($files);
    exit(0);
}

if ($action === 'make-sized-pdfs') {
    $targetDir = $argv[2];
    $count = (int) ($argv[3] ?? 5);
    $prefix = $argv[4] ?? 'sized';

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }

    // Distinct sizes in points [width, height]
    $sizes = [
        [200, 300],
        [300, 450],
        [400, 500],
        [500, 600],
        [600, 750],
        [700, 800],
    ];

    $files = [];

    for ($i = 0; $i < $count; $i++) {
        $size = $sizes[$i % count($sizes)];
        $w = $size[0];
        $h = $size[1];
        $filename = sprintf('%s_%03d_%dx%d.pdf', $prefix, $i + 1, $w, $h);
        $filepath = $targetDir . '/' . $filename;

        $pdf = new Fpdi('P', 'pt', [$w, $h]);
        $pdf->AddPage('P', [$w, $h]);
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->Cell(0, 30, sprintf('PDF #%d (Size: %dx%d pt)', $i + 1, $w, $h), 0, 1, 'C');
        $pdf->Output($filepath, 'F');

        $files[] = [
            'path' => $filepath,
            'width' => $w,
            'height' => $h,
        ];
    }

    echo json_encode($files);
    exit(0);
}

if ($action === 'make-large-pdf') {
    $targetFile = $argv[2];
    $targetBytes = (int) ($argv[3] ?? (40 * 1024 * 1024));

    $dir = dirname($targetFile);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    $pdf = new Fpdi('P', 'pt', [400, 400]);
    $pdf->AddPage('P', [400, 400]);
    $pdf->SetFont('Helvetica', 'B', 14);
    $pdf->Cell(0, 20, 'Large PDF for testing', 0, 1);
    $basePdf = $pdf->Output('', 'S');

    // In PDF specification, comment lines begin with % and can be placed before %%EOF
    // However, FPDI parses cross references. If we place comment before xref or trailer,
    // the byte offsets in xref would need to be preserved or FPDI needs to find xref.
    // In FPDF output, xref is near the end:
    // xref\n...trailer\n<<...>>\nstartxref\n...\n%%EOF
    // We can insert a large stream object inside the body before xref!
    // Or we can add an unreferenced large object:
    // 99 0 obj\n<< /Length ... >>\nstream\n...data...\nendstream\nendobj\n
    // Let's add an unreferenced stream object right before `xref`
    $xrefPos = strpos($basePdf, 'xref');
    if ($xrefPos === false) {
        throw new RuntimeException("Could not find xref in FPDF output");
    }

    $head = substr($basePdf, 0, $xrefPos);
    $tail = substr($basePdf, $xrefPos);

    $streamLength = max(100, $targetBytes - strlen($basePdf) - 100);
    $chunk = str_repeat('A', 65536);
    $fullChunks = (int) ($streamLength / 65536);
    $remainder = $streamLength % 65536;

    $fp = fopen($targetFile, 'wb');
    fwrite($fp, $head);
    fwrite($fp, "99 0 obj\n<< /Length " . $streamLength . " >>\nstream\n");
    for ($c = 0; $c < $fullChunks; $c++) {
        fwrite($fp, $chunk);
    }
    if ($remainder > 0) {
        fwrite($fp, str_repeat('A', $remainder));
    }
    fwrite($fp, "\nendstream\nendobj\n");

    // Because we shifted xref position, we must update startxref in the tail!
    $addedLen = strlen("99 0 obj\n<< /Length " . $streamLength . " >>\nstream\n") + $streamLength + strlen("\nendstream\nendobj\n");
    
    // In tail: startxref\n<offset>\n%%EOF
    $tail = preg_replace_callback('/startxref\s+(\d+)\s+%%EOF/', function ($m) use ($addedLen) {
        $oldOffset = (int) $m[1];
        $newOffset = $oldOffset + $addedLen;
        return "startxref\n{$newOffset}\n%%EOF";
    }, $tail);

    fwrite($fp, $tail);
    fclose($fp);

    echo json_encode(['path' => $targetFile, 'size' => filesize($targetFile)]);
    exit(0);
}

echo "Unknown action: " . $action;
exit(1);
