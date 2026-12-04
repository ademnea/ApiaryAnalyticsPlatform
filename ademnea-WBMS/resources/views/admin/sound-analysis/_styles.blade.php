{{-- Shared styles for hive sound analysis (audio gallery and hive page). --}}
@once
    @push('styles')
        <style>
            .audio-analysis { margin-top: 0.6rem; padding-top: 0.5rem; border-top: 1px solid var(--clr-border); font-size: 0.75rem; }
            .sound-bars { display: grid; grid-template-columns: auto 1fr; column-gap: 0.6rem; row-gap: 0.2rem; align-items: center; margin: 0; font-size: 0.75rem; }
            .sound-bars dt { color: var(--clr-muted); font-weight: 400; white-space: nowrap; }
            .sound-bars dd { margin: 0; display: flex; align-items: center; gap: 0.4rem; }
            .sound-bars .progress { flex: 1; height: 6px; border-radius: 3px; }
            .sound-bars__pct { width: 2.4rem; text-align: right; font-variant-numeric: tabular-nums; }
            .sound-beta { font-size: 0.62rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--clr-muted); border: 1px solid var(--clr-border); border-radius: 999px; padding: 0.05rem 0.45rem; cursor: help; }
        </style>
    @endpush
@endonce
