{{--
    One bar per hive sound class: the share of 5-second clips it was flagged in.
    $percentages: class value => percentage (HiveAudioAnalysis::percentages() or a summary's shares).
--}}
@php use App\Enums\HiveSoundClass; @endphp
@include('admin.sound-analysis._styles')

<dl class="sound-bars">
    @foreach(HiveSoundClass::cases() as $class)
        @continue(! array_key_exists($class->value, $percentages))
        @php $pct = (float) $percentages[$class->value]; @endphp
        <dt>
            {{ $class->label() }}
            @if($class->isBeta())
                <abbr title="The model's author marks this class as beta: it may give false positives">β</abbr>
            @endif
        </dt>
        <dd>
            <div class="progress" role="img" aria-label="{{ $class->label() }}: {{ round($pct) }}% of clips">
                <div class="progress-bar {{ $class->barClass() }}" style="width: {{ min(100, max(0, $pct)) }}%"></div>
            </div>
            <span class="sound-bars__pct">{{ round($pct) }}%</span>
        </dd>
    @endforeach
</dl>
