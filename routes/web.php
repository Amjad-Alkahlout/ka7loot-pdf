<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ClerkAuthController;
use App\Http\Controllers\FileDownloadController;
use App\Http\Controllers\PdfPreviewController;
use App\Http\Controllers\PublicShareDownloadController;
use App\Http\Controllers\UploadSessionController;
use App\Livewire\Tools\ChangeImageBackgroundComponent;
use App\Livewire\Tools\CompressImageComponent;
use App\Livewire\Tools\CompressPdfComponent;
use App\Livewire\Tools\ConvertImageComponent;
use App\Livewire\Tools\EditPdfComponent;
use App\Livewire\Tools\JpgToPdfComponent;
use App\Livewire\Tools\HeicToPdfComponent;
use App\Livewire\Tools\MergePdfComponent;
use App\Livewire\Tools\OrganizePdfComponent;
use App\Livewire\Tools\PdfToJpgComponent;
use App\Livewire\Tools\PdfToPngComponent;
use App\Livewire\Tools\ProtectPdfComponent;
use App\Livewire\Tools\RemoveImageBackgroundComponent;
use App\Livewire\Tools\ResizeImageComponent;
use App\Livewire\Tools\SignPdfComponent;
use App\Livewire\Tools\SplitPdfComponent;
use App\Livewire\Tools\UnlockPdfComponent;
use App\Models\UploadSession;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return view('pages.home');
})->name('home');

