{{-- Sound analysis under one clip in the audio gallery. $analysis: a HiveAudioAnalysis, or null if the clip was never sent. --}}
@include('admin.sound-analysis._styles')
<div class="audio-analysis">
    @if($analysis === null)
        <div class="text-muted"><i class="bi bi-dash-circle me-1" aria-hidden="true"></i>Not analysed</div>
    @elseif($analysis->isPending())
        <div class="text-muted"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Analysing…</div>
    @elseif($analysis->isFailed())
        <div class="text-danger" title="{{ $analysis->error }}">
            <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Analysis failed
            <span class="text-muted">after {{ $analysis->attempts }} {{ Str::plural('try', $analysis->attempts) }}</span>
        </div>
    @else
        <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
            @include('admin.sound-analysis._badge', ['analysis' => $analysis])
            <span class="sound-beta" title="The sound classifier is still being tested. Results depend on recording quality.">Beta</span>
        </div>
        @include('admin.sound-analysis._bars', ['percentages' => $analysis->percentages()])
    @endif
</div>
