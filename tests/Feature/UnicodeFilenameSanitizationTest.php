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
        $this->assertEquals('تقريرfdp.exe.pdf', $result['original_name']);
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

        $this->assertLessThanOrEqual(124, mb_strlen($result['original_name'])); // 120 + '.pdf'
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

    public function test_preserves_telugu_with_vowel_signs(): void
    {
        $file = $this->createFakePdf('నివేదిక.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('నివేదిక.pdf', $result['original_name']);
    }

    public function test_preserves_hindi_with_vowel_signs(): void
    {
        $file = $this->createFakePdf('रिपोर्ट.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('रिपोर्ट.pdf', $result['original_name']);
    }

    public function test_preserves_arabic_with_tashkeel(): void
    {
        $file = $this->createFakePdf('مُفَصَّل.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('مُفَصَّل.pdf', $result['original_name']);
    }

    public function test_preserves_persian_with_zwnj(): void
    {
        // U+200C (ZWNJ) in Persian
        $name = "می\u{200C}خواهم.pdf";
        $file = $this->createFakePdf($name);
        $result = $this->sanitizer->execute($file);

        $this->assertEquals($name, $result['original_name']);
    }

    public function test_normalizes_nfd_input_to_nfc_output(): void
    {
        // 'e' + combining acute accent (U+0301) in NFD
        $nfd = "re\u{0301}sume\u{0301}.pdf";
        $nfc = "résumé.pdf";
        $file = $this->createFakePdf($nfd);
        $result = $this->sanitizer->execute($file);

        $this->assertEquals($nfc, $result['original_name']);
        if (class_exists(\Normalizer::class)) {
            $this->assertTrue(\Normalizer::isNormalized($result['original_name'], \Normalizer::FORM_C));
        }
    }

    public function test_emoji_only_name_falls_back_to_document(): void
    {
        $file = $this->createFakePdf('🎉🚀✨.pdf');
        $result = $this->sanitizer->execute($file);

        $this->assertEquals('document.pdf', $result['original_name']);
    }

    public function test_long_name_is_limited_to_120_characters_on_character_boundary(): void
    {
        // 150 multicharacter Arabic words
        $longBase = str_repeat('مستند_هام_', 15); // > 140 chars
        $file = $this->createFakePdf($longBase . '.pdf');
        $result = $this->sanitizer->execute($file);

        $base = pathinfo($result['original_name'], PATHINFO_FILENAME);
        $this->assertLessThanOrEqual(120, mb_strlen($base, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($result['original_name'], 'UTF-8'));
        $this->assertStringEndsWith('.pdf', $result['original_name']);
    }
}
