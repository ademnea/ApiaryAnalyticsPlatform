<?php

namespace App\Models;

use App\Enums\HiveSoundClass;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The sound classifier's verdict on one hive recording.
 *
 * `result` is the classifier's output as returned (see the bee model's
 * API_CONTRACT.md): duration_seconds, clips, percentages (class => % of
 * 5-second clips flagged), timeline (per-clip flags) and beta_warning.
 */
class HiveAudioAnalysis extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'hive_audio_id', 'hive_id', 'status', 'attempts', 'runpod_job_id',
        'primary_label', 'result', 'model_sha256', 'error', 'submitted_at', 'completed_at',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'result' => 'array',
        'submitted_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function audio(): BelongsTo
    {
        return $this->belongsTo(HiveAudio::class, 'hive_audio_id');
    }

    public function hive(): BelongsTo
    {
        return $this->belongsTo(Hive::class);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    public function primaryClass(): ?HiveSoundClass
    {
        return HiveSoundClass::tryFrom((string) $this->primary_label);
    }

    /**
     * Share of clips flagged per class, in display order. Classes the
     * classifier did not report are left out.
     *
     * @return array<string, float>
     */
    public function percentages(): array
    {
        $reported = $this->result['percentages'] ?? [];

        return collect(HiveSoundClass::cases())
            ->filter(fn (HiveSoundClass $class) => isset($reported[$class->value]))
            ->mapWithKeys(fn (HiveSoundClass $class) => [$class->value => (float) $reported[$class->value]])
            ->all();
    }

    /** @return array<int, array{clip: int, start_seconds: float, end_seconds: float, predictions: array<string, bool>}> */
    public function timeline(): array
    {
        return $this->result['timeline'] ?? [];
    }

    /** The shape the farmer API returns. Internal fields (job id, attempts) stay out. */
    public function toApiArray(): array
    {
        $class = $this->primaryClass();

        return [
            'status' => $this->status,
            'primary_label' => $class?->value,
            'primary_label_name' => $class?->label() ?? ($this->isCompleted() ? 'No clear pattern' : null),
            'percentages' => $this->isCompleted() ? $this->percentages() : null,
            'clips' => $this->result['clips'] ?? null,
            'timeline' => $this->isCompleted() ? $this->timeline() : null,
            'beta_warning' => $this->result['beta_warning'] ?? null,
            'model_sha256' => $this->model_sha256,
            'analysed_at' => $this->completed_at?->setTimezone(config('app.local_timezone'))->toIso8601String(),
        ];
    }
}
