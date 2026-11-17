<div class="py-10 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto"
     x-data="apiUploader({
         tool: 'jpg_to_pdf',
         accept: '.jpg,.jpeg,.png,.webp',
         previews: 'local',
         messages: @include('livewire.tools.partials.api-uploader.error-code-map')
     })">
    <div class="text-center mb-8">
        <h1 class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">{{ __('tools.jpg_to_pdf.title') }}</h1>
        <p class="mt-2 text-base text-slate-600 max-w-xl mx-auto">{{ __('tools.jpg_to_pdf.desc') }}</p>
    </div>

    @include('livewire.tools.api-workflow-stepper', ['jobStatus' => $jobStatus])

    @if($jobStatus === 'processing')
        <div wire:key="step-processing" wire:poll.keep-alive.2500ms="pollJobStatus" class="max-w-xl mx-auto rounded-3xl border border-slate-200 bg-white p-8 text-center shadow-lg">
            <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600">
                <svg class="h-8 w-8 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg>
            </div>
            <h3 class="text-xl font-bold text-slate-900">{{ $statusMessage ?? __('ui.processing') }}</h3>
            <div class="mt-6 h-2 w-full overflow-hidden rounded-full bg-slate-100"><div class="h-full w-full bg-gradient-to-r from-indigo-500 to-violet-500 animate-pulse rounded-full"></div></div>
        </div>
    @elseif($jobStatus === 'completed' && $this->fileJob)
        <div wire:key="step-completed">
            @include('livewire.tools.job-result', ['job' => $this->fileJob, 'processedFiles' => $this->processedFiles])
        </div>
    @elseif($jobStatus === 'failed')
        <div wire:key="step-failed" class="max-w-xl mx-auto rounded-3xl border border-rose-200 bg-rose-50 p-8 text-center shadow-sm">
            <h3 class="text-lg font-bold text-rose-900">{{ __('ui.status_failed') }}</h3>
            <p class="mt-1 text-sm text-rose-700">{{ $errorMessage }}</p>
            <button wire:click="resetWorkflow" class="mt-4 rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 transition cursor-pointer">{{ __('ui.try_another') }}</button>
        </div>
    @else
        <div wire:key="step-workspace">
        @if($errors->any())
            <div class="max-w-3xl mx-auto mb-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 shadow-xs">
                <ul class="list-disc list-inside space-y-1">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="max-w-3xl mx-auto space-y-6">
            @php
                $dailyQuota = app(\App\Services\File\DailyFileQuotaService::class)->summary();
            @endphp

            @include('livewire.tools.partials.api-uploader.session-error-banner')

            <!-- Quota Notice -->
            <div class="rounded-2xl border border-indigo-100 bg-indigo-50/70 px-4 py-3 text-sm text-indigo-950">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <svg class="h-4 w-4 text-indigo-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                        </svg>
                        <span>{{ __('ui.daily_quota_remaining', ['remaining' => $dailyQuota['remaining'], 'limit' => $dailyQuota['limit']]) }}</span>
                    </div>
                    @if($dailyQuota['guest'])
                        <button type="button" data-clerk-sign-in class="font-bold text-indigo-700 hover:underline cursor-pointer">{{ __('ui.sign_in_for_more') }}</button>
                    @endif
                </div>
            </div>

            <!-- Error Banners -->
            <div x-show="errorMessage" x-cloak class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 shadow-xs flex items-center justify-between">
                <span x-text="errorMessage"></span>
                <button type="button" @click="errorMessage = null" class="text-rose-500 hover:text-rose-700 text-xs font-bold">{{ __('ui.close') }}</button>
            </div>
            <div x-show="folderErrorMessage" x-cloak class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 shadow-xs flex items-center justify-between">
                <span x-text="folderErrorMessage"></span>
                <button type="button" @click="folderErrorMessage = null" class="text-amber-500 hover:text-amber-700 text-xs font-bold">{{ __('ui.close') }}</button>
            </div>

            <!-- 1. EMPTY STATE: Large Initial Dropzone -->
            @include('livewire.tools.partials.api-uploader.dropzone', ['compact' => false, 'accept' => '.jpg,.jpeg,.png,.webp'])

            <!-- 2. POPULATED STATE -->
            <div x-show="items.length > 0" class="space-y-6">
                <!-- Header: Counts, Size, Clear All -->
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <h3 class="font-bold text-slate-900 text-base sm:text-lg">
                            <span x-text="items.length"></span> {{ __('ui.files') }}
                        </h3>
                        <span class="text-slate-300 hidden sm:inline" aria-hidden="true">&bull;</span>
                        <span class="text-xs sm:text-sm font-semibold text-slate-600 bg-slate-100 rounded-lg px-2.5 py-1"
                              x-text="totalSizeFormatted"></span>
                    </div>
                    <button type="button"
                            @click="cancelAll()"
                            class="text-xs font-semibold text-rose-600 hover:text-rose-700 hover:underline transition cursor-pointer">
                        {{ __('ui.clear_all') }}
                    </button>
                </div>

                <!-- Aggregate Progress Bar -->
                @include('livewire.tools.partials.api-uploader.aggregate-bar')

                <!-- Reorderable File Gallery Grid -->
                @include('livewire.tools.partials.api-uploader.item-list', ['previews' => 'local'])

                <!-- 3. COMPACT ADD MORE BAR -->
                @include('livewire.tools.partials.api-uploader.dropzone', ['compact' => true, 'accept' => '.jpg,.jpeg,.png,.webp'])

                <!-- Page Layout Options (cites lines 218-253 of jpg-to-pdf-component.blade.php) -->
                <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs space-y-4">
                    <h3 class="text-sm font-bold text-slate-900">{{ __('ui.options') }}</h3>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <!-- Page Size -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1.5">{{ __('tools.jpg_to_pdf.page_size') }}</label>
                            <select wire:model="pageSize" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                <option value="a4">A4</option>
                                <option value="letter">Letter</option>
                                <option value="legal">Legal</option>
                                <option value="fit">{{ __('tools.jpg_to_pdf.fit_image') }}</option>
                            </select>
                        </div>

                        <!-- Orientation -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1.5">{{ __('tools.jpg_to_pdf.orientation') }}</label>
                            <select wire:model="orientation" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                <option value="auto">Auto</option>
                                <option value="portrait">Portrait</option>
                                <option value="landscape">Landscape</option>
                            </select>
                        </div>

                        <!-- Margin -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-700 mb-1.5">{{ __('tools.jpg_to_pdf.margin') }}</label>
                            <select wire:model="margin" class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                <option value="0">{{ __('tools.jpg_to_pdf.margin_none') }}</option>
                                <option value="10">{{ __('tools.jpg_to_pdf.margin_small') }}</option>
                                <option value="20">{{ __('tools.jpg_to_pdf.margin_big') }}</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Convert Action Area -->
                <div class="space-y-2">
                    <template x-if="aggregate.filesFailed > 0">
                        <button type="button"
                                @click="retryFailed()"
                                class="w-full mb-2 rounded-2xl border border-amber-300 bg-amber-50 py-3 px-4 text-sm font-bold text-amber-800 hover:bg-amber-100 transition cursor-pointer">
                            {{ __('ui.retry_failed') }}
                        </button>
                    </template>

                    <button type="button"
                            @click="convert()"
                            :disabled="!canConvert"
                            :title="convertDisabledReason"
                            class="w-full rounded-2xl bg-indigo-600 py-4 px-6 text-base font-bold text-white hover:bg-indigo-700 active:scale-[0.99] disabled:opacity-50 disabled:pointer-events-none transition cursor-pointer shadow-md shadow-indigo-500/10">
                        <span>{{ __('tools.jpg_to_pdf.action') }}</span>
                    </button>

                    <div x-show="!canConvert && convertDisabledReason"
                         class="text-center text-xs text-slate-500"
                         x-text="convertDisabledReason"></div>
                </div>
            </div>
        </div>

        <!-- Larger Image Preview Lightbox / Modal -->
        <div x-show="activePreview !== null"
             x-cloak
             role="dialog"
             aria-modal="true"
             aria-labelledby="jpg-preview-modal-title"
             class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6 bg-slate-900/80 backdrop-blur-xs"
             @keydown.escape.window="closePreview()"
             @click.self="closePreview()">
            
            <div class="relative w-full max-w-3xl rounded-3xl bg-white shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
                <!-- Modal Header -->
                <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4 bg-slate-50/70">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 shrink-0">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                        </span>
                        <h4 id="jpg-preview-modal-title" class="truncate font-bold text-slate-900 text-sm sm:text-base" x-text="activeFileName"></h4>
                        <span class="text-xs font-semibold text-slate-500 bg-slate-200/80 rounded-md px-2 py-0.5 shrink-0" x-text="activeFileSize"></span>
                    </div>
                    <button type="button"
                            @click="closePreview()"
                            aria-label="{{ __('ui.close') }}"
                            class="inline-flex h-8 w-8 items-center justify-center rounded-xl text-slate-400 hover:bg-slate-200 hover:text-slate-700 transition cursor-pointer">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Modal Body with Image -->
                <div class="p-4 sm:p-6 overflow-y-auto flex items-center justify-center bg-slate-950/5 min-h-[250px]">
                    <img :src="activePreview"
                         :alt="activeFileName"
                         class="max-h-[70vh] w-auto max-w-full rounded-2xl object-contain shadow-md" />
                </div>
            </div>
        </div>
        </div>
    @endif
</div>
