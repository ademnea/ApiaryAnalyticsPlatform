{{-- The condition a completed analysis shows as. $analysis: a completed HiveAudioAnalysis. --}}
@php $primary = $analysis->primaryClass(); @endphp
@if($primary)
    <span class="badge {{ $primary->badgeClass() }}"><i class="bi {{ $primary->icon() }} me-1" aria-hidden="true"></i>{{ $primary->label() }}</span>
@else
    <span class="badge bg-light text-muted border" title="No condition was detected in any clip">No clear pattern</span>
@endif
