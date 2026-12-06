<?php

namespace Tests\Feature\Api\Farmer;

use App\Contracts\MediaUploadStorageContract;
use App\Models\Apiary;
use App\Models\Hive;
use App\Models\HiveAudio;
use App\Models\HiveAudioAnalysis;
use App\Models\HivePhoto;
use App\Models\IotDevice;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * UC-FAPI-10 to 12.
 */
class MediaTest extends FarmerApiTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Deterministic URLs, and no network calls to S3 from a test.
        $this->app->bind(MediaUploadStorageContract::class, fn () => new class implements MediaUploadStorageContract {
            public function generateUploadUrl(string $objectKey, string $contentType): string
            {
                return 'https://uploads.test/' . $objectKey;
            }

            public function objectExists(string $objectKey): bool
            {
                return true;
            }

            public function publicUrl(string $objectKey): string
            {
                return 'https://media.test/' . $objectKey;
            }
        });
    }

    private function hiveOwnedBy(int $farmerId): Hive
    {
        $apiary = Apiary::factory()->create(['farmer_id' => $farmerId]);

        return Hive::factory()->create(['apiary_id' => $apiary->id]);
    }

    /**
     * url was previously built from a `path` attribute that does not exist on
     * these models, so every media item came back with url "/storage/".
     */
    public function test_photo_url_is_resolved_from_the_stored_object_key(): void
    {
        [$user, $farmer] = $this->makeFarmer();
        $hive = $this->hiveOwnedBy($farmer->id);
        $device = IotDevice::factory()->create();

        HivePhoto::create([
            'hive_id'     => $hive->id,
            'device_id'   => $device->id,
            'file_path'   => 'media/photo-1.jpg',
            'recorded_at' => now(),
        ]);

        $this->authed($user)
            ->getJson("/api/v1/farmer/hives/{$hive->id}/photos")
            ->assertOk()
            ->assertJsonPath('data.0.url', 'https://media.test/media/photo-1.jpg');
    }

    /**
     * Audio previously returned a bare list capped at 20 with no meta and
     * ignored per_page, so the client had to special-case it.
     */
    public function test_audio_is_paginated_like_photos_and_videos(): void
    {
        [$user, $farmer] = $this->makeFarmer();
        $hive = $this->hiveOwnedBy($farmer->id);
        $device = IotDevice::factory()->create();

        foreach (range(1, 12) as $n) {
            HiveAudio::create([
                'hive_id'     => $hive->id,
                'device_id'   => $device->id,
                'file_path'   => "media/audio-{$n}.wav",
                'recorded_at' => now(),
            ]);
        }

        $response = $this->authed($user)
            ->getJson("/api/v1/farmer/hives/{$hive->id}/audio?per_page=5")
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['current_page', 'last_page', 'per_page', 'total']]);

        $this->assertCount(5, $response->json('data'));
        $this->assertSame(12, $response->json('meta.total'));
        $this->assertStringStartsWith('https://media.test/', $response->json('data.0.url'));
    }

    public function test_audio_capture_time_is_returned_in_the_configured_local_timezone(): void
    {
        config(['app.local_timezone' => 'Africa/Kampala']);

        [$user, $farmer] = $this->makeFarmer();
        $hive = $this->hiveOwnedBy($farmer->id);
        $device = IotDevice::factory()->create();

        HiveAudio::create([
            'hive_id' => $hive->id,
            'device_id' => $device->id,
            'file_path' => 'media/audio-timezone.wav',
            'recorded_at' => CarbonImmutable::parse('2026-10-22 12:00:00', 'UTC'),
            'created_at' => CarbonImmutable::parse('2026-10-22 15:05:00', 'Africa/Kampala'),
        ]);

        $this->authed($user)
            ->getJson("/api/v1/farmer/hives/{$hive->id}/audio")
            ->assertOk()
            ->assertJsonPath('data.0.recorded_at', '2026-10-22T15:00:00+03:00')
            ->assertJsonPath('data.0.created_at', '2026-10-22T15:05:00+03:00');
    }

    public function test_media_for_another_farmers_hive_is_not_reachable(): void
    {
        [$user] = $this->makeFarmer();
        [, $otherFarmer] = $this->makeFarmer('other@example.com', idOffset: 5);

        $theirHive = $this->hiveOwnedBy($otherFarmer->id);

        $this->authed($user)
            ->getJson("/api/v1/farmer/hives/{$theirHive->id}/photos")
            ->assertStatus(404);
    }

    public function test_audio_carries_its_sound_analysis_without_internal_fields(): void
    {
        config(['app.local_timezone' => 'Africa/Kampala']);

        [$user, $farmer] = $this->makeFarmer();
        $hive = $this->hiveOwnedBy($farmer->id);
        $device = IotDevice::factory()->create();

        $analysed = HiveAudio::create([
            'hive_id' => $hive->id,
            'device_id' => $device->id,
            'file_path' => 'media/analysed.wav',
            'recorded_at' => CarbonImmutable::parse('2026-12-04 08:00:00', 'UTC'),
            'created_at' => CarbonImmutable::parse('2026-12-04 11:00:00', 'Africa/Kampala'),
        ]);
        HiveAudio::create([
            'hive_id' => $hive->id,
            'device_id' => $device->id,
            'file_path' => 'media/not-analysed.wav',
            'recorded_at' => CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'),
            'created_at' => CarbonImmutable::parse('2026-12-04 10:00:00', 'Africa/Kampala'),
        ]);
        HiveAudioAnalysis::create([
            'hive_audio_id' => $analysed->id,
            'hive_id' => $hive->id,
            'status' => HiveAudioAnalysis::STATUS_COMPLETED,
            'attempts' => 1,
            'runpod_job_id' => 'job-secret',
            'primary_label' => 'active_colony',
            'result' => [
                'duration_seconds' => 10.0,
                'clips' => 2,
                'percentages' => ['active_colony' => 100.0, 'inactive_hive' => 0.0, 'swarming' => 0.0, 'quacking_queen_bee' => 0.0],
                'timeline' => [],
                'beta_warning' => 'quacking_queen_bee: Beta - may have false positives',
            ],
            'model_sha256' => '6df9b9ee9bc3',
            'completed_at' => CarbonImmutable::parse('2026-12-04 12:05:00', 'Africa/Kampala'),
        ]);

        $response = $this->authed($user)
            ->getJson("/api/v1/farmer/hives/{$hive->id}/audio")
            ->assertOk()
            ->assertJsonPath('data.0.analysis.status', 'completed')
            ->assertJsonPath('data.0.analysis.primary_label', 'active_colony')
            ->assertJsonPath('data.0.analysis.primary_label_name', 'Active colony')
            ->assertJsonPath('data.0.analysis.percentages.active_colony', 100)
            ->assertJsonPath('data.0.analysis.clips', 2)
            ->assertJsonPath('data.0.analysis.analysed_at', '2026-12-04T12:05:00+03:00')
            ->assertJsonPath('data.1.analysis', null);

        $this->assertArrayNotHasKey('runpod_job_id', $response->json('data.0.analysis'));
        $this->assertStringNotContainsString('job-secret', $response->getContent());
    }
}
