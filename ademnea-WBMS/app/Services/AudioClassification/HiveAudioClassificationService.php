<?php

namespace App\Services\AudioClassification;

use App\Contracts\MediaUploadStorageContract;
use App\Enums\HiveSoundClass;
use App\Models\HiveAudio;
use App\Models\HiveAudioAnalysis;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends hive recordings to the sound classifier on RunPod in batches and
 * stores what comes back.
 *
 * Batching is what keeps RunPod cheap: every job pays for one worker start
 * and one model load, so many recordings share them. A batch is only sent
 * when enough recordings are waiting or the oldest has waited long enough.
 *
 * Only recordings captured at or after AUDIO_CLASSIFIER_PROCESS_SINCE are
 * ever sent. The classifier itself never lists the S3 bucket; it only fetches
 * the presigned URLs it is given, so this cutoff is the whole guard.
 */
class HiveAudioClassificationService
{
    /** The classifier accepts at most this many recordings per job. */
    public const MAX_BATCH = 100;

    public function __construct(
        private readonly RunPodClient $runPod,
        private readonly MediaUploadStorageContract $storage,
    ) {}

    /** @return list<string> the settings that keep the classifier from running; empty when it is ready */
    public function missingSettings(): array
    {
        $config = config('services.audio_classifier');

        return array_keys(array_filter([
            'AUDIO_CLASSIFIER_ENABLED' => ! $config['enabled'],
            'AUDIO_CLASSIFIER_ENDPOINT_ID' => blank($config['endpoint_id']),
            'AUDIO_CLASSIFIER_API_KEY' => blank($config['api_key']),
            'AUDIO_CLASSIFIER_PROCESS_SINCE' => $this->processSince() === null,
        ]));
    }

