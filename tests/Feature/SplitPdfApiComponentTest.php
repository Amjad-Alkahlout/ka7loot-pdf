<?php

namespace Tests\Feature;

use App\Enums\JobStatus;
use App\Enums\ToolType;
use App\Jobs\ProcessFileJob;
use App\Livewire\Tools\SplitPdfComponent;
use App\Models\FileJob;
use App\Models\UploadFile;
use App\Models\UploadSession;
use App\Services\Pdf\PdfThumbnailService;
use FPDF;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class SplitPdfApiComponentTest extends TestCase
{
    use RefreshDatabase;

    protected string $disk = 'local';
    protected string $tempDir;
    protected string $guestSessionId = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = config('uploads.disk', 'local');
        Storage::fake($this->disk);
        Storage::fake(config('fileprocessor.storage.disk', 'local'));

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'split_api_test_' . uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . '/*') as $f) {
                @unlink($f);
            }
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    protected function guestCookie(): string
    {
        $prefix = CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey());

        return encrypt($prefix . $this->guestSessionId, false);
    }

    protected function createPdfFixture(int $pageCount, string $filename = 'multipage.pdf'): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . $filename;
        $pdf = new FPDF();
        for ($i = 1; $i <= $pageCount; $i++) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', 'B', 16);
            $pdf->Cell(40, 10, "Page {$i} of {$pageCount}");
        }
        $pdf->Output($path, 'F');

        return file_get_contents($path);
    }

    protected function createGuestSession(string $tool = 'split_pdf'): UploadSession
    {
        $cookies = [config('session.cookie') => $this->guestCookie()];
        $csrf = $this->call('GET', '/csrf-token', [], $cookies, [], ['HTTP_ACCEPT' => 'application/json']);
        $csrf->assertOk();

        $res = $this->call(
            'POST',
            '/uploads/sessions',
            ['tool' => $tool],
            $cookies,
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrf->json('token')]
        );
        $res->assertSuccessful();
        $this->assertNotEmpty($res->json('id'));

        return UploadSession::findOrFail($res->json('id'));
    }

    protected function guestCall(string $method, string $uri, array $parameters = [], array $server = [], ?string $content = null)
    {
        $cookies = [config('session.cookie') => $this->guestCookie()];
        if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $csrf = $this->call('GET', '/csrf-token', [], $cookies, [], ['HTTP_ACCEPT' => 'application/json']);
            $csrf->assertOk();
            $server['HTTP_X_CSRF_TOKEN'] = $csrf->json('token');
        }

        return $this->call($method, $uri, $parameters, $cookies, [], $server, $content);
    }

    public function test_split_pdf_always_renders_api_view(): void
    {
        Livewire::test(SplitPdfComponent::class)
            ->assertViewIs('livewire.tools.split-pdf-api');
    }

    public function test_split_pdf_pages_endpoint_returns_count_and_first_twelve_pages(): void
    {
        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(25, 'doc25.pdf');
        $clientFileId = 'split-file-01';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $putRes = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);
        $putRes->assertStatus(200);

        // Fetch first batch of pages (defaults to from=1, limit=12)
        $pagesRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages", [], ['HTTP_ACCEPT' => 'application/json']);
        $pagesRes->assertStatus(200)
            ->assertJsonPath('page_count', 25)
            ->assertJsonPath('from', 1)
            ->assertJsonPath('limit', 12)
            ->assertJsonPath('next_from', 13)
            ->assertJsonPath('has_more', true);

        $pages = $pagesRes->json('pages');
        $this->assertCount(12, $pages);
        $this->assertSame(1, $pages[0]['page']);
        $this->assertSame(12, $pages[11]['page']);
        $this->assertStringContainsString("/uploads/sessions/{$session->id}/files/{$clientFileId}/pages/1", $pages[0]['url']);
    }

    public function test_split_pdf_pages_endpoint_next_batch(): void
    {
        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(25, 'doc25.pdf');
        $clientFileId = 'split-file-02';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);

        // Fetch second batch of pages: from 13, limit 12
        $pagesRes = $this->guestCall(
            'GET',
            "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages?from=13&limit=12",
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $pagesRes->assertStatus(200)
            ->assertJsonPath('page_count', 25)
            ->assertJsonPath('from', 13)
            ->assertJsonPath('limit', 12)
            ->assertJsonPath('next_from', 25)
            ->assertJsonPath('has_more', true);

        $pages = $pagesRes->json('pages');
        $this->assertCount(12, $pages);
        $this->assertSame(13, $pages[0]['page']);
        $this->assertSame(24, $pages[11]['page']);

        // Fetch final page batch: from 25
        $finalRes = $this->guestCall(
            'GET',
            "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages?from=25&limit=12",
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $finalRes->assertStatus(200)
            ->assertJsonPath('page_count', 25)
            ->assertJsonPath('from', 25)
            ->assertJsonPath('next_from', null)
            ->assertJsonPath('has_more', false);

        $finalPages = $finalRes->json('pages');
        $this->assertCount(1, $finalPages);
        $this->assertSame(25, $finalPages[0]['page']);
    }

    public function test_split_pdf_pages_out_of_bounds_returns_404(): void
    {
        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(5, 'doc5.pdf');
        $clientFileId = 'split-file-03';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);

        $res = $this->guestCall(
            'GET',
            "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages?from=99",
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $res->assertStatus(404)->assertJson(['error_code' => 'page_out_of_bounds']);
    }

    public function test_split_pdf_single_page_renders_or_serves_preview(): void
    {
        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(3, 'doc3.pdf');
        $clientFileId = 'split-file-04';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);

        // Request single page preview
        $res = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages/1");

        // Either 200 with image/jpeg if poppler is present or 422 if poppler unavailable in test environment
        $this->assertContains($res->getStatusCode(), [200, 422]);
        if ($res->getStatusCode() === 200) {
            $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        }

        // Invalid page 0 returns 400
        $res0 = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages/0");
        $res0->assertStatus(400);

        // Page beyond document count returns 404
        $resBeyond = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages/100");
        $resBeyond->assertStatus(404);
    }

    public function test_pages_endpoint_enforces_session_ownership(): void
    {
        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(3, 'doc3.pdf');
        $clientFileId = 'split-file-05';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);

        // Another guest with a different cookie cannot access pages
        $otherCookie = encrypt(CookieValuePrefix::create(config('session.cookie'), app('encrypter')->getKey()) . 'other_unauthorized_guest_session', false);
        $unauthRes = $this->call(
            'GET',
            "/uploads/sessions/{$session->id}/files/{$clientFileId}/pages",
            [],
            [config('session.cookie') => $otherCookie],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $unauthRes->assertStatus(404);
    }

    public function test_split_pdf_commit_api_upload_flow(): void
    {
        Queue::fake();

        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(10, 'doc10.pdf');
        $clientFileId = 'split-file-06';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);

        $cookies = [config('session.cookie') => $this->guestCookie()];

        $testable = Livewire::withQueryParams([])
            ->withCookies($cookies)
            ->test(SplitPdfComponent::class)
            ->set('mode', 'range')
            ->set('range', '1-3, 5')
            ->call('commitApiUpload', $session->id, [$clientFileId]);

        $testable->assertSet('jobStatus', 'processing');
        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertNotNull($job);
        $this->assertSame(ToolType::SPLIT_PDF, $job->tool_type);
        $this->assertSame(JobStatus::PENDING, $job->status);
        $this->assertSame('range', $job->input_metadata['mode']);
        $this->assertSame('1-3, 5', $job->input_metadata['range']);
        $this->assertSame(10, $job->input_metadata['page_count']);

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_interactive_page_toggle_and_group_mapping(): void
    {

        $testable = Livewire::test(SplitPdfComponent::class)
            ->set('pageCount', 10)
            ->set('mode', 'range')
            ->set('range', '1');

        $this->assertSame('1', $testable->get('range'));

        // Toggle page 3 ON -> range becomes "1, 3"
        $testable->call('togglePage', 3);
        $this->assertSame('1, 3', $testable->get('range'));

        // Toggle page 2 ON -> range becomes "1-3"
        $testable->call('togglePage', 2);
        $this->assertSame('1-3', $testable->get('range'));

        // Toggle page 2 OFF -> range becomes "1, 3"
        $testable->call('togglePage', 2);
        $this->assertSame('1, 3', $testable->get('range'));

        // Check page group map has entries for pages 1 and 3
        $map = $testable->get('pageGroupMap');
        $this->assertArrayHasKey(1, $map);
        $this->assertArrayHasKey(3, $map);
        $this->assertArrayNotHasKey(2, $map);
    }

    public function test_split_pdf_pages_endpoint_identifier_matching_and_unregistered_id_rejection(): void
    {
        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(5, 'doc5.pdf');
        $registeredClientFileId = '2df4df39-94b5-4e4f-be91-f105bacc0569';
        $unregisteredLocalQueueItemId = '42ea6ae6-5503-4d44-ac4b-69fa6b5172ea';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $putRes = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$registeredClientFileId}", [], $server, $pdfBytes);
        $putRes->assertStatus(200);

        // 1. Querying with unregistered local queue item id yields 404 file_not_ready ("Uploaded PDF is not ready.")
        $invalidRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$unregisteredLocalQueueItemId}/pages", [], ['HTTP_ACCEPT' => 'application/json']);
        $invalidRes->assertStatus(404)
            ->assertJsonPath('error_code', 'file_not_ready')
            ->assertJsonPath('message', 'Uploaded PDF is not ready.');

        // 2. Querying with registered clientFileId succeeds
        $validRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$registeredClientFileId}/pages", [], ['HTTP_ACCEPT' => 'application/json']);
        $validRes->assertStatus(200)
            ->assertJsonPath('page_count', 5);

        // 3. Querying with server file database primary id also succeeds
        $fileRecord = UploadFile::where('upload_session_id', $session->id)->where('client_file_id', $registeredClientFileId)->firstOrFail();
        $serverDbIdRes = $this->guestCall('GET', "/uploads/sessions/{$session->id}/files/{$fileRecord->id}/pages", [], ['HTTP_ACCEPT' => 'application/json']);
        $serverDbIdRes->assertStatus(200)
            ->assertJsonPath('page_count', 5);
    }

    public function test_custom_range_selection_data_flow_page_counts_and_commit_payload(): void
    {
        Queue::fake();

        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(57, 'doc57.pdf');
        $clientFileId = 'split-file-57';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'document57.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];

        $putRes = $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);
        $putRes->assertStatus(200);

        $cookies = [config('session.cookie') => $this->guestCookie()];

        // 1. Initial range 1-10 with 57 total pages
        $testable = Livewire::withQueryParams([])
            ->withCookies($cookies)
            ->test(SplitPdfComponent::class)
            ->set('pageCount', 57)
            ->set('mode', 'range')
            ->set('range', '1-10');

        // Verify pageGroupMap has exactly 10 keys: 1 to 10
        $map = $testable->get('pageGroupMap');
        $this->assertCount(10, $map);
        for ($i = 1; $i <= 10; $i++) {
            $this->assertArrayHasKey($i, $map, "Page {$i} should be included");
        }
        $this->assertArrayNotHasKey(11, $map, 'Page 11 should be excluded');
        $this->assertArrayNotHasKey(57, $map, 'Page 57 should be excluded');

        // Verify button text displays exact selected count (10), not document total (57)
        $summary = $testable->get('submitSummaryText');
        $this->assertStringContainsString('10', $summary);
        $this->assertStringNotContainsString('57', $summary);

        // 2. Changing range to 1-5 updates visual state immediately
        $testable->set('range', '1-5');
        $map = $testable->get('pageGroupMap');
        $this->assertCount(5, $map);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertArrayHasKey($i, $map);
        }
        $this->assertArrayNotHasKey(6, $map);
        $summary = $testable->get('submitSummaryText');
        $this->assertStringContainsString('5', $summary);

        // 3. Manual page toggling updates selected count
        $testable->call('togglePage', 7);
        $this->assertSame('1-5, 7', $testable->get('range'));
        $map = $testable->get('pageGroupMap');
        $this->assertCount(6, $map);
        $this->assertArrayHasKey(7, $map);
        $summary = $testable->get('submitSummaryText');
        $this->assertStringContainsString('6', $summary);

        // Toggle page 7 OFF -> returns to 5 pages
        $testable->call('togglePage', 7);
        $this->assertSame('1-5', $testable->get('range'));
        $this->assertCount(5, $testable->get('pageGroupMap'));

        // 4. Final commit payload contains exactly the intended pages
        $testable->call('commitApiUpload', $session->id, [$clientFileId]);
        $testable->assertSet('jobStatus', 'processing');

        $jobId = $testable->get('fileJobId');
        $this->assertNotNull($jobId);

        $job = FileJob::find($jobId);
        $this->assertNotNull($job);
        $this->assertSame('range', $job->input_metadata['mode']);
        $this->assertSame('1-5', $job->input_metadata['range']);
        $this->assertSame(57, $job->input_metadata['page_count']);
        $this->assertSame(5, $job->input_metadata['selected_page_count']);

        Queue::assertPushed(ProcessFileJob::class);
    }

    public function test_split_pdf_consecutive_processing_longer_then_shorter_document(): void
    {
        Queue::fake();

        // Step 1: Upload a 10-page document
        $session1 = $this->createGuestSession('split_pdf');
        $pdf10Bytes = $this->createPdfFixture(10, 'doc10_pages.pdf');
        $clientFileId1 = 'split-file-10p';

        $server = [
            'CONTENT_LENGTH' => strlen($pdf10Bytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'doc10_pages.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdf10Bytes),
            'HTTP_ACCEPT' => 'application/json',
        ];
        $this->guestCall('PUT', "/uploads/sessions/{$session1->id}/files/{$clientFileId1}", [], $server, $pdf10Bytes);

        $cookies = [config('session.cookie') => $this->guestCookie()];

        $testable = Livewire::withQueryParams([])
            ->withCookies($cookies)
            ->test(SplitPdfComponent::class)
            ->set('mode', 'range')
            ->set('range', '1-10')
            ->call('commitApiUpload', $session1->id, [$clientFileId1]);

        $testable->assertSet('jobStatus', 'processing');

        // Step 2: Reset workflow (user clicks "Process another file")
        $testable->call('resetWorkflow');
        $testable->assertSet('jobStatus', 'empty');
        $this->assertSame(0, $testable->get('pageCount'));
        $this->assertSame('1', $testable->get('range'));
        $this->assertSame([], $testable->get('pageGroupMap'));

        // Step 3: Upload a 2-page document
        $session2 = $this->createGuestSession('split_pdf');
        $pdf2Bytes = $this->createPdfFixture(2, 'doc2_pages.pdf');
        $clientFileId2 = 'split-file-2p';

        $server2 = [
            'CONTENT_LENGTH' => strlen($pdf2Bytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'doc2_pages.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdf2Bytes),
            'HTTP_ACCEPT' => 'application/json',
        ];
        $this->guestCall('PUT', "/uploads/sessions/{$session2->id}/files/{$clientFileId2}", [], $server2, $pdf2Bytes);

        // Step 4: Commit with range '1-2' (should succeed without validating against old 10-page document)
        $testable->set('mode', 'range')
            ->set('range', '1-2')
            ->call('commitApiUpload', $session2->id, [$clientFileId2]);

        $testable->assertSet('jobStatus', 'processing');
        $jobId2 = $testable->get('fileJobId');
        $this->assertNotNull($jobId2);

        $job2 = FileJob::find($jobId2);
        $this->assertNotNull($job2);
        $this->assertSame(2, $job2->input_metadata['page_count']);
        $this->assertSame('1-2', $job2->input_metadata['range']);
    }

    public function test_split_pdf_validation_still_rejects_genuinely_invalid_range(): void
    {
        Queue::fake();

        $session = $this->createGuestSession('split_pdf');
        $pdfBytes = $this->createPdfFixture(3, 'doc3_pages.pdf');
        $clientFileId = 'split-file-3p';

        $server = [
            'CONTENT_LENGTH' => strlen($pdfBytes),
            'HTTP_CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_FILE_NAME' => 'doc3_pages.pdf',
            'HTTP_X_FILE_SIZE' => (string) strlen($pdfBytes),
            'HTTP_ACCEPT' => 'application/json',
        ];
        $this->guestCall('PUT', "/uploads/sessions/{$session->id}/files/{$clientFileId}", [], $server, $pdfBytes);

        $cookies = [config('session.cookie') => $this->guestCookie()];

        // Page 99 exceeds 3 pages, must throw validation error
        Livewire::withQueryParams([])
            ->withCookies($cookies)
            ->test(SplitPdfComponent::class)
            ->set('mode', 'range')
            ->set('range', '1-99')
            ->call('commitApiUpload', $session->id, [$clientFileId])
            ->assertHasErrors(['range']);

        Queue::assertNotPushed(ProcessFileJob::class);
    }
}
