<div class="py-10 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto"
     x-data="apiUploader({
         tool: 'compress_image',
         accept: '.jpg,.jpeg,.png,.webp',
         maxFiles: 1,
         previews: 'server',
         messages: @include('livewire.tools.partials.api-uploader.error-code-map')
     })"
     x-effect="if (items.length === 1 && $wire.compressionMethod === 'target' && !$wire.targetValue) { const sizeKb = Number(items[0].size) / 1024; if (Number.isFinite(sizeKb) && sizeKb > 0) { const unit = sizeKb > 1024 ? 'mb' : 'kb'; const value = unit === 'mb' ? (sizeKb / 1024 * 0.5).toFixed(1) : String(Math.max(20, Math.round(sizeKb * 0.5))); $wire.set('targetUnit', unit).then(() => $wire.set('targetValue', value)); } }">
    <!-- Header -->
    <div class="text-center mb-8">
        <h1 class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">{{ __('tools.compress_image.title') }}</h1>
        <p class="mt-2 text-base text-slate-600 max-w-xl mx-auto">{{ __('tools.compress_image.desc') }}</p>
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
            @if ($errors->any())
                <div class="max-w-2xl mx-auto mb-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 shadow-xs">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="max-w-4xl mx-auto space-y-6">
                @include('livewire.tools.partials.api-uploader.session-error-banner')

                <!-- 1. Dropzone when empty -->
                <div x-show="items.length === 0">
                    @include('livewire.tools.partials.api-uploader.dropzone', ['compact' => false, 'accept' => '.jpg,.jpeg,.png,.webp'])
                    <p class="mt-3 text-center text-xs text-slate-500">{{ __('ui.max_size_hint', ['size' => $this->getMaxImageSizeMb()]) }}</p>
                </div>

                <!-- 2. Workspace when file is selected -->
                <div x-show="items.length > 0" class="space-y-6" style="display: none;">
                    <template x-for="item in items" :key="item.id">
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-6 items-start rounded-3xl border border-slate-200/80 bg-white p-6 shadow-xs">
                            <!-- Left: Image Preview Card -->
                            <div class="md:col-span-5 flex flex-col items-center">
                                <div class="relative w-full aspect-4/3 rounded-2xl bg-slate-100 border border-slate-200 overflow-hidden flex items-center justify-center shadow-inner">
                                    <template x-if="item.previewUrl">
                                        <button type="button"
                                                @click="openPreview(item.previewUrl, item.name, item.size >= 1048576 ? (item.size / 1048576).toFixed(1) + ' MB' : (item.size / 1024).toFixed(1) + ' KB')"
                                                title="{{ __('ui.click_to_preview') }}"
                                                class="h-full w-full flex items-center justify-center cursor-zoom-in">
                                            <img :src="item.previewUrl"
                                                 :alt="item.name"
                                                 class="max-h-full max-w-full object-contain relative z-10 transition-transform duration-200 hover:scale-105">
                                        </button>
                                    </template>
                                    <template x-if="!item.previewUrl">
                                        <div class="flex flex-col items-center justify-center text-slate-400 p-4">
                                            <svg class="h-8 w-8 mb-1.5 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                            </svg>
                                            <span class="text-xs font-medium">{{ __('ui.file_uploaded') }}</span>
                                        </div>
                                    </template>
                                </div>
                                <div class="mt-3 w-full flex justify-between items-center text-xs text-slate-500">
                                    <div class="min-w-0 text-left">
                                        <p class="truncate max-w-[200px] font-medium text-slate-700" :title="item.name" x-text="item.name"></p>
                                        <div class="flex items-center gap-2 mt-0.5">
                                            <template x-if="item.state === 'stored'">
                                                <span class="inline-flex items-center rounded-md bg-emerald-50 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700">{{ __('ui.state_uploaded') }}</span>
                                            </template>
                                            <template x-if="item.state === 'uploading'">
                                                <span class="inline-flex items-center rounded-md bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold text-indigo-700" x-text="item.progress + '%'"></span>
                                            </template>
                                            <template x-if="item.state === 'queued'">
                                                <span class="inline-flex items-center rounded-md bg-amber-50 px-1.5 py-0.5 text-[10px] font-bold text-amber-700">{{ __('ui.queued') }}</span>
                                            </template>
                                            <span class="text-[11px] text-slate-400" x-text="formatBytes(item.size)"></span>
                                        </div>
                                    </div>
                                    <button type="button" @click="remove(item.id)" class="text-rose-600 hover:text-rose-700 font-semibold cursor-pointer">
                                        {{ __('ui.cancel') }}
                                    </button>
                                </div>
                            </div>

                            <!-- Right: Compression Settings & Actions -->
                            <div class="md:col-span-7 space-y-5">
                                <!-- Engine Badge -->
                                <div class="rounded-2xl border border-indigo-200 bg-indigo-50/70 p-3 text-xs text-indigo-950">
                                    <div class="flex items-start gap-2.5">
                                        <span class="text-base">🖼️</span>
                                        <div>
                                            <span class="font-bold">{{ __('ui.engine_used') }}:</span>
                                            <span class="font-semibold">{{ __('ui.engine_image_gd') }}</span>
                                        </div>
                                    </div>
                                </div>

                                <!-- Method Switcher (Presets vs Target Size) -->
                                <div class="rounded-2xl border border-slate-200/80 bg-slate-50/50 p-4 space-y-4">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-800 uppercase tracking-wider mb-2.5">{{ __('tools.compress_image.method') }}</label>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                            <label class="relative flex items-center gap-2.5 p-3 rounded-xl border-2 cursor-pointer transition {{ $compressionMethod === 'preset' ? 'border-indigo-600 bg-white' : 'border-slate-200 bg-white/50 hover:border-slate-300' }}">
                                                <input type="radio" wire:model.live="compressionMethod" value="preset" class="sr-only">
                                                <span class="h-4 w-4 rounded-full border flex items-center justify-center {{ $compressionMethod === 'preset' ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300' }}">
                                                    @if($compressionMethod === 'preset')
                                                        <span class="h-1.5 w-1.5 rounded-full bg-white"></span>
                                                    @endif
                                                </span>
                                                <span class="font-bold text-xs text-slate-900">{{ __('tools.compress_image.method_preset') }}</span>
                                            </label>

                                            <label class="relative flex items-center gap-2.5 p-3 rounded-xl border-2 cursor-pointer transition {{ $compressionMethod === 'target' ? 'border-indigo-600 bg-white' : 'border-slate-200 bg-white/50 hover:border-slate-300' }}">
                                                <input type="radio" wire:model.live="compressionMethod" value="target" class="sr-only">
                                                <span class="h-4 w-4 rounded-full border flex items-center justify-center {{ $compressionMethod === 'target' ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-300' }}">
                                                    @if($compressionMethod === 'target')
                                                        <span class="h-1.5 w-1.5 rounded-full bg-white"></span>
                                                    @endif
                                                </span>
                                                <span class="font-bold text-xs text-slate-900">{{ __('tools.compress_image.method_target') }}</span>
                                            </label>
                                        </div>
                                    </div>

                                    @if($compressionMethod === 'preset')
                                        <!-- Preset Cards -->
                                        <div class="space-y-2 pt-1">
                                            <label class="block text-xs font-bold text-slate-800">{{ __('tools.compress_image.quality') }}</label>
                                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                                <label class="relative flex flex-col p-3 rounded-xl border-2 cursor-pointer transition {{ $level === 'low' ? 'border-indigo-600 bg-indigo-50/40' : 'border-slate-200 bg-white hover:border-slate-300' }}">
                                                    <input type="radio" wire:model.live="level" value="low" class="sr-only">
                                                    <span class="font-bold text-xs text-slate-900">{{ __('tools.compress_pdf.level_low') }}</span>
                                                    <span class="mt-1 text-[10px] text-slate-500">{{ __('tools.compress_image.quality_approx', ['percent' => 85]) }}</span>
                                                </label>
                                                <label class="relative flex flex-col p-3 rounded-xl border-2 cursor-pointer transition {{ $level === 'recommended' ? 'border-indigo-600 bg-indigo-50/40' : 'border-slate-200 bg-white hover:border-slate-300' }}">
                                                    <input type="radio" wire:model.live="level" value="recommended" class="sr-only">
                                                    <span class="font-bold text-xs text-slate-900">{{ __('tools.compress_pdf.level_recommended') }}</span>
                                                    <span class="mt-1 text-[10px] text-slate-500">{{ __('tools.compress_image.quality_approx', ['percent' => 70]) }}</span>
                                                </label>
                                                <label class="relative flex flex-col p-3 rounded-xl border-2 cursor-pointer transition {{ $level === 'extreme' ? 'border-indigo-600 bg-indigo-50/40' : 'border-slate-200 bg-white hover:border-slate-300' }}">
                                                    <input type="radio" wire:model.live="level" value="extreme" class="sr-only">
                                                    <span class="font-bold text-xs text-slate-900">{{ __('tools.compress_pdf.level_extreme') }}</span>
                                                    <span class="mt-1 text-[10px] text-slate-500">{{ __('tools.compress_image.quality_approx', ['percent' => 50]) }}</span>
                                                </label>
                                            </div>
                                        </div>
                                    @else
                                        <!-- Target Size Controls -->
                                        <div class="space-y-4 pt-1">
                                            <div>
                                                <label class="block text-xs font-bold text-slate-800 mb-1.5">{{ __('tools.compress_image.target_size_label') }}</label>
                                                <div class="flex items-center gap-2">
                                                    <div class="relative flex-1">
                                                        <input type="number"
                                                               step="any"
                                                               min="1"
                                                               wire:model.live="targetValue"
                                                               class="w-full rounded-xl border border-slate-300 px-3.5 py-2 text-xs font-semibold text-slate-800 focus:border-indigo-600 focus:ring-2 focus:ring-indigo-600/20"
                                                               placeholder="e.g. 200">
                                                    </div>
                                                    <select wire:model.live="targetUnit"
                                                            class="rounded-xl border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-800 focus:border-indigo-600 focus:ring-2 focus:ring-indigo-600/20">
                                                        <option value="kb">{{ __('tools.unit_kb') }}</option>
                                                        <option value="mb">{{ __('tools.unit_mb') }}</option>
                                                    </select>
                                                </div>
                                            </div>

                                            <div>
                                                <label class="block text-xs font-bold text-slate-800 mb-2">{{ __('tools.compress_image.priority') }}</label>
                                                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                                    <label class="flex items-center gap-2 p-2.5 rounded-xl border cursor-pointer text-xs {{ $targetPriority === 'max_quality' ? 'border-indigo-600 bg-indigo-50/40 text-indigo-900 font-bold' : 'border-slate-200 bg-white text-slate-700' }}">
                                                        <input type="radio" wire:model.live="targetPriority" value="max_quality" class="sr-only">
                                                        <span>{{ __('tools.compress_image.priority_max_quality') }}</span>
                                                    </label>
                                                    <label class="flex items-center gap-2 p-2.5 rounded-xl border cursor-pointer text-xs {{ $targetPriority === 'balanced' ? 'border-indigo-600 bg-indigo-50/40 text-indigo-900 font-bold' : 'border-slate-200 bg-white text-slate-700' }}">
                                                        <input type="radio" wire:model.live="targetPriority" value="balanced" class="sr-only">
                                                        <span>{{ __('tools.compress_image.priority_balanced') }}</span>
                                                    </label>
                                                    <label class="flex items-center gap-2 p-2.5 rounded-xl border cursor-pointer text-xs {{ $targetPriority === 'smallest' ? 'border-indigo-600 bg-indigo-50/40 text-indigo-900 font-bold' : 'border-slate-200 bg-white text-slate-700' }}">
                                                        <input type="radio" wire:model.live="targetPriority" value="smallest" class="sr-only">
                                                        <span>{{ __('tools.compress_image.priority_smallest') }}</span>
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                </div>

                                <!-- Action Button -->
                                <button type="button"
                                        @click="convert()"
                                        :disabled="!canConvert || items.length !== 1"
                                        :title="convertDisabledReason"
                                        class="w-full flex items-center justify-center gap-2 rounded-2xl bg-indigo-600 py-3.5 px-6 text-sm font-bold text-white shadow-lg shadow-indigo-600/25 hover:bg-indigo-700 transition active:scale-[0.99] disabled:opacity-50 cursor-pointer">
                                    <span x-show="!isConverting">
                                        @if($compressionMethod === 'target' && is_numeric($targetValue) && (float)$targetValue > 0)
                                            {{ __('tools.compress_image.action_target', ['size' => $targetValue, 'unit' => ($targetUnit === 'mb' ? __('tools.unit_mb') : __('tools.unit_kb'))]) }}
                                        @else
                                            {{ __('tools.compress_image.action') }}
                                        @endif
                                    </span>
                                    <span x-show="isConverting" class="flex items-center gap-2" style="display: none;">
                                        <svg class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                                        </svg>
                                        <span>{{ __('ui.processing') }}</span>
                                    </span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    @endif

    @include('livewire.tools.partials.api-uploader.preview-modal')
</div>