    /** The cutoff in UTC, or null while it is empty or unreadable. */
    public function processSince(): ?CarbonImmutable
    {
        $value = config('services.audio_classifier.process_since');

        if (blank($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, config('app.timezone'))->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    // ---- Collecting -----------------------------------------------------------

    /**
     * Reads the state of every submitted job and stores the results of the
     * finished ones. Jobs RunPod reports as failed, or that have been queued
     * or running too long, mark their recordings failed so they are retried.
     *
     * @return array{completed: int, failed: int, waiting: int}
     */
    public function collect(): array
    {
        $counts = ['completed' => 0, 'failed' => 0, 'waiting' => 0];
        $timeout = max(1, (int) config('services.audio_classifier.job_timeout_minutes'));

        $jobs = HiveAudioAnalysis::query()
            ->where('status', HiveAudioAnalysis::STATUS_SUBMITTED)
            ->whereNotNull('runpod_job_id')
            ->groupBy('runpod_job_id')
            ->selectRaw('runpod_job_id, MIN(submitted_at) as first_submitted_at, COUNT(*) as recordings')
            ->toBase()
            ->get();

        foreach ($jobs as $job) {
            try {
                $state = $this->runPod->status($job->runpod_job_id);
            } catch (ConnectionException|RequestException $e) {
                report($e);
                $counts['waiting'] += (int) $job->recordings;

                continue;
            }

            if ($state['status'] === 'COMPLETED') {
                [$completed, $failed] = $this->storeResults($job->runpod_job_id, $state['output']);
                $counts['completed'] += $completed;
                $counts['failed'] += $failed;

                Log::info('Hive audio batch finished', [
                    'runpod_job_id' => $job->runpod_job_id,
                    'completed' => $completed,
                    'failed' => $failed,
                    'execution_ms' => $state['executionTime'],
                    'queue_delay_ms' => $state['delayTime'],
                ]);
            } elseif (in_array($state['status'], [...RunPodClient::FINISHED_STATES, RunPodClient::NOT_FOUND], true)) {
                $counts['failed'] += $this->failJob($job->runpod_job_id, $this->jobFailureReason($state));
            } elseif (CarbonImmutable::parse($job->first_submitted_at)->lt(now()->subMinutes($timeout))) {
                $this->runPod->cancel($job->runpod_job_id);
                $counts['failed'] += $this->failJob(
                    $job->runpod_job_id,
                    "RunPod job was still {$state['status']} after {$timeout} minutes and was cancelled",
                );
            } else {
                $counts['waiting'] += (int) $job->recordings;
            }
        }

        return $counts;
    }

    /** @return array{0: int, 1: int} completed and failed counts */
    private function storeResults(string $jobId, mixed $output): array
    {
        $rows = HiveAudioAnalysis::query()
            ->where('runpod_job_id', $jobId)
            ->where('status', HiveAudioAnalysis::STATUS_SUBMITTED)
            ->get();

        if (! is_array($output) || ! is_array($output['results'] ?? null)) {
            $reason = is_array($output) && filled($output['error'] ?? null)
                ? 'Classifier rejected the batch: '.$output['error']
                : 'Classifier returned no results';

            return [0, $this->failJob($jobId, $reason)];
        }

        $results = collect($output['results'])
            ->filter(fn ($item) => is_array($item) && isset($item['id']))
            ->keyBy(fn (array $item) => (string) $item['id']);
        $model = isset($output['model_sha256']) ? Str::limit((string) $output['model_sha256'], 16, '') : null;
        $completed = 0;
        $failed = 0;

        DB::transaction(function () use ($rows, $results, $model, &$completed, &$failed) {
            foreach ($rows as $row) {
                $item = $results->get((string) $row->hive_audio_id);
                $result = $item['result'] ?? null;

                if (($item['status'] ?? null) === 'ok' && is_array($result) && is_array($result['percentages'] ?? null)) {
                    $row->fill([
                        'status' => HiveAudioAnalysis::STATUS_COMPLETED,
                        'result' => $result,
                        'primary_label' => HiveSoundClass::primaryFrom($result['percentages'])?->value,
                        'model_sha256' => $model,
                        'error' => null,
                        'completed_at' => now(),
                    ])->save();
                    $completed++;
                } else {
                    $row->fill([
                        'status' => HiveAudioAnalysis::STATUS_FAILED,
                        'error' => Str::limit((string) ($item['error'] ?? 'No result was returned for this recording'), 490),
                    ])->save();
                    $failed++;
                }
            }
        });

        return [$completed, $failed];
    }

    /** Marks every still-submitted recording of a job failed. Returns how many. */
    private function failJob(string $jobId, string $reason): int
    {
        return HiveAudioAnalysis::query()
            ->where('runpod_job_id', $jobId)
            ->where('status', HiveAudioAnalysis::STATUS_SUBMITTED)
            ->update([
                'status' => HiveAudioAnalysis::STATUS_FAILED,
                'error' => Str::limit($reason, 490),
                'updated_at' => now(),
            ]);
    }

    /** @param  array{status: string, error: mixed}  $state */
    private function jobFailureReason(array $state): string
    {
        if ($state['status'] === RunPodClient::NOT_FOUND) {
            return 'RunPod no longer has this job; its results expire about 30 minutes after it ends';
        }

        $detail = is_string($state['error']) ? $state['error'] : json_encode($state['error']);

        return trim("RunPod job {$state['status']}. ".($state['error'] ? $detail : ''));
    }

    // ---- Submitting -----------------------------------------------------------

    /**
     * Sends the next batch if one is due: at least min_batch recordings are
     * waiting, or the oldest has waited max_wait_minutes. $force sends
     * whatever is waiting now.
     *
     * @return array{job_id: string, recordings: int, waiting: int}|null null when nothing was sent
     *
     * @throws ConnectionException|RequestException when RunPod refuses the job; nothing is recorded then
     */
    public function submitIfDue(bool $force = false): ?array
    {
        $since = $this->processSince();

        if ($since === null) {
            return null;
        }

        $config = config('services.audio_classifier');
        $candidates = $this->candidates($since, max(1, (int) $config['max_attempts']));
        $waiting = (clone $candidates)->count();

        if ($waiting === 0) {
            return null;
        }

        $oldest = CarbonImmutable::parse((clone $candidates)->min('recorded_at'), 'UTC');
        $oldestIsDue = $oldest->lte(now()->utc()->subMinutes(max(0, (int) $config['max_wait_minutes'])));

        if (! $force && $waiting < max(1, (int) $config['min_batch']) && ! $oldestIsDue) {
            return null;
        }

        $audios = (clone $candidates)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->limit(min(max(1, (int) $config['batch_size']), self::MAX_BATCH))
            ->get(['id', 'hive_id', 'file_path']);

        $items = $audios
            ->map(fn (HiveAudio $audio) => ['id' => (string) $audio->id, 'audio_url' => $this->storage->publicUrl($audio->file_path)])
            ->values()
            ->all();

        $jobId = $this->runPod->submit($items);
        $this->recordSubmission($audios, $jobId);

        Log::info('Hive audio batch submitted', ['runpod_job_id' => $jobId, 'recordings' => count($items), 'waiting' => $waiting]);

        return ['job_id' => $jobId, 'recordings' => count($items), 'waiting' => $waiting];
    }

    /**
     * Recordings that may be sent: captured at or after the cutoff, and either
     * never sent or failed with attempts left.
     *
     * @return Builder<HiveAudio>
     */
    private function candidates(CarbonImmutable $since, int $maxAttempts): Builder
    {
        return HiveAudio::query()
            ->where('recorded_at', '>=', $since->format('Y-m-d H:i:s'))
            ->where('file_path', '<>', '')
            ->where(function (Builder $query) use ($maxAttempts) {
                $query->whereDoesntHave('analysis')
                    ->orWhereHas('analysis', fn (Builder $analysis) => $analysis
                        ->where('status', HiveAudioAnalysis::STATUS_FAILED)
                        ->where('attempts', '<', $maxAttempts));
            });
    }

    /** @param  Collection<int, HiveAudio>  $audios */
    private function recordSubmission(Collection $audios, string $jobId): void
    {
        DB::transaction(function () use ($audios, $jobId) {
            $existing = HiveAudioAnalysis::whereIn('hive_audio_id', $audios->pluck('id'))->get()->keyBy('hive_audio_id');

            foreach ($audios as $audio) {
                $row = $existing->get($audio->id) ?? new HiveAudioAnalysis(['hive_audio_id' => $audio->id]);
                $row->fill([
                    'hive_id' => $audio->hive_id,
                    'status' => HiveAudioAnalysis::STATUS_SUBMITTED,
                    'runpod_job_id' => $jobId,
                    'primary_label' => null,
                    'result' => null,
                    'error' => null,
                    'submitted_at' => now(),
                    'completed_at' => null,
                ]);
                $row->attempts = (int) $row->attempts + 1;
                $row->save();
            }
        });
    }

    // ---- Reading ----------------------------------------------------------------

    /**
     * A hive's analysed recordings from the last $days days, newest capture
     * first, with each class's share of all their clips. Sorted by capture
     * time, not id: a backlog that arrives after an outage gets newer ids
     * than the recordings captured after it.
     *
     * @return array{analyses: Collection<int, HiveAudioAnalysis>, clips: int, shares: array<string, float>}
     */
    public function hiveSummary(int $hiveId, int $days = 7): array
    {
        $analyses = HiveAudioAnalysis::query()
            ->where('hive_id', $hiveId)
            ->where('status', HiveAudioAnalysis::STATUS_COMPLETED)
            ->whereHas('audio', fn (Builder $audio) => $audio
                ->where('recorded_at', '>=', now()->utc()->subDays($days)->format('Y-m-d H:i:s')))
            ->with(['audio:id,device_id,recorded_at', 'audio.device:id,device_code'])
            ->get()
            ->sortByDesc(fn (HiveAudioAnalysis $analysis) => $analysis->audio->recorded_at->getTimestamp())
            ->values();

        $clips = (int) $analyses->sum(fn (HiveAudioAnalysis $a) => (int) ($a->result['clips'] ?? 0));
        $shares = [];

        foreach (HiveSoundClass::cases() as $class) {
            $flagged = $analyses->sum(fn (HiveAudioAnalysis $a) => ($a->percentages()[$class->value] ?? 0) / 100 * (int) ($a->result['clips'] ?? 0));
            $shares[$class->value] = $clips > 0 ? round($flagged / $clips * 100, 1) : 0.0;
        }

        return ['analyses' => $analyses, 'clips' => $clips, 'shares' => $shares];
    }
}
