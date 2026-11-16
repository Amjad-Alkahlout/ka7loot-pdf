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
