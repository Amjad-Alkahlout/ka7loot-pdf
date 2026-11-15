<div class="py-10 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto"
     x-data="apiUploader({
         tool: 'heic_to_pdf',
         messages: {
             unsupported_mime: @js(__('ui.error_unsupported_mime')),
             heic_unparseable: @js(__('ui.error_heic_unparseable')),
             image_dimensions_too_large: @js(__('ui.error_image_dimensions_too_large')),
             file_too_large: @js(__('ui.error_file_too_large_item')),
             max_files_exceeded: @js(__('ui.error_max_files_exceeded')),
             daily_quota_exceeded: @js(__('ui.error_daily_quota_exceeded')),
             session_invalid: @js(__('ui.error_session_invalid')),
             network_error: @js(__('ui.error_network_error')),
             folders_not_supported: @js(__('ui.error_folders_not_supported')),
             uploading_n_of_total: @js(__('ui.uploading_n_of_total')),
             finalizing: @js(__('ui.finalizing')),
             uploaded: @js(__('ui.uploaded')),
             reason_no_files: @js(__('ui.convert_reason_no_files')),
             reason_uploading: @js(__('ui.convert_reason_uploading')),
             reason_no_stored: @js(__('ui.convert_reason_no_stored')),
             session_error_title: @js(__('ui.session_error_title')),
             session_error_desc: @js(__('ui.session_error_desc')),
         }
     })">
    <div class="text-center mb-8">
        <h1 class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">{{ __('tools.heic_to_pdf.title') }}</h1>
        <p class="mt-2 text-base text-slate-600 max-w-xl mx-auto">{{ __('tools.heic_to_pdf.desc') }}</p>
    </div>

    @include('livewire.tools.api-workflow-stepper', ['jobStatus' => $jobStatus])

    @if($jobStatus === 'processing')
        <div wire:key="step-processing" wire:poll.2500ms="pollJobStatus" class="max-w-xl mx-auto rounded-3xl border border-slate-200 bg-white p-8 text-center shadow-lg">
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

            <!-- Session Error Banner -->
            <template x-if="sessionFailed">
                <div data-testid="session-error-banner" class="rounded-2xl border border-rose-200 bg-rose-50 p-4 shadow-xs">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-start gap-3">
                            <div class="flex-shrink-0 mt-0.5 text-rose-600">
                                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-sm font-bold text-rose-900">{{ __('ui.session_error_title') }}</h4>
                                <p class="mt-0.5 text-xs text-rose-700" x-text="sessionErrorMessage || '{{ __('ui.session_error_desc') }}'"></p>
                            </div>
                        </div>
                        <button type="button"
                                @click="retrySession"
                                data-testid="retry-session-btn"
                                class="flex-shrink-0 rounded-xl bg-rose-600 px-3.5 py-1.5 text-xs font-bold text-white hover:bg-rose-700 transition cursor-pointer">
                            {{ __('ui.retry') }}
                        </button>
                    </div>
                </div>
            </template>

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
            <div x-show="items.length === 0"
                 @dragover.prevent="isDragging = true"
                 @dragleave.prevent="isDragging = false"
                 @drop="drop($event)"
                 :class="{ 'border-indigo-500 bg-indigo-50/40 ring-4 ring-indigo-500/10': isDragging }"
                 class="relative rounded-3xl border-2 border-dashed border-slate-300 bg-slate-50/50 p-8 sm:p-12 text-center hover:border-slate-400 hover:bg-slate-50 transition cursor-pointer">
                
                <input type="file"
                       x-ref="initialFileInput"
                       @change="pick($event.target.files); $event.target.value = ''"
                       accept=".heic,.heif"
                       multiple
                       class="hidden" />

                <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600 mb-4">
                    <svg class="h-8 w-8" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                    </svg>
                </div>
                <h3 class="text-lg font-bold text-slate-900 mb-1">{{ __('ui.select_files') }}</h3>
                <p class="text-xs text-slate-500 mb-5">{{ __('ui.drop_files_here') }}</p>
                <button type="button"
                        @click="$refs.initialFileInput.click()"
                        class="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-bold text-white hover:bg-indigo-700 transition cursor-pointer shadow-sm">
                    {{ __('ui.select_files') }}
                </button>
            </div>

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
                <div x-show="isUploading || overallPhaseText" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                    <div class="flex items-center justify-between text-xs font-bold text-slate-700">
                        <span x-text="overallPhaseText"></span>
                        <span x-text="progressPercentage + '%'"></span>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full bg-indigo-600 rounded-full transition-all duration-300"
                             :style="'width: ' + progressPercentage + '%'"></div>
                    </div>
                </div>

                <!-- Reorderable File Gallery Grid -->
                <div x-sortable="reorderFiles"
                     data-sortable-handle=".drag-handle"
                     class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4">
                    <template x-for="(item, index) in items" :key="item.id">
                        <div :data-id="item.id"
                             class="group relative flex flex-col justify-between rounded-2xl border border-slate-200/90 bg-white p-3 shadow-xs hover:border-indigo-300 hover:shadow-md transition">
                            
                            <!-- Card Header: Index, Drag Handle, Remove -->
                            <div class="flex items-center justify-between gap-1 pb-2">
                                <div class="flex items-center gap-1.5">
                                    <span class="flex h-6 w-6 items-center justify-center rounded-lg bg-indigo-50 text-xs font-black text-indigo-700"
                                          x-text="index + 1"></span>
                                    <button type="button"
                                            class="drag-handle text-slate-400 hover:text-slate-700 p-1 cursor-grab active:cursor-grabbing rounded-md hover:bg-slate-100 transition"
                                            title="{{ __('ui.reorder') }}"
                                            aria-label="{{ __('ui.reorder') }}">
                                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8h16M4 16h16" />
                                        </svg>
                                    </button>
                                </div>

                                <button type="button"
                                        @click="remove(item.id)"
                                        aria-label="{{ __('ui.remove') }}"
                                        title="{{ __('ui.remove') }}"
                                        class="text-slate-400 hover:text-rose-600 p-1 rounded-md hover:bg-rose-50 transition cursor-pointer">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>

                            <!-- Thumbnail Container -->
                            <div class="relative w-full aspect-[4/3] rounded-xl overflow-hidden bg-slate-100 border border-slate-200/60 flex items-center justify-center p-1.5">
                                <template x-if="item.previewUrl || item.thumbUrl">
                                    <button type="button"
                                            @click="openPreview(item.previewUrl || item.thumbUrl, item.name, item.size >= 1048576 ? (item.size/1048576).toFixed(1) + ' MB' : (item.size/1024).toFixed(1) + ' KB')"
                                            class="relative h-full w-full overflow-hidden rounded-lg group focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 cursor-pointer block"
                                            title="{{ __('ui.click_to_preview') }}">
                                        <img :src="item.thumbUrl || item.previewUrl"
                                             :alt="item.name"
                                             class="h-full w-full object-contain transition-transform duration-200 group-hover:scale-105" />
                                    </button>
                                </template>

                                <template x-if="!(item.previewUrl || item.thumbUrl) && ((item.previewStatus || item.thumbStatus) === 'pending') && !thumbnailsIdle">
                                    <div class="absolute inset-0 flex items-center justify-center bg-slate-200 animate-pulse text-slate-400">
                                        <svg class="h-8 w-8 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                    </div>
                                </template>

                                <template x-if="!(item.previewUrl || item.thumbUrl) && (((item.previewStatus || item.thumbStatus) !== 'pending') || thumbnailsIdle)">
                                    <div class="absolute inset-0 flex flex-col items-center justify-center bg-slate-100 text-slate-400 p-2 text-center">
                                        <svg class="h-8 w-8 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                        <span class="text-[11px] font-medium text-slate-600 truncate max-w-full px-1 mt-1" x-text="item.name"></span>
                                    </div>
                                </template>

                            </div>

                            <!-- Card Footer: Name, Progress / Status, Reorder Buttons -->
                            <div class="pt-2.5 space-y-1.5">
                                <div class="min-w-0">
                                    <h4 class="truncate font-semibold text-slate-800 text-xs sm:text-sm"
                                        :title="item.name"
                                        x-text="item.name"></h4>
                                    
                                    <!-- Progress / State indicator -->
                                    <div class="mt-1">
                                        <template x-if="item.state === 'uploading'">
                                            <div class="space-y-1">
                                                <div class="flex items-center justify-between text-[11px] text-indigo-600 font-semibold">
                                                    <span x-text="item.phase === 'awaiting_response' ? messages.finalizing : (item.progress + '%')"></span>
                                                </div>
                                                <div class="h-1.5 w-full bg-slate-100 rounded-full overflow-hidden">
                                                    <div class="h-full bg-indigo-600 rounded-full transition-all duration-200"
                                                         :style="'width: ' + (item.phase === 'awaiting_response' ? 100 : item.progress) + '%'"></div>
                                                </div>
                                            </div>
                                        </template>

                                        <template x-if="item.state === 'stored'">
                                            <div class="flex items-center gap-1.5 text-xs text-emerald-600 font-semibold">
                                                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                                                </svg>
                                                <span>{{ __('ui.uploaded') }}</span>
                                            </div>
                                        </template>

                                        <template x-if="item.state === 'rejected' || item.state === 'failed_retryable'">
                                            <div class="space-y-1">
                                                <div class="text-[11px] text-rose-600 font-medium"
                                                     x-text="getErrorMessage(item.errorCode)"></div>
                                                <button type="button"
                                                        @click="retry(item.id)"
                                                        class="text-xs font-bold text-indigo-600 hover:text-indigo-800 hover:underline">
                                                    {{ __('ui.retry') }}
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                </div>

                                <!-- Accessible Reorder Controls -->
                                <div class="flex items-center justify-end gap-1 pt-1 border-t border-slate-100">
                                    <button type="button"
                                            @click="move(item.id, 'up')"
                                            :disabled="index === 0"
                                            aria-label="{{ __('ui.move_up') }}"
                                            title="{{ __('ui.move_up') }}"
                                            class="inline-flex h-7 w-7 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 hover:text-indigo-600 disabled:opacity-25 disabled:pointer-events-none transition cursor-pointer shadow-2xs">
                                        <svg class="h-3.5 w-3.5 rtl:rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7" />
                                        </svg>
                                    </button>

                                    <button type="button"
                                            @click="move(item.id, 'down')"
                                            :disabled="index === items.length - 1"
                                            aria-label="{{ __('ui.move_down') }}"
                                            title="{{ __('ui.move_down') }}"
                                            class="inline-flex h-7 w-7 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 hover:text-indigo-600 disabled:opacity-25 disabled:pointer-events-none transition cursor-pointer shadow-2xs">
                                        <svg class="h-3.5 w-3.5 rtl:rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- 3. COMPACT ADD MORE BAR -->
                <div class="rounded-2xl border border-dashed border-slate-300 bg-slate-50/50 p-4 text-center hover:border-slate-400 transition cursor-pointer"
                     @dragover.prevent="isDragging = true"
                     @dragleave.prevent="isDragging = false"
                     @drop="drop($event)"
                     @click="$refs.addMoreInput.click()">
                    
                    <input type="file"
                           x-ref="addMoreInput"
                           @change="pick($event.target.files); $event.target.value = ''"
                           accept=".heic,.heif"
                           multiple
                           class="hidden" />

                    <div class="flex items-center justify-center gap-2 text-sm font-semibold text-indigo-600">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                        </svg>
                        <span>{{ __('ui.add_more_files') }}</span>
                    </div>
                </div>

                <!-- PDF Options Card -->
                <div class="rounded-2xl border border-slate-200 bg-white p-6 space-y-4 shadow-xs">
                    <h3 class="text-sm font-bold text-slate-900">{{ __('ui.options') }}</h3>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <label class="text-xs font-semibold text-slate-700">
                            {{ __('tools.heic_to_pdf.page_size') }}
                            <select wire:model="pageSize" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                <option value="a4">A4</option>
                                <option value="letter">Letter</option>
                                <option value="legal">Legal</option>
                                <option value="fit">{{ __('tools.heic_to_pdf.fit_image') }}</option>
                            </select>
                        </label>
                        <label class="text-xs font-semibold text-slate-700">
                            {{ __('tools.heic_to_pdf.orientation') }}
                            <select wire:model="orientation" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                <option value="auto">Auto</option>
                                <option value="portrait">Portrait</option>
                                <option value="landscape">Landscape</option>
                            </select>
                        </label>
                        <label class="text-xs font-semibold text-slate-700">
                            {{ __('tools.heic_to_pdf.margin') }}
                            <select wire:model="margin" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                                <option value="0">{{ __('tools.heic_to_pdf.margin_none') }}</option>
                                <option value="10">{{ __('tools.heic_to_pdf.margin_small') }}</option>
                                <option value="20">{{ __('tools.heic_to_pdf.margin_big') }}</option>
                            </select>
                        </label>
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
                        <span>{{ __('tools.heic_to_pdf.action') }}</span>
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
             aria-labelledby="heic-preview-modal-title"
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
                        <h4 id="heic-preview-modal-title" class="truncate font-bold text-slate-900 text-sm sm:text-base" x-text="activeFileName"></h4>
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
