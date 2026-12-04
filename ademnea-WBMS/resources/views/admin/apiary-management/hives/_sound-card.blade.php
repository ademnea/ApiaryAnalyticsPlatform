{{--
    Hive Sounds: what the sound classifier heard in this hive's recordings
    over the last 7 days. $soundSummary comes from
    HiveAudioClassificationService::hiveSummary().
--}}
@php
    use App\Enums\HiveSoundClass;

    $analyses = $soundSummary['analyses'];
    $latest = $analyses->first();
    $columns = [HiveSoundClass::ActiveColony, HiveSoundClass::Swarming, HiveSoundClass::InactiveHive];
@endphp
@include('admin.sound-analysis._styles')

<div class="card mb-3" id="hive-sounds">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-soundwave me-1" aria-hidden="true"></i>Hive Sounds
            <span class="sound-beta ms-1" title="The sound classifier is still being tested. Results depend on recording quality.">Beta</span>
        </span>
        @canany(['view-monitoring-dashboard', 'view-hive-data'])
            <a href="{{ route('admin.monitoring.audio', ['hive_id' => $hive->id]) }}" style="font-size:0.72rem;font-weight:400;">All recordings</a>
        @endcanany
    </div>

    @if($analyses->isEmpty())
        <div class="card-body text-center text-muted py-3" style="font-size:0.82rem;">
            No analysed recordings in the last 7 days.
        </div>
    @else
        <div class="card-body">
            <div class="row g-3">
                <div class="col-sm-5">
                    <div class="text-muted" style="font-size:0.72rem;">Latest recording</div>
                    <div class="my-1">@include('admin.sound-analysis._badge', ['analysis' => $latest])</div>
                    <div class="text-muted" style="font-size:0.72rem;">
                        <time datetime="{{ $latest->audio->recorded_at->toIso8601String() }}" title="{{ $latest->audio->recorded_at->format('Y-m-d H:i T') }}">{{ $latest->audio->recorded_at->diffForHumans() }}</time>
                        @if($latest->audio->device)
                            <span aria-hidden="true">&middot;</span> {{ $latest->audio->device->device_code }}
                        @endif
                    </div>
                </div>
                <div class="col-sm-7">
                    <div class="text-muted mb-1" style="font-size:0.72rem;">
                        Last 7 days: {{ number_format($analyses->count()) }} {{ Str::plural('recording', $analyses->count()) }},
                        {{ number_format($soundSummary['clips']) }} {{ Str::plural('clip', $soundSummary['clips']) }}
                    </div>
                    @include('admin.sound-analysis._bars', ['percentages' => $soundSummary['shares']])
                </div>
            </div>
        </div>

        <div class="card-body p-0 border-top">
            <table class="table mb-0" style="font-size:0.82rem;">
                <thead>
                    <tr>
                        <th>Recorded</th>
                        <th>Result</th>
                        @foreach($columns as $class)
                            <th class="text-end">{{ $class->label() }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($analyses->take(5) as $analysis)
                        @php $percentages = $analysis->percentages(); @endphp
                        <tr>
                            <td title="{{ $analysis->audio->recorded_at->format('Y-m-d H:i T') }}">{{ $analysis->audio->recorded_at->format('d M H:i') }}</td>
                            <td>@include('admin.sound-analysis._badge', ['analysis' => $analysis])</td>
                            @foreach($columns as $class)
                                <td class="text-end" style="font-variant-numeric:tabular-nums;">{{ round($percentages[$class->value] ?? 0) }}%</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="card-footer bg-white text-muted" style="font-size:0.7rem;">
            Percentages are shares of 5-second clips. The classifier is still being tested, and its results depend on recording quality.
        </div>
    @endif
</div>
