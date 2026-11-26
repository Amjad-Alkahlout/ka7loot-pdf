<!-- Shared Image / Page Preview Lightbox Modal -->
<div x-show="activePreview !== null"
     x-cloak
     role="dialog"
     aria-modal="true"
     aria-labelledby="api-preview-modal-title"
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
                <h4 id="api-preview-modal-title" class="truncate font-bold text-slate-900 text-sm sm:text-base" x-text="activeFileName"></h4>
                <span x-show="activeFileSize" class="text-xs font-semibold text-slate-500 bg-slate-200/80 rounded-md px-2 py-0.5 shrink-0" x-text="activeFileSize"></span>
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
