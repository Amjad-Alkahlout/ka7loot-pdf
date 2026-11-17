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
            @include('livewire.tools.partials.api-uploader.thumbnail-cell')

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

                        <template x-if="item.state === 'queued'">
                            <div class="flex items-center gap-1.5 text-xs text-amber-600 font-medium">
                                <svg class="h-3.5 w-3.5 animate-pulse" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                <span>{{ __('ui.queued') }}</span>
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
