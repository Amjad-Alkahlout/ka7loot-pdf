<div class="py-10 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto"
     x-data="apiUploader({
         tool: 'compress_pdf',
         accept: '.pdf',
         maxFiles: 1,
         previews: 'server',
         messages: @include('livewire.tools.partials.api-uploader.error-code-map')
     })">
    <!-- Header -->
    <div class="text-center mb-8">
        <h1 class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">{{ __('tools.compress_pdf.title') }}</h1>
        <p class="mt-2 text-base text-slate-600 max-w-xl mx-auto">{{ __('tools.compress_pdf.desc') }}</p>
    </div>

    <!-- Stepper -->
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
            @php
                $componentErrors = collect($errors->all())->reject(fn($msg) => in_array($msg, $errors->get('auth', [])));
            @endphp
            @if ($componentErrors->isNotEmpty())
                <div class="max-w-2xl mx-auto mb-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 shadow-xs">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ($componentErrors as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="max-w-2xl mx-auto space-y-6">
                @include('livewire.tools.partials.api-uploader.session-error-banner')

                <!-- 1. Dropzone when empty -->
                <div x-show="items.length === 0">
                    @include('livewire.tools.partials.api-uploader.dropzone', ['compact' => false, 'accept' => '.pdf'])
                </div>

                <!-- 2. Workspace when file is selected -->
                <div x-show="items.length > 0" class="space-y-6" style="display: none;">
                    <!-- Uploaded File Card -->
                    <template x-for="item in items" :key="item.id">
                        <div :data-id="item.id" class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs">
                            <div class="flex flex-col sm:flex-row items-center gap-5">
                                <!-- First-Page Thumbnail -->
                                <div class="w-32 sm:w-36 shrink-0">
                                    @include('livewire.tools.partials.api-uploader.thumbnail-cell')
                                </div>

                                <div class="flex-1 min-w-0 w-full">
                                    <div class="flex items-start justify-between gap-4">
                                        <div class="min-w-0">
                                            <h4 class="truncate font-bold text-slate-900 text-sm sm:text-base" :title="item.name" x-text="item.name"></h4>
                                            <div class="flex items-center gap-2 mt-1.5 flex-wrap">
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
                                        <button type="button"
                                                @click="remove(item.id)"
                                                class="text-xs font-semibold text-rose-600 hover:text-rose-700 hover:underline cursor-pointer shrink-0">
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
                            </div>
                        </div>
                    </template>

                    <!-- Engine Status Banner -->
                    <div class="rounded-2xl border p-4 text-xs {{ $hasGhostscript ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900' : 'border-amber-200 bg-amber-50/70 text-amber-900' }}">
                        <div class="flex items-start gap-3">
                            <span class="text-base">{{ $hasGhostscript ? '🚀' : 'ℹ️' }}</span>
                            <div>
                                <span class="font-bold">{{ __('ui.engine_used') }}:</span>
                                <span class="font-semibold">{{ $hasGhostscript ? __('ui.deep_compression') : __('ui.limited_optimization') }}</span>
                                @if(!$hasGhostscript)
                                    <p class="mt-1 text-amber-800 leading-relaxed">{{ __('ui.limited_opt_notice') }}</p>
                                @endif
                            </div>
                        </div>
                    </div>

                    <!-- Method Switcher (Presets vs Target Size) -->
                    <div class="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs space-y-5">
                        <div>
                            <label class="block text-sm font-bold text-slate-900 mb-3">{{ __('tools.compress_pdf.method') }}</label>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="relative flex items-center gap-3 p-3.5 rounded-xl border-2 cursor-pointer transition {{ $compressionMethod === 'preset' ? 'border-indigo-600 bg-indigo-50/30' : 'border-slate-200 hover:border-slate-300' }}">
                                    <input type="radio" wire:model.live="compressionMethod" value="preset" class="sr-only">
                                    <span class="h-4 w-4 rounded-full border flex items-center justify-center {{ $compressionMethod === 'preset' ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300' }}">
                                        @if($compressionMethod === 'preset')
                                            <span class="h-1.5 w-1.5 rounded-full bg-white"></span>
                                        @endif
                                    </span>
                                    <span class="font-bold text-sm text-slate-900">{{ __('tools.compress_pdf.method_preset') }}</span>
                                </label>

                                <label class="relative flex items-center gap-3 p-3.5 rounded-xl border-2 cursor-pointer transition {{ $compressionMethod === 'target' ? 'border-indigo-600 bg-indigo-50/30' : 'border-slate-200 hover:border-slate-300' }}">
                                    <input type="radio" wire:model.live="compressionMethod" value="target" class="sr-only">
                                    <span class="h-4 w-4 rounded-full border flex items-center justify-center {{ $compressionMethod === 'target' ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300' }}">
                                        @if($compressionMethod === 'target')
                                            <span class="h-1.5 w-1.5 rounded-full bg-white"></span>
                                        @endif
                                    </span>
                                    <span class="font-bold text-sm text-slate-900">{{ __('tools.compress_pdf.method_target') }}</span>
                                </label>
                            </div>
                        </div>

                        @if($compressionMethod === 'preset')
                            <!-- Compression Level Cards -->
                            <div class="space-y-3 pt-2">
                                <label class="block text-sm font-bold text-slate-900">{{ __('tools.compress_pdf.level') }}</label>
                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    <label class="relative flex flex-col p-4 rounded-xl border-2 cursor-pointer transition {{ $level === 'low' ? 'border-indigo-600 bg-indigo-50/30' : 'border-slate-200 hover:border-slate-300' }}">
                                        <input type="radio" wire:model.live="level" value="low" class="sr-only">
                                        <span class="font-bold text-sm text-slate-900">{{ __('tools.compress_pdf.level_low') }}</span>
                                        <span class="mt-1 text-xs text-slate-500">{{ __('tools.compress_pdf.level_low_desc') }}</span>
                                    </label>
                                    <label class="relative flex flex-col p-4 rounded-xl border-2 cursor-pointer transition {{ $level === 'recommended' ? 'border-indigo-600 bg-indigo-50/30' : 'border-slate-200 hover:border-slate-300' }}">
                                        <input type="radio" wire:model.live="level" value="recommended" class="sr-only">
                                        <span class="font-bold text-sm text-slate-900">{{ __('tools.compress_pdf.level_recommended') }}</span>
                                        <span class="mt-1 text-xs text-slate-500">{{ __('tools.compress_pdf.level_recommended_desc') }}</span>
                                    </label>
                                    <label class="relative flex flex-col p-4 rounded-xl border-2 cursor-pointer transition {{ $level === 'extreme' ? 'border-indigo-600 bg-indigo-50/30' : 'border-slate-200 hover:border-slate-300' }}">
                                        <input type="radio" wire:model.live="level" value="extreme" class="sr-only">
                                        <span class="font-bold text-sm text-slate-900">{{ __('tools.compress_pdf.level_extreme') }}</span>
                                        <span class="mt-1 text-xs text-slate-500">{{ __('tools.compress_pdf.level_extreme_desc') }}</span>
                                    </label>
                                </div>
                            </div>
                        @else
                            <!-- Target Size Controls -->
                            <div class="space-y-4 pt-2">
                                @if(!$hasGhostscript)
                                    <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900">
                                        <strong>{{ __('ui.engine_used') }}:</strong> {{ __('tools.compress_pdf.ghostscript_required_target') }}
                                    </div>
                                @endif

                                <div>
                                    <label class="block text-sm font-bold text-slate-900 mb-1.5">{{ __('tools.compress_pdf.target_size_label') }}</label>
                                    <div class="flex items-center gap-2">
                                        <div class="relative flex-1">
                                            <input type="number"
                                                   step="any"
                                                   min="1"
                                                   wire:model.live="targetValue"
                                                   class="w-full rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-800 focus:border-indigo-600 focus:ring-2 focus:ring-indigo-600/20"
                                                   placeholder="e.g. 500">
                                        </div>
                                        <select wire:model.live="targetUnit"
                                                class="rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-sm font-semibold text-slate-800 focus:border-indigo-600 focus:ring-2 focus:ring-indigo-600/20">
                                            <option value="kb">{{ __('tools.unit_kb') }}</option>
                                            <option value="mb">{{ __('tools.unit_mb') }}</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Quality Priority -->
                                <div>
                                    <label class="block text-sm font-bold text-slate-900 mb-2">{{ __('tools.compress_pdf.priority') }}</label>
                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                                        <label class="flex items-center gap-2.5 p-3 rounded-xl border cursor-pointer text-xs {{ $targetPriority === 'max_quality' ? 'border-indigo-600 bg-indigo-50/40 text-indigo-900 font-bold' : 'border-slate-200 text-slate-700' }}">
                                            <input type="radio" wire:model.live="targetPriority" value="max_quality" class="sr-only">
                                            <span>{{ __('tools.compress_pdf.priority_max_quality') }}</span>
                                        </label>
                                        <label class="flex items-center gap-2.5 p-3 rounded-xl border cursor-pointer text-xs {{ $targetPriority === 'balanced' ? 'border-indigo-600 bg-indigo-50/40 text-indigo-900 font-bold' : 'border-slate-200 text-slate-700' }}">
                                            <input type="radio" wire:model.live="targetPriority" value="balanced" class="sr-only">
                                            <span>{{ __('tools.compress_pdf.priority_balanced') }}</span>
                                        </label>
                                        <label class="flex items-center gap-2.5 p-3 rounded-xl border cursor-pointer text-xs {{ $targetPriority === 'smallest' ? 'border-indigo-600 bg-indigo-50/40 text-indigo-900 font-bold' : 'border-slate-200 text-slate-700' }}">
                                            <input type="radio" wire:model.live="targetPriority" value="smallest" class="sr-only">
                                            <span>{{ __('tools.compress_pdf.priority_smallest') }}</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>

                    <!-- Submit Button -->
                    <button type="button"
                            @click="convert()"
                            :disabled="!canConvert || items.length !== 1"
                            :title="convertDisabledReason"
                            class="w-full flex items-center justify-center gap-2 rounded-2xl bg-indigo-600 py-4 px-6 text-base font-bold text-white shadow-lg shadow-indigo-600/25 hover:bg-indigo-700 transition active:scale-[0.99] disabled:opacity-50 cursor-pointer">
                        <span x-show="!isConverting">
                            @if($compressionMethod === 'target' && is_numeric($targetValue) && (float)$targetValue > 0)
                                {{ __('tools.compress_pdf.action_target', ['size' => $targetValue, 'unit' => ($targetUnit === 'mb' ? __('tools.unit_mb') : __('tools.unit_kb'))]) }}
                            @else
                                {{ __('tools.compress_pdf.action') }}
                            @endif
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

        <!-- Larger Page Preview Lightbox / Modal -->
        @include('livewire.tools.partials.api-uploader.preview-modal')
    @endif
</div>
