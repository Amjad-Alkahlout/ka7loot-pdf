<div class="py-10 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto"
     x-data="apiUploader({
         tool: 'split_pdf',
         accept: '.pdf',
         maxFiles: 1,
         previews: 'server',
         messages: @include('livewire.tools.partials.api-uploader.error-code-map')
     })">

    <!-- Header -->
    <div class="text-center mb-8">
        <h1 class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight">
            {{ __('tools.split_pdf.title') }}
        </h1>
        <p class="mt-2 text-base text-slate-600 max-w-xl mx-auto">
            {{ __('tools.split_pdf.desc') }}
        </p>
    </div>

    <!-- Authoritative State Stepper -->
    @include('livewire.tools.api-workflow-stepper', ['jobStatus' => $jobStatus])

    <!-- Processing State -->
    @if($jobStatus === 'processing')
        <div wire:key="step-processing"
             class="max-w-xl mx-auto rounded-3xl border border-slate-200 bg-white p-8 sm:p-10 text-center shadow-lg">

            <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600">
                <svg class="h-8 w-8 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                </svg>
            </div>

            <h3 class="text-xl font-bold text-slate-900">
                {{ $statusMessage ?? __('ui.processing') }}
            </h3>

            <p class="mt-2 text-sm text-slate-500">
                {{ __('ui.status_processing') }}
            </p>

            <div class="mt-6 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                <div class="h-full w-full bg-gradient-to-r from-indigo-500 to-violet-500 animate-pulse rounded-full"></div>
            </div>
        </div>

        <!-- Success State -->
    @elseif($jobStatus === 'completed' && $this->fileJob)
        <div wire:key="step-completed">
            @include('livewire.tools.job-result', [
                'job' => $this->fileJob,
                'processedFiles' => $this->processedFiles
            ])
        </div>

        <!-- Failure State -->
    @elseif($jobStatus === 'failed')
        <div wire:key="step-failed"
             class="max-w-xl mx-auto rounded-3xl border border-rose-200 bg-rose-50/50 p-6 sm:p-8 text-center shadow-md">

            <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-rose-100 text-rose-600">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round"
                          stroke-linejoin="round"
                          stroke-width="2"
                          d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                </svg>
            </div>

            <h3 class="text-lg font-bold text-rose-900">
                {{ __('ui.status_failed') }}
            </h3>

            <p class="mt-1 text-sm text-rose-700">
                {{ $errorMessage }}
            </p>

            <button wire:click="resetWorkflow"
                    class="mt-4 inline-flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 transition cursor-pointer">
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
                <div class="max-w-3xl mx-auto mb-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 shadow-xs">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach ($componentErrors as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="max-w-3xl mx-auto space-y-6">

                @include('livewire.tools.partials.api-uploader.session-error-banner')

                <!-- Dropzone -->
                <div x-show="items.length === 0">
                    @include('livewire.tools.partials.api-uploader.dropzone', [
                        'compact' => false,
                        'accept' => '.pdf'
                    ])
                </div>

                <!-- Workspace -->
                <div x-show="items.length > 0"
                     class="space-y-6"
                     style="display: none;">

                    <!-- Uploaded File Card -->
                    <template x-for="item in items" :key="item.id">

                        <div
                            :data-id="item.id"
                            x-effect="if (item.state === 'stored') ensurePdfPages(item)"
                            class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs"
                        >

                            <!-- File Information -->
                            <div class="flex items-center justify-between gap-4">

                                <div class="flex items-center gap-3 min-w-0">

                                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600 font-bold text-xs uppercase">
                                        PDF
                                    </div>

                                    <div class="min-w-0">

                                        <h4 class="truncate font-bold text-slate-900 text-sm sm:text-base"
                                            :title="item.name"
                                            x-text="item.name">
                                        </h4>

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
                                                <span class="inline-flex items-center rounded-md bg-rose-50 px-2 py-0.5 text-xs font-bold text-rose-700"
                                                      x-text="getErrorMessage(item.errorCode)">
                                                </span>
                                            </template>

                                            <span class="text-xs text-slate-400"
                                                  x-text="item.size >= 1048576 ? (item.size/1048576).toFixed(1) + ' MB' : (item.size/1024).toFixed(1) + ' KB'">
                                            </span>

                                        </div>
                                    </div>
                                </div>

                                <button type="button"
                                        @click="remove(item.id)"
                                        class="text-xs font-semibold text-rose-600 hover:underline cursor-pointer shrink-0">
                                    {{ __('ui.clear_all') }}
                                </button>

                            </div>

                            <!-- Upload Progress -->
                            <template x-if="item.state === 'uploading'">
                                <div class="mt-3 h-1.5 w-full bg-slate-100 rounded-full overflow-hidden">
                                    <div class="h-full bg-indigo-600 rounded-full transition-all duration-200"
                                         :style="'width: ' + item.progress + '%'">
                                    </div>
                                </div>
                            </template>

                            <!-- PDF Pages Preview -->
                            <div class="mt-5">

                                <!-- Preview Header -->
                                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">

                                    <div>
                                        <h5 class="text-sm font-bold text-slate-900">
                                            PDF Pages
                                        </h5>

                                        <p class="text-xs text-slate-500 mt-1">
                                            <span x-text="pdfPages.length"></span>
                                            /
                                            <span x-text="pdfPageCount || '—'"></span>
                                            pages loaded
                                        </p>
                                    </div>

                                    <div class="flex items-center gap-3">
                                        <span
                                            x-show="pdfPagesLoading"
                                            class="text-xs font-medium text-indigo-600"
                                        >
                                            Loading pages...
                                        </span>

                                        <div class="flex items-center gap-2">
                                            <span class="inline-flex items-center gap-1.5 text-xs text-slate-700 font-medium">
                                                <span class="flex h-3.5 w-3.5 items-center justify-center rounded-xs bg-purple-600 text-white shadow-2xs">
                                                    <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                                    </svg>
                                                </span>
                                                {{ __('tools.split_pdf.included') }}
                                            </span>
                                            <template x-if="$wire && $wire.mode === 'range'">
                                                <span class="inline-flex items-center gap-1.5 text-xs text-slate-500 font-medium ml-2 rtl:mr-2">
                                                    <span class="flex h-3.5 w-3.5 items-center justify-center rounded-xs border border-slate-300 bg-white shadow-2xs"></span>
                                                    {{ __('tools.split_pdf.excluded') }}
                                                </span>
                                            </template>
                                        </div>
                                    </div>

                                </div>

                                <!-- Pages Grid -->
                                <template x-if="pdfPages.length > 0">
                                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4 max-h-[560px] overflow-y-auto p-1">

                                        <template x-for="page in pdfPages" :key="page.page">

                                            <div
                                                :data-pdf-page="page.page"
                                                @click="togglePage(page.page)"
                                                :title="$wire && $wire.mode === 'range' ? ('Click to toggle page ' + page.page) : ('Page ' + page.page)"
                                                :class="getPageColorClasses(page.page)"
                                                class="group relative flex flex-col rounded-xl border-2 transition-all duration-150 cursor-pointer overflow-hidden select-none min-w-0"
                                            >

                                                <!-- Top Overlay: Page number + Group Badge (Left) and Inspect + Checkbox (Right) -->
                                                <div class="absolute inset-x-0 top-0 z-10 p-2 flex items-center justify-between pointer-events-none">

                                                    <!-- Left: Page number overlay -->
                                                    <div class="flex items-center gap-1.5">
                                                        <span
                                                            class="inline-flex items-center px-2 py-0.5 rounded-md text-[11px] font-semibold bg-slate-900/80 text-white shadow-xs backdrop-blur-xs"
                                                            x-text="'Page ' + page.page"
                                                        ></span>
                                                        <template x-if="getPageBadge(page.page) && getPageBadge(page.page) !== '-'">
                                                            <span
                                                                class="inline-flex items-center px-1.5 py-0.5 rounded-md text-[10px] font-bold shadow-xs"
                                                                :class="getPageBadgeClasses(page.page)"
                                                                x-text="getPageBadge(page.page)"
                                                            ></span>
                                                        </template>
                                                    </div>

                                                    <!-- Right: Zoom preview button + Selection indicator -->
                                                    <div class="flex items-center gap-1.5 pointer-events-auto">
                                                        <button
                                                            @click.stop="openPreview(page.url, 'Page ' + page.page, getPageBadge(page.page) !== '-' ? getPageBadge(page.page) : '')"
                                                            type="button"
                                                            title="{{ __('tools.split_pdf.inspect_page') }}"
                                                            class="opacity-0 group-hover:opacity-100 focus:opacity-100 transition-opacity p-1 rounded-md bg-white/95 hover:bg-white text-slate-600 hover:text-purple-600 shadow-xs cursor-pointer border border-slate-200/80 backdrop-blur-xs"
                                                        >
                                                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v3m0 0v3m0-3h3m-3 0H7" />
                                                            </svg>
                                                        </button>

                                                        <div
                                                            class="flex h-5 w-5 items-center justify-center rounded-md border transition-colors shadow-xs"
                                                            :class="isPageIncluded(page.page)
                                                                ? 'bg-purple-600 border-purple-600 text-white'
                                                                : 'bg-white/90 border-slate-300 text-transparent group-hover:border-slate-400'"
                                                        >
                                                            <svg class="h-3.5 w-3.5 stroke-[2.5]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                                            </svg>
                                                        </div>
                                                    </div>

                                                </div>

                                                <!-- Full Area PDF Page Image -->
                                                <div class="relative w-full aspect-[3/4] flex items-center justify-center overflow-hidden">
                                                    <img
                                                        :src="page.url"
                                                        :alt="'Page ' + page.page"
                                                        loading="lazy"
                                                        decoding="async"
                                                        class="w-full h-full object-contain p-1.5 transition-transform duration-200 group-hover:scale-[1.01]"
                                                    >
                                                </div>

                                            </div>

                                        </template>

                                    </div>
                                </template>

                                <!-- Initial Loading -->
                                <div
                                    x-show="pdfPagesLoading && pdfPages.length === 0"
                                    class="py-10 text-center text-sm text-slate-500"
                                >
                                    Loading PDF pages...
                                </div>

                                <!-- Loading Error -->
                                <div
                                    x-show="pdfPagesError"
                                    x-cloak
                                    class="mt-4 rounded-xl border border-rose-200 bg-rose-50 p-4 flex items-center justify-between gap-3"
                                >

                                    <p class="text-sm text-rose-700"
                                       x-text="pdfPagesError">
                                    </p>

                                    <button
                                        type="button"
                                        @click="retryPdfPages()"
                                        class="shrink-0 rounded-lg bg-rose-600 px-3 py-2 text-xs font-bold text-white hover:bg-rose-700"
                                    >
                                        Retry
                                    </button>

                                </div>

                                <!-- Loading More Pages -->
                                <div
                                    x-show="pdfPagesLoading && pdfPages.length > 0"
                                    class="py-5 text-center text-xs text-slate-500"
                                >
                                    Loading more pages...
                                </div>

                                <!-- All Pages Loaded -->
                                <div
                                    x-show="!pdfPagesHasMore && pdfPages.length > 0 && !pdfPagesLoading"
                                    class="pt-4 text-center text-xs text-slate-400"
                                >
                                    All pages loaded
                                </div>

                            </div>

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

                                        <input type="radio"
                                               name="split_mode"
                                               value="range"
                                               @checked($mode === 'range')
                                               class="text-indigo-600 pointer-events-none">
                                    </div>

                                    <h4 class="font-bold text-slate-900 text-sm mb-1">
                                        {{ __('tools.split_pdf.mode_range') }}
                                    </h4>

                                    <p class="text-xs text-slate-500 leading-relaxed">
                                        {{ __('tools.split_pdf.mode_range_desc') }}
                                    </p>
                                </div>
                            </div>

                            <!-- Mode B: Fixed Page Intervals -->
                            <div wire:click="setMode('every_n')"
                                 class="rounded-2xl border-2 p-4 cursor-pointer transition flex flex-col justify-between {{ $mode === 'every_n' ? 'border-indigo-600 bg-indigo-50/30 ring-2 ring-indigo-500/20' : 'border-slate-200 hover:border-slate-300 bg-white' }}">

                                <div>
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded-md {{ $mode === 'every_n' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600' }}">
                                            Mode B
                                        </span>

                                        <input type="radio"
                                               name="split_mode"
                                               value="every_n"
                                               @checked($mode === 'every_n')
                                               class="text-indigo-600 pointer-events-none">
                                    </div>

                                    <h4 class="font-bold text-slate-900 text-sm mb-1">
                                        {{ __('tools.split_pdf.mode_every_n') }}
                                    </h4>

                                    <p class="text-xs text-slate-500 leading-relaxed">
                                        {{ __('tools.split_pdf.mode_every_n_desc') }}
                                    </p>
                                </div>
                            </div>

                            <!-- Mode C: All Individual Pages -->
                            <div wire:click="setMode('all')"
                                 class="rounded-2xl border-2 p-4 cursor-pointer transition flex flex-col justify-between {{ $mode === 'all' ? 'border-indigo-600 bg-indigo-50/30 ring-2 ring-indigo-500/20' : 'border-slate-200 hover:border-slate-300 bg-white' }}">

                                <div>
                                    <div class="flex items-center justify-between mb-2">
                                        <span class="text-xs font-bold uppercase tracking-wider px-2 py-0.5 rounded-md {{ $mode === 'all' ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600' }}">
                                            Mode C
                                        </span>

                                        <input type="radio"
                                               name="split_mode"
                                               value="all"
                                               @checked($mode === 'all')
                                               class="text-indigo-600 pointer-events-none">
                                    </div>

                                    <h4 class="font-bold text-slate-900 text-sm mb-1">
                                        {{ __('tools.split_pdf.mode_all') }}
                                    </h4>

                                    <p class="text-xs text-slate-500 leading-relaxed">
                                        {{ __('tools.split_pdf.mode_all_desc') }}
                                    </p>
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
                                               @input="localRange = $event.target.value"
                                               placeholder="{{ __('tools.split_pdf.range_placeholder') }}"
                                               class="w-full rounded-xl border px-4 py-3 text-sm transition {{ $rangeError ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500 focus:ring-rose-500' : 'border-slate-300 bg-white focus:border-indigo-500 focus:ring-indigo-500' }}">
                                    </div>

                                    @if($rangeError)
                                        <p class="text-xs font-semibold text-rose-600 flex items-center gap-1.5 mt-1.5">
                                            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round"
                                                      stroke-linejoin="round"
                                                      stroke-width="2"
                                                      d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>

                                            {{ $rangeError }}
                                        </p>
                                    @else
                                        <p class="text-xs text-slate-500 mt-1">
                                            {{ __('tools.split_pdf.range_hint') }}
                                        </p>
                                    @endif

                                </div>

                            @elseif($mode === 'every_n')
                                <div class="space-y-2">

                                    <label class="block text-sm font-bold text-slate-900">
                                        {{ __('tools.split_pdf.every_n_label') }}
                                        N
                                        {{ __('tools.split_pdf.pages_unit') }}
                                    </label>

                                    <div class="flex items-center gap-3 max-w-xs">
                                        <input type="number"
                                               wire:model.live.debounce.300ms="everyN"
                                               min="1"
                                               class="w-32 rounded-xl border px-4 py-2.5 text-center font-bold text-base transition {{ $everyNError ? 'border-rose-300 bg-rose-50/30 focus:border-rose-500' : 'border-slate-300 bg-white focus:border-indigo-500' }}">

                                        <span class="text-sm text-slate-600 font-medium">
                                            {{ __('tools.split_pdf.pages_unit') }}
                                        </span>
                                    </div>

                                    @if($everyNError)
                                        <p class="text-xs font-semibold text-rose-600 flex items-center gap-1.5 mt-1.5">
                                            <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round"
                                                      stroke-linejoin="round"
                                                      stroke-width="2"
                                                      d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>

                                            {{ $everyNError }}
                                        </p>
                                    @endif

                                </div>

                            @elseif($mode === 'all')
                                <div class="rounded-xl bg-slate-50 border border-slate-200/80 p-4 text-sm text-slate-700 flex items-center gap-3">

                                    <div class="h-8 w-8 rounded-lg bg-indigo-100 text-indigo-600 flex items-center justify-center shrink-0">
                                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round"
                                                  stroke-linejoin="round"
                                                  stroke-width="2"
                                                  d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4" />
                                        </svg>
                                    </div>

                                    <div>
                                        <p class="font-bold text-slate-900">
                                            {{ __('tools.split_pdf.zip_package_notice') }}
                                        </p>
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

                        <span x-show="!isConverting" x-text="getSubmitSummaryText()">
                            {{ $submitSummaryText ?: __('tools.split_pdf.action') }}
                        </span>

                        <span x-show="isConverting"
                              class="flex items-center gap-2"
                              style="display: none;">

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
