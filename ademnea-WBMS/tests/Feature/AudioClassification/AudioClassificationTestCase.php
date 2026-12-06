<?php

namespace Tests\Feature\AudioClassification;

use App\Contracts\MediaUploadStorageContract;
use App\Models\Apiary;
use App\Models\Farmer;
use App\Models\Hive;
use App\Models\HiveAudio;
use App\Models\IotDevice;
use App\Models\IotHardwareTeam;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Shared setup for the hive sound classifier tests: a hive with a device,
 * deterministic media URLs, and a fake RunPod endpoint whose answers each
 * test sets through $jobIds, $statuses and $submitStatus.
 */
abstract class AudioClassificationTestCase extends TestCase
{
    use RefreshDatabase;

    protected Hive $hive;

    protected IotDevice $device;

    /** @var list<string> job ids RunPod hands out, in order */
    protected array $jobIds = ['job-1', 'job-2', 'job-3'];

    /** @var array<string, array<string, mixed>|int> job id => status response body, or 404 */
    protected array $statuses = [];

    protected int $submitStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00:00', 'UTC'));

        config([
            'app.timezone' => 'Africa/Kampala',
            'app.local_timezone' => 'Africa/Kampala',
            'services.audio_classifier' => [
                'enabled' => true,
                'base_url' => 'https://api.runpod.ai/v2',
                'endpoint_id' => 'ep-test',
                'api_key' => 'rp-test-key',
                'process_since' => '2026-12-01 00:00', // Kampala time = 2026-11-30 21:00 UTC
                'batch_size' => 50,
                'min_batch' => 3,
                'max_wait_minutes' => 360,
                'max_attempts' => 3,
                'job_timeout_minutes' => 120,
                'http_timeout' => 30,
            ],
        ]);

        $this->app->bind(MediaUploadStorageContract::class, fn () => new class implements MediaUploadStorageContract
        {
            public function generateUploadUrl(string $objectKey, string $contentType): string
            {
                return 'https://uploads.test/'.$objectKey;
            }

            public function objectExists(string $objectKey): bool
            {
                return true;
            }

            public function publicUrl(string $objectKey): string
            {
                return 'https://media.test/'.$objectKey;
            }
        });

        $apiary = Apiary::factory()->create(['farmer_id' => Farmer::factory()->create()->id]);
        $this->hive = Hive::factory()->create(['apiary_id' => $apiary->id]);
        $this->device = IotDevice::factory()->create([
            'hive_id' => $this->hive->id,
            'hardware_team_id' => IotHardwareTeam::factory(),
            'status' => 'deployed',
        ]);

        $this->fakeRunPod();
    }

    protected function fakeRunPod(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/ep-test/run')) {
                return $this->submitStatus === 200
                    ? Http::response(['id' => array_shift($this->jobIds), 'status' => 'IN_QUEUE'])
                    : Http::response(['error' => 'endpoint unavailable'], $this->submitStatus);
            }

            if (preg_match('#/ep-test/status/(.+)$#', $path, $match)) {
                $state = $this->statuses[$match[1]] ?? ['status' => 'IN_QUEUE'];

                return $state === 404
                    ? Http::response(['error' => 'request does not exist'], 404)
                    : Http::response(['id' => $match[1]] + $state);
            }

            if (preg_match('#/ep-test/cancel/(.+)$#', $path, $match)) {
                return Http::response(['id' => $match[1], 'status' => 'CANCELLED']);
            }

            return Http::response(['error' => 'unexpected request'], 500);
        });
    }

    protected function recording(string $recordedAtUtc, ?Hive $hive = null): HiveAudio
    {
        $at = CarbonImmutable::parse($recordedAtUtc, 'UTC');

        return HiveAudio::create([
            'hive_id' => ($hive ?? $this->hive)->id,
            'device_id' => $this->device->id,
            'file_path' => 'iot-media/AEU-UG-005/'.$at->format('Y-m-d\TH-i-s').'Z.wav',
            'file_size_bytes' => 320044,
            'recorded_at' => $at,
            'created_at' => now(),
        ]);
    }

    /** @param  array<string, float>  $percentages */
    protected function classifierResult(array $percentages, int $clips = 2): array
    {
        $percentages += ['active_colony' => 0.0, 'inactive_hive' => 0.0, 'swarming' => 0.0, 'quacking_queen_bee' => 0.0];

        return [
            'duration_seconds' => 10.0,
            'clips' => $clips,
            'percentages' => $percentages,
            'timeline' => collect(range(1, $clips))->map(fn (int $clip) => [
                'clip' => $clip,
                'start_seconds' => ($clip - 1) * 5,
                'end_seconds' => $clip * 5,
                'predictions' => array_map(fn ($pct) => $pct > 0, $percentages),
            ])->all(),
            'beta_warning' => 'quacking_queen_bee: Beta - may have false positives',
            'excluded_from_display' => ['pests', 'queenbee_absent'],
        ];
    }

    /** @return list<array{id: string, audio_url: string}> items of every batch sent, in order */
    protected function sentBatches(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/run'))
            ->map(fn (array $pair) => $pair[0]->data()['input']['items'])
            ->values()
            ->all();
    }
}