Route::post('/auth/logout', [ClerkAuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');
Route::post('/auth/sync', [ClerkAuthController::class, 'sync'])
    ->middleware('auth')
    ->name('auth.sync');
Route::get('/account', [AccountController::class, 'show'])
    ->middleware('auth')
    ->name('account');
Route::delete('/account', [AccountController::class, 'destroy'])
    ->middleware(['auth', 'throttle:account-deletion'])
    ->name('account.destroy');

// PDF Tools
Route::get('/merge-pdf', MergePdfComponent::class)->name('tools.merge-pdf');
Route::get('/split-pdf', SplitPdfComponent::class)->name('tools.split-pdf');
Route::get('/compress-pdf', CompressPdfComponent::class)->name('tools.compress-pdf');
Route::get('/pdf-to-jpg', PdfToJpgComponent::class)->name('tools.pdf-to-jpg');
Route::get('/pdf-to-png', PdfToPngComponent::class)->name('tools.pdf-to-png');
Route::get('/jpg-to-pdf', JpgToPdfComponent::class)->name('tools.jpg-to-pdf');
Route::get('/heic-to-pdf', HeicToPdfComponent::class)->name('tools.heic-to-pdf');
Route::get('/tools/pdf-preview', [PdfPreviewController::class, 'show'])->name('tools.pdf-preview');
Route::get('/tools/signature-preview', [PdfPreviewController::class, 'showSignature'])->name('tools.signature-preview');
Route::get('/organize-pdf', OrganizePdfComponent::class)->name('tools.organize-pdf');
Route::get('/protect-pdf', ProtectPdfComponent::class)->name('tools.protect-pdf');
Route::get('/unlock-pdf', UnlockPdfComponent::class)->name('tools.unlock-pdf');
Route::get('/sign-pdf', SignPdfComponent::class)->name('tools.sign-pdf');
Route::get('/edit-pdf', EditPdfComponent::class)->name('tools.edit-pdf');

// Image Tools
Route::get('/compress-image', CompressImageComponent::class)->name('tools.compress-image');
Route::get('/resize-image', ResizeImageComponent::class)->name('tools.resize-image');
Route::get('/convert-image', ConvertImageComponent::class)->name('tools.convert-image');
Route::get('/remove-background', RemoveImageBackgroundComponent::class)->name('tools.remove-background');
Route::get('/change-background', ChangeImageBackgroundComponent::class)->name('tools.change-background');

// Legal & Trust Pages
Route::get('/privacy-policy', function () {
    return view('pages.privacy-policy');
})->name('privacy-policy');

Route::get('/terms-of-service', function () {
    return view('pages.terms-of-service');
})->name('terms-of-service');

Route::get('/security', function () {
    return view('pages.security');
})->name('security');

Route::get('/about', function () {
    return view('pages.about');
})->name('about');

Route::get('/contact', function () {
    return view('pages.contact');
})->name('contact');

// SEO XML Sitemap
Route::get('/sitemap.xml', function () {
    $baseUrl = rtrim((string) config('app.url', 'https://ka7lootpdf.me'), '/');
    if (!str_contains($baseUrl, 'ka7lootpdf.me')) {
        $baseUrl = 'https://ka7lootpdf.me';
    } elseif (str_starts_with($baseUrl, 'http://')) {
        $baseUrl = 'https://' . substr($baseUrl, 7);
    }

    $routes = [
        'home'                    => ['path' => '/',                   'priority' => '1.0', 'changefreq' => 'daily'],
        'tools.merge-pdf'         => ['path' => '/merge-pdf',         'priority' => '0.9', 'changefreq' => 'weekly'],
        'tools.split-pdf'         => ['path' => '/split-pdf',         'priority' => '0.9', 'changefreq' => 'weekly'],
        'tools.compress-pdf'      => ['path' => '/compress-pdf',      'priority' => '0.9', 'changefreq' => 'weekly'],
        'tools.pdf-to-jpg'        => ['path' => '/pdf-to-jpg',        'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.pdf-to-png'        => ['path' => '/pdf-to-png',        'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.jpg-to-pdf'        => ['path' => '/jpg-to-pdf',        'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.heic-to-pdf'       => ['path' => '/heic-to-pdf',     'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.organize-pdf'      => ['path' => '/organize-pdf',      'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.protect-pdf'       => ['path' => '/protect-pdf',       'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.unlock-pdf'        => ['path' => '/unlock-pdf',        'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.sign-pdf'          => ['path' => '/sign-pdf',          'priority' => '0.9', 'changefreq' => 'weekly'],
        'tools.edit-pdf'          => ['path' => '/edit-pdf',          'priority' => '0.9', 'changefreq' => 'weekly'],
        'tools.compress-image'    => ['path' => '/compress-image',    'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.resize-image'      => ['path' => '/resize-image',      'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.convert-image'     => ['path' => '/convert-image',     'priority' => '0.8', 'changefreq' => 'weekly'],
        'tools.remove-background' => ['path' => '/remove-background', 'priority' => '0.9', 'changefreq' => 'weekly'],
        'tools.change-background' => ['path' => '/change-background', 'priority' => '0.8', 'changefreq' => 'weekly'],
        'about'                   => ['path' => '/about',             'priority' => '0.5', 'changefreq' => 'monthly'],
        'contact'                 => ['path' => '/contact',           'priority' => '0.5', 'changefreq' => 'monthly'],
        'privacy-policy'          => ['path' => '/privacy-policy',    'priority' => '0.5', 'changefreq' => 'monthly'],
        'terms-of-service'        => ['path' => '/terms-of-service',  'priority' => '0.5', 'changefreq' => 'monthly'],
        'security'                => ['path' => '/security',          'priority' => '0.5', 'changefreq' => 'monthly'],
    ];

    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($routes as $routeInfo) {
        $loc = $routeInfo['path'] === '/' ? $baseUrl : $baseUrl . $routeInfo['path'];
        $xml .= "  <url>\n";
        $xml .= "    <loc>{$loc}</loc>\n";
        $xml .= "    <changefreq>{$routeInfo['changefreq']}</changefreq>\n";
        $xml .= "    <priority>{$routeInfo['priority']}</priority>\n";
        $xml .= "  </url>\n";
    }
    $xml .= '</urlset>';

    return response($xml, 200, [
        'Content-Type'  => 'application/xml',
        'Cache-Control' => 'public, max-age=3600',
    ]);
})->name('sitemap');

// Robots.txt
Route::get('/robots.txt', function () {
    $baseUrl = rtrim((string) config('app.url', 'https://ka7lootpdf.me'), '/');
    if (!str_contains($baseUrl, 'ka7lootpdf.me')) {
        $baseUrl = 'https://ka7lootpdf.me';
    } elseif (str_starts_with($baseUrl, 'http://')) {
        $baseUrl = 'https://' . substr($baseUrl, 7);
    }

    $content = "User-agent: *\n";
    $content .= "Disallow: /download/\n";
    $content .= "Disallow: /s/\n";
    $content .= "Disallow: /job/\n";
    $content .= "Disallow: /share/\n";
    $content .= "Disallow: /lang/\n";
    $content .= "Disallow: /livewire/\n";
    $content .= "Allow: /\n\n";
    $content .= "Sitemap: {$baseUrl}/sitemap.xml\n";

    return response($content, 200, [
        'Content-Type'  => 'text/plain',
        'Cache-Control' => 'public, max-age=86400',
    ]);
});

// Secure File Download & Immediate Deletion
Route::get('/download/{token}/{fileId}', [FileDownloadController::class, 'download'])
    ->middleware('throttle:file-download')
    ->name('file.download');

Route::post('/job/{token}/delete-now', [FileDownloadController::class, 'deleteNow'])
    ->middleware('throttle:file-download')
    ->name('file.delete-now');

// Temporary QR File Sharing
Route::post('/share/create', [PublicShareDownloadController::class, 'create'])
    ->middleware('throttle:public-share-create')
    ->name('share.create');

Route::get('/s/{token}', [PublicShareDownloadController::class, 'show'])
    ->middleware('throttle:public-share-access')
    ->name('share.show');

Route::get('/s/{token}/download', [PublicShareDownloadController::class, 'download'])
    ->middleware('throttle:public-share-access')
    ->name('share.download');

Route::get('/s/{token}/qr', [PublicShareDownloadController::class, 'qrCode'])
    ->middleware('throttle:public-share-access')
    ->name('share.qr');

Route::post('/s/{token}/revoke', [PublicShareDownloadController::class, 'revoke'])
    ->middleware('throttle:public-share-access')
    ->name('share.revoke');

// Locale Switcher
Route::get('/lang/{locale}', [FileDownloadController::class, 'switchLocale'])
    ->name('locale.switch');

// CSRF Token Refresh Endpoint
Route::get('/csrf-token', function () {
    return response()->json(['token' => csrf_token()])
        ->header('Cache-Control', 'no-store, private');
})->middleware('web')->name('csrf.token');

// Isolated Upload Module Endpoints
Route::prefix('uploads')
    ->middleware(['web'])
    ->group(function () {
        Route::get('/sessions/{session}', [UploadSessionController::class, 'show'])
            ->middleware('throttle:upload-reads')
            ->name('uploads.sessions.show');

        Route::get('/sessions/{session}/files/{clientFileId}/preview', [UploadSessionController::class, 'showPreview'])
            ->middleware('throttle:upload-reads')
            ->name('uploads.sessions.files.preview');

        Route::get('/sessions/{session}/files/{clientFileId}/thumbnail', [UploadSessionController::class, 'showThumbnail'])
            ->middleware('throttle:upload-reads')
            ->name('uploads.sessions.files.thumbnail');

        Route::middleware('throttle:uploads')->group(function () {
            Route::post('/sessions', [UploadSessionController::class, 'store'])->name('uploads.sessions.store');
            Route::put('/sessions/{session}/files/{clientFileId}', [UploadSessionController::class, 'uploadFile'])->name('uploads.sessions.files.upload');
            Route::delete('/sessions/{session}/files/{clientFileId}', [UploadSessionController::class, 'deleteFile'])->name('uploads.sessions.files.destroy');
            Route::delete('/sessions/{session}', [UploadSessionController::class, 'destroy'])->name('uploads.sessions.destroy');
        });

        Route::get('/sessions/{session}/files/{clientFileId}/pages', [UploadSessionController::class, 'showPdfPages'])
            ->middleware('throttle:upload-reads')
            ->name('uploads.sessions.files.pages');

        Route::get('/sessions/{session}/files/{clientFileId}/pages/{page}', [UploadSessionController::class, 'showPdfPage'])
            ->middleware('throttle:upload-reads')
            ->name('uploads.sessions.files.pages.show');
    });

// Gated Dev Upload Harness
if (app()->environment('local') && config('uploads.harness_enabled')) {
    Route::prefix('dev/upload-harness')->group(function () {
        Route::get('/', function () {
            return view('dev.upload-harness');
        })->name('dev.upload-harness');

        Route::get('/harness.js', function () {
            return response()->file(resource_path('js/uploads/harness.js'), [
                'Content-Type' => 'application/javascript',
            ]);
        })->name('dev.upload-harness.js');

        Route::get('/upload-queue.js', function () {
            return response()->file(resource_path('js/uploads/upload-queue.js'), [
                'Content-Type' => 'application/javascript',
            ]);
        })->name('dev.upload-harness.queue-js');

        Route::get('/state/{session}', function ($sessionId) {
            $session = UploadSession::with('files')->where('id', $sessionId)->first();
            if (!$session) {
                return response()->json(['error' => 'not_found'], 404);
            }

            $disk = Storage::disk(config('uploads.disk', 'local'));
            $baseDir = config('uploads.directory', 'uploads');
            $sessionDir = "{$baseDir}/{$sessionId}";
            $diskFiles = $disk->exists($sessionDir) ? $disk->files($sessionDir) : [];

            $basenames = array_map(fn ($p) => basename($p), $diskFiles);
            $partFiles = array_values(array_filter($basenames, fn ($f) => str_ends_with($f, '.part')));
            $binFiles = array_values(array_filter($basenames, fn ($f) => str_ends_with($f, '.bin')));
            $thumbnailFiles = array_values(array_filter($basenames, fn ($f) => str_ends_with($f, '.thumb.jpg') || str_contains($f, 'thumb')));

            $dbFileIds = $session->files->pluck('id')->all();
            $orphans = array_values(array_filter($binFiles, function ($bin) use ($dbFileIds) {
                $fileId = preg_replace('/\.bin$/', '', $bin);

                return !in_array($fileId, $dbFileIds, true);
            }));

            return response()->json([
                'session' => [
                    'id' => $session->id,
                    'status' => $session->status,
                    'tool' => $session->tool,
                    'expires_at' => $session->expires_at?->toISOString(),
                ],
                'files' => $session->files->map(fn ($f) => [
                    'id' => $f->id,
                    'client_file_id' => $f->client_file_id,
                    'original_name' => $f->original_name,
                    'size' => $f->stored_size ?? $f->declared_size,
                    'status' => $f->status,
                    'error_code' => $f->error_code,
                    'thumb_status' => $f->thumb_status,
                ]),
                'disk' => [
                    'part_files' => $partFiles,
                    'bin_files' => $binFiles,
                    'thumbnail_files' => $thumbnailFiles,
                    'orphans' => $orphans,
                ],
            ]);
        })->name('dev.upload-harness.state');

        Route::post('/expire/{session}', function ($sessionId) {
            $session = UploadSession::where('id', $sessionId)->first();
            if (!$session) {
                return response()->json(['error' => 'not_found'], 404);
            }

            $session->update(['expires_at' => now()->subSeconds(5)]);

            return response()->json(['success' => true, 'expires_at' => $session->expires_at?->toISOString()]);
        })->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])->name('dev.upload-harness.expire');
    });
}
