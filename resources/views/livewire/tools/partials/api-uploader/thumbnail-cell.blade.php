<!-- Thumbnail Container -->
<div class="relative w-full aspect-[4/3] rounded-xl overflow-hidden bg-slate-100 border border-slate-200/60 flex items-center justify-center p-1.5">
    <template x-if="previews === 'none'">
        <div class="absolute inset-0 flex flex-col items-center justify-center bg-slate-50 p-2 text-center">
            <svg class="h-10 w-10 text-rose-500 mb-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
            </svg>
            <span class="text-[11px] font-semibold text-slate-700 truncate max-w-full px-1" x-text="item.name"></span>
            <span class="text-[10px] text-slate-400 mt-0.5" x-text="item.size >= 1048576 ? (item.size/1048576).toFixed(1) + ' MB' : (item.size/1024).toFixed(1) + ' KB'"></span>
        </div>
    </template>

    <template x-if="previews !== 'none' && (item.previewUrl || item.thumbUrl)">
        <button type="button"
                @click="openPreview(item.previewUrl || item.thumbUrl, item.name, item.size >= 1048576 ? (item.size/1048576).toFixed(1) + ' MB' : (item.size/1024).toFixed(1) + ' KB')"
                class="relative h-full w-full overflow-hidden rounded-lg group focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 cursor-pointer block"
                title="{{ __('ui.click_to_preview') }}">
            <img :src="item.thumbUrl || item.previewUrl"
                 :alt="item.name"
                 class="h-full w-full object-contain transition-transform duration-200 group-hover:scale-105" />
        </button>
    </template>

    <template x-if="previews !== 'none' && !(item.previewUrl || item.thumbUrl) && ((item.previewStatus || item.thumbStatus) === 'pending') && !thumbnailsIdle">
        <div class="absolute inset-0 flex items-center justify-center bg-slate-200 animate-pulse text-slate-400">
            <svg class="h-8 w-8 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
        </div>
    </template>

    <template x-if="previews !== 'none' && !(item.previewUrl || item.thumbUrl) && (((item.previewStatus || item.thumbStatus) !== 'pending') || thumbnailsIdle)">
        <div class="absolute inset-0 flex flex-col items-center justify-center bg-slate-100 text-slate-400 p-2 text-center">
            <svg class="h-8 w-8 text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
            <span class="text-[11px] font-medium text-slate-600 truncate max-w-full px-1 mt-1" x-text="item.name"></span>
        </div>
    </template>
</div>
