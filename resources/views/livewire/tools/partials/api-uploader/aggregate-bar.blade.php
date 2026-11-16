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
