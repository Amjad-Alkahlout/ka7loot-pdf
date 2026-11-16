@if($compact ?? false)
    <!-- COMPACT ADD MORE BAR -->
    <div class="rounded-2xl border border-dashed border-slate-300 bg-slate-50/50 p-4 text-center hover:border-slate-400 transition cursor-pointer"
         @dragover.prevent="isDragging = true"
         @dragleave.prevent="isDragging = false"
         @drop="drop($event)"
         @click="$refs.addMoreInput.click()">
        
        <input type="file"
               x-ref="addMoreInput"
               @change="pick($event.target.files); $event.target.value = ''"
               accept="{{ $accept ?? '.heic,.heif' }}"
               multiple
               class="hidden" />

        <div class="flex items-center justify-center gap-2 text-sm font-semibold text-indigo-600">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
            </svg>
            <span>{{ __('ui.add_more_files') }}</span>
        </div>
    </div>
@else
    <!-- EMPTY STATE: Large Initial Dropzone -->
    <div x-show="items.length === 0"
         @dragover.prevent="isDragging = true"
         @dragleave.prevent="isDragging = false"
         @drop="drop($event)"
         :class="{ 'border-indigo-500 bg-indigo-50/40 ring-4 ring-indigo-500/10': isDragging }"
         class="relative rounded-3xl border-2 border-dashed border-slate-300 bg-slate-50/50 p-8 sm:p-12 text-center hover:border-slate-400 hover:bg-slate-50 transition cursor-pointer">
        
        <input type="file"
               x-ref="initialFileInput"
               @change="pick($event.target.files); $event.target.value = ''"
               accept="{{ $accept ?? '.heic,.heif' }}"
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
@endif
