<?php

namespace Tests\Feature;

use App\Livewire\Tools\HeicToPdfComponent;
use App\Models\UploadSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class HeicToPdfRedesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_view_renders_with_uploader_and_stepper(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->assertOk()
            ->assertViewIs('livewire.tools.heic-to-pdf-api')
            ->assertSee('apiUploader')
            ->assertSee('heic_to_pdf')
            ->assertSee('.heic,.heif')
            ->assertSee(__('tools.heic_to_pdf.title'))
            ->assertSee(__('tools.heic_to_pdf.desc'));
    }

    public function test_pdf_options_card_renders_and_syncs_properties(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->assertSee(__('tools.heic_to_pdf.page_size'))
            ->assertSee(__('tools.heic_to_pdf.orientation'))
            ->assertSee(__('tools.heic_to_pdf.margin'))
            ->set('pageSize', 'letter')
            ->assertSet('pageSize', 'letter')
            ->set('orientation', 'landscape')
            ->assertSet('orientation', 'landscape')
            ->set('margin', 20.0)
            ->assertSet('margin', 20.0);
    }

    public function test_daily_quota_summary_renders(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->assertSee(__('ui.daily_quota_remaining', ['remaining' => 20, 'limit' => 20]));
    }

    public function test_processing_state_renders_spinner(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->set('jobStatus', 'processing')
            ->assertSee(__('ui.processing'));
    }

    public function test_failed_state_renders_error_and_retry_button(): void
    {
        Livewire::test(HeicToPdfComponent::class)
            ->set('jobStatus', 'failed')
            ->set('errorMessage', 'HEIC conversion error')
            ->assertSee(__('ui.status_failed'))
            ->assertSee('HEIC conversion error')
            ->assertSee(__('ui.try_another'));
    }

    public function test_options_validation_rejects_invalid_values(): void
    {
        if (! session()->isStarted()) {
            session()->start();
        }
        $guestKey = hash('sha256', (string) session()->getId());

        $session = UploadSession::create([
            'guest_key' => $guestKey,
            'tool' => 'heic_to_pdf',
            'status' => UploadSession::STATUS_OPEN,
            'max_files' => 50,
            'max_total_bytes' => 104857600,
            'max_file_bytes' => 26214400,
            'expires_at' => now()->addMinutes(60),
        ]);

        Livewire::test(HeicToPdfComponent::class)
            ->set('pageSize', 'invalid_size')
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertHasErrors(['pageSize']);

        Livewire::test(HeicToPdfComponent::class)
            ->set('orientation', 'diagonal')
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertHasErrors(['orientation']);

        Livewire::test(HeicToPdfComponent::class)
            ->set('margin', 100.0)
            ->call('commitApiUpload', $session->id, ['f1'])
            ->assertHasErrors(['margin']);
    }
}
