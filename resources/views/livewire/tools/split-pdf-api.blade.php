<div class="py-10 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto"
     x-data="apiUploader({
         tool: 'split_pdf',
         accept: '.pdf',
         maxFiles: 1,
         previews: 'none',
         messages: @include('livewire.tools.partials.api-uploader.error-code-map')
     })">
    <!-- Header -->
    <div class="text-center mb-8">
        <h1 class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">{{ __('tools.split_pdf.title') }}</h1>
        <p class="mt-2 text-base text-slate-600 max-w-xl mx-auto">{{ __('tools.split_pdf.desc') }}</p>
    </div>

    <!-- Authoritative State Stepper -->
    @include('livewire.tools.api-workflow-stepper', ['jobStatus' => $jobStatus])

    <!-- Processing State -->
    @if($jobStatus === 'processing')
        <div wire:key="step-processing" wire:poll.keep-alive.2500ms="pollJobStatus" class="max-w-xl mx-auto rounded-3xl border border-slate-200 bg-white p-8 sm:p-10 text-center shadow-lg">
            <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600">
                <svg class="h-8 w-8 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                </svg>
            </div>
            <h3 class="text-xl font-bold text-slate-900">{{ $statusMessage ?? __('ui.processing') }}</h3>
            <p class="mt-2 text-sm text-slate-500">{{ __('ui.status_processing') }}</p>
            <div class="mt-6 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                <div class="h-full w-full bg-gradient-to-r from-indigo-500 to-violet-500 animate-pulse rounded-full"></div>
            </div>
        </div>

    <!-- Success State -->
    @elseif($jobStatus === 'completed' && $this->fileJob)
        <div wire:key="step-completed">
            @include('livewire.tools.job-result', ['job' => $this->fileJob, 'processedFiles' => $this->processedFiles])
        </div>

    <!-- Failure State -->
    @elseif($jobStatus === 'failed')
        <div wire:key="step-failed" class="max-w-xl mx-auto rounded-3xl border border-rose-200 bg-rose-50/50 p-6 sm:p-8 text-center shadow-md">
            <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-rose-100 text-rose-600">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                </svg>
            </div>
            <h3 class="text-lg font-bold text-rose-900">{{ __('ui.status_failed') }}</h3>
            <p class="mt-1 text-sm text-rose-700">{{ $errorMessage }}</p>
            <button wire:click="resetWorkflow" class="mt-4 inline-flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 transition cursor-pointer">
                &larr; {{ __('ui.try_another') }}
            </button>
        </div>

    <!-- Upload & Workspace State -->
    @else
        <div wire:key="step-workspace">
            @if ($errors->any())
                <div class="max-w-3xl mx-auto mb-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 shadow-xs">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="max-w-3xl mx-auto space-y-6">
                @include('livewire.tools.partials.api-uploader.session-error-banner')

                <!-- 1. Dropzone when empty -->
                <div x-show="items.length === 0">
                    @include('livewire.tools.partials.api-uploader.dropzone', ['compact' => false, 'accept' => '.pdf'])
                </div>

                <!-- 2. Workspace when file is selected -->
                <div x-show="items.length > 0" class="space-y-6" style="display: none;">
                    <!-- Uploaded File Card -->
                    <template x-for="item in items" :key="item.id">
                        <div class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs">
                            <div class="flex items-center justify-between gap-4">
                                <div class="flex items-center gap-3 min-w-0">
                                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600 font-bold text-xs uppercase">
                                        PDF
                                    </div>
                                    <div class="min-w-0">
                                        <h4 class="truncate font-bold text-slate-900 text-sm sm:text-base" :title="item.name" x-text="item.name"></h4>
                                        <div class="flex items-center gap-2 mt-1">
                                            <template x-if="item.state === 'stored'">
                                                <span class="inline-flex items-center rounded-md bg-emerald-50 px-2 py-0.5 text-xs font-bold text-emerald-700">
                                                    {{ __('ui.state_uploaded') }}
                                                </span>
                                            </template>
                                            <template x-if="item.state === 'uploading'">
                                                <span class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 text-xs font-bold text-indigo-700">
                                                    <span x-text="item.progress + '%'"></span>
                                                </span>
                                            </template>
                                            <template x-if="item.state === 'queued'">
                                                <span class="inline-flex items-center rounded-md bg-amber-50 px-2 py-0.5 text-xs font-bold text-amber-700">
                                                    {{ __('ui.queued') }}
                                                </span>
                                            </template>
                                            <template x-if="item.state === 'rejected' || item.state === 'failed_retryable'">
                                                <span class="inline-flex items-center rounded-md bg-rose-50 px-2 py-0.5 text-xs font-bold text-rose-700" x-text="getErrorMessage(item.errorCode)">
                                                </span>
                                            </template>
                                            <span class="text-xs text-slate-400" x-text="formatBytes(item.size)"></span>
                                        </div>
                                    </div>
                                </div>
                                <button type="button"
                                        @click="remove(item.id)"
                                        class="text-xs font-semibold text-rose-600 hover:underline cursor-pointer shrink-0">
                                    {{ __('ui.clear_all') }}
                                </button>
                            </div>

                            <!-- Progress Bar while uploading -->
                            <template x-if="item.state === 'uploading'">
                                <div class="mt-3 h-1.5 w-full bg-slate-100 rounded-full overflow-hidden">
                                    <div class="h-full bg-indigo-600 rounded-full transition-all duration-200"
                                         :style="'width: ' + item.progress + '%'"></div>
                                </div>
                            </template>
                        </div>
                    </template>

                    <!-- Split Mode Selector -->
                    <div class="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs">
                        <label class="block text-sm font-bold text-slate-900 mb-4">
                            {{ __('tools.split_pdf.split_options') }}
                        </label>

                        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                            <!-- Mode A: Custom Ranges -->
                            <div wire:click="setMode('range')"
                                 class="rounded-2xl border-2 p-4 cursor-pointer transition flex flex-col justify-between {{ $mode === 'range' ? 'border-indigo-600 bg-indigo-50/30 ring-2 ring-indigo-500/20' : 'border-slate-200 hover:border-slate-300 bg-white' }}">
                                <div>
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded-md {{ $mode === 'range' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600' }}">
                                            Mode A
                                        </span>
                                        <input type="radio" name="split_mode" value="range" @checked($mode === 'range') class="text-indigo-600 pointer-events-none">
                                    </div>
                                    <h4 class="font-bold text-slate-900 text-sm mb-1">{{ __('tools.split_pdf.mode_range') }}</h4>
                                    <p class="text-xs text-slate-500 leading-relaxed">{{ __('tools.split_pdf.mode_range_desc') }}</p>
                                </div>
                            </div>

                            <!-- Mode B: Fixed page intervals -->
                            <div wire:click="setMode('every_n')"
                                 class="rounded-2xl border-2 p-4 cursor-pointer transition flex flex-col justify-between {{ $mode === 'every_n' ? 'border-indigo-600 bg-indigo-50/30 ring-2 ring-indigo-500/20' : 'border-slate-200 hover:border-slate-300 bg-white' }}">
                                <div>
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded-md {{ $mode === 'every_n' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600' }}">
                                            Mode B
                                        </span>
                                        <input type="radio" name="split_mode" value="every_n" @checked($mode === 'every_n') class="text-indigo-600 pointer-events-none">
                                    </div>
                                    <h4 class="font-bold text-slate-900 text-sm mb-1">{{ __('tools.split_pdf.mode_every_n') }}</h4>
                                    <p class="text-xs text-slate-500 leading-relaxed">{{ __('tools.split_pdf.mode_every_n_desc') }}</p>
                                </div>
                            </div>

                            <!-- Mode C: All individual pages -->
                            <div wire:click="setMode('all')"
                                 class="rounded-2xl border-2 p-4 cursor-pointer transition flex flex-col justify-between {{ $mode === 'all' ? 'border-indigo-600 bg-indigo-50/30 ring-2 ring-indigo-500/20' : 'border-slate-200 hover:border-slate-300 bg-white' }}">
                                <div>
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded-md {{ $mode === 'all' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600' }}">
                                            Mode C
                                        </span>
                                        <input type="radio" name="split_mode" value="all" @checked($mode === 'all') class="text-indigo-600 pointer-events-none">
                                    </div>
                                    <h4 class="font-bold text-slate-900 text-sm mb-1">{{ __('tools.split_pdf.mode_all') }}</h4>
                                    <p class="text-xs text-slate-500 leading-relaxed">{{ __('tools.split_pdf.mode_all_desc') }}</p>
                                </div>
                            </div>
                        </div>

                        <!-- Mode Inputs -->
                        <div class="mt-6 pt-6 border-t border-slate-100">
                            @if($mode === 'range')
                                <div class="space-y-2">
                                    <label class="block text-sm font-bold text-slate-900">
                                        {{ __('tools.split_pdf.mode_range') }}
                                    </label>
                                    <div class="relative">
                                        <input type="text"
                                               wire:model.live.debounce.300ms="range"
                                               placeholder="{{ __('tools.split_pdf.range_placeholder') }}"
                                               class="w-full rounded-xl border px-4 py-3 text-sm transition {{ $rangeError ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500 focus:ring-rose-500' : 'border-slate-300 bg-white focus:border-indigo-500 focus:ring-indigo-500' }}">
                                    </div>
                                    @if($rangeError)
                                        <p class="text-xs font-semibold text-rose-600 flex items-center gap-1.5 mt-1.5">
                                            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            {{ $rangeError }}
                                        </p>
                                    @else
                                        <p class="text-xs text-slate-500 mt-1">{{ __('tools.split_pdf.range_hint') }}</p>
                                    @endif
                                </div>

                            @elseif($mode === 'every_n')
                                <div class="space-y-2">
                                    <label class="block text-sm font-bold text-slate-900">
                                        {{ __('tools.split_pdf.every_n_label') }} N {{ __('tools.split_pdf.pages_unit') }}
                                    </label>
                                    <div class="flex items-center gap-3 max-w-xs">
                                        <input type="number"
                                               wire:model.live.debounce.300ms="everyN"
                                               min="1"
                                               class="w-32 rounded-xl border px-4 py-2.5 text-center font-bold text-base transition {{ $everyNError ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500' : 'border-slate-300 bg-white focus:border-indigo-500' }}">
                                        <span class="text-sm text-slate-600 font-medium">{{ __('tools.split_pdf.pages_unit') }}</span>
                                    </div>
                                    @if($everyNError)
                                        <p class="text-xs font-semibold text-rose-600 flex items-center gap-1.5 mt-1.5">
                                            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                            {{ $everyNError }}
                                        </p>
                                    @endif
                                </div>

                            @elseif($mode === 'all')
                                <div class="rounded-xl bg-slate-50 border border-slate-200/80 p-4 text-sm text-slate-700 flex items-center gap-3">
                                    <div class="h-8 w-8 rounded-lg bg-indigo-100 text-indigo-600 flex items-center justify-center shrink-0">
                                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4" />
                                        </svg>
                                    </div>
                                    <div>
                                        <p class="font-bold text-slate-900">{{ __('tools.split_pdf.zip_package_notice') }}</p>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <!-- Split Action Button -->
                    <button type="button"
                            @click="convert()"
                            :disabled="!canConvert || items.length !== 1"
                            :title="convertDisabledReason"
                            class="w-full flex items-center justify-center gap-2 rounded-2xl bg-indigo-600 py-4 px-6 text-base font-bold text-white shadow-lg shadow-indigo-600/25 hover:bg-indigo-700 transition active:scale-[0.99] disabled:opacity-50 cursor-pointer">
                        <span x-show="!isConverting">
                            {{ __('tools.split_pdf.action') }}
                        </span>
                        <span x-show="isConverting" class="flex items-center gap-2" style="display: none;">
                            <svg class="h-5 w-5 animate-spin" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                            </svg>
                            <span>{{ __('ui.processing') }}</span>
                        </span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
