<?php

namespace Tests\Feature;

use App\Actions\File\SanitizeUploadedFileAction;
use App\Models\UploadFile;
use App\Models\UploadSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class UnicodeFilenameSanitizationTest extends TestCase
{
    use RefreshDatabase;

    private SanitizeUploadedFileAction $sanitizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sanitizer = app(SanitizeUploadedFileAction::class);
    }

    private function createFakePdf(string $originalName): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $originalName,
            "%PDF-1.4\n%test\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"
        );
    }

    public function test_preserves_arabic_filename_correctly(): void
    {
        $file = $this->createFakePdf('تقرير_الميزانية_2026.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('تقرير_الميزانية_2026.pdf', $result['original_name']);
        $this->assertNotEquals('document.pdf', $result['original_name']);
        $this->assertNotEquals('_2026.pdf', $result['original_name']);
    }

    public function test_preserves_arabic_filename_with_spaces(): void
    {
        $file = $this->createFakePdf('ملف حسابات نهائي 2026.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('ملف حسابات نهائي 2026.pdf', $result['original_name']);
    }

    public function test_preserves_accented_latin_characters(): void
    {
        $file = $this->createFakePdf('résumé_über_2026.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('résumé_über_2026.pdf', $result['original_name']);
    }

    public function test_preserves_cjk_characters(): void
    {
        $file = $this->createFakePdf('财务报告_日本語.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('财务报告_日本語.pdf', $result['original_name']);
    }

    public function test_strips_path_traversal_sequences_from_original_name(): void
    {
        $file1 = $this->createFakePdf('../../etc/passwd.pdf');
        $result1 = $this->sanitizer->execute($file1);
        $this->assertEquals('passwd.pdf', $result1['original_name']);

        $file2 = $this->createFakePdf('..\\..\\windows\\system32.pdf');
        $result2 = $this->sanitizer->execute($file2);
        $this->assertEquals('system32.pdf', $result2['original_name']);
    }

    public function test_strips_bidi_override_characters(): void
    {
        // Right-to-Left Override (\u{202E}) spoof attempt
        $file = $this->createFakePdf("تقرير\u{202E}fdp.exe.pdf");
        $result = $this->sanitizer->execute($file);

        $this->assertStringNotContainsString("\u{202E}", $result['original_name']);
        $this->assertEquals('تقريرfdpexe.pdf', $result['original_name']);
    }

    public function test_falls_back_to_document_when_name_contains_only_invalid_characters(): void
    {
        $file = $this->createFakePdf('...///$$$***.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('document.pdf', $result['original_name']);
    }

    public function test_safely_truncates_long_unicode_filenames_without_corrupting_characters(): void
    {
        $longArabic = str_repeat('تقرير_هام_', 20) . '.pdf'; // > 200 chars
        $file = $this->createFakePdf($longArabic);
        $result = $this->sanitizer->execute($file);

        $this->assertLessThanOrEqual(104, mb_strlen($result['original_name'])); // 100 + '.pdf'
        $this->assertTrue(mb_check_encoding($result['original_name'], 'UTF-8'));
    }

    public function test_upload_api_preserves_unicode_filename_in_x_file_name_header(): void
    {
        $user = \App\Models\User::factory()->create();

        $sessionResponse = $this->actingAs($user)->postJson('/uploads/sessions', ['tool' => 'merge_pdf']);
        $sessionResponse->assertCreated();
        $sessionId = $sessionResponse->json('id');

        $pdfContent = "%PDF-1.4\n%test\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";
        $fileName = 'تقرير_الميزانية_2026.pdf';

        $response = $this->actingAs($user)->call(
            'PUT',
            "/uploads/sessions/{$sessionId}/files/client-file-arabic-1",
            [],
            [],
            [],
            [
                'CONTENT_LENGTH' => strlen($pdfContent),
                'HTTP_CONTENT_LENGTH' => strlen($pdfContent),
                'HTTP_CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_X_FILE_NAME' => rawurlencode($fileName),
            ],
            $pdfContent
        );

        $response->assertOk();
        $response->assertJson([
            'status' => 'stored',
        ]);

        $uploaded = UploadFile::where('upload_session_id', $sessionId)->first();
        $this->assertNotNull($uploaded);
        $this->assertEquals($fileName, $uploaded->original_name);
    }
}
