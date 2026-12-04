<?php

namespace Tests\Feature\AudioClassification;

use App\Enums\HiveSoundClass;
use App\Models\HiveAudio;
use App\Models\HiveAudioAnalysis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\Concerns\InteractsWithApiaryAdminAuth;

/**
 * Sound analysis on the admin audio gallery and the hive page.
 */
class HiveSoundDisplayTest extends AudioClassificationTestCase
{
    use InteractsWithApiaryAdminAuth;

    #[Test]
    public function the_audio_gallery_shows_each_clips_analysis_state(): void
    {
        $this->actingAsAdminWithPermission('view-monitoring-dashboard');

        $this->analysed($this->recording('2026-12-04 08:00:00'), ['swarming' => 50.0, 'active_colony' => 50.0]);
        $this->analysis($this->recording('2026-12-04 07:00:00'), HiveAudioAnalysis::STATUS_SUBMITTED);
        $this->analysis($this->recording('2026-12-04 06:00:00'), HiveAudioAnalysis::STATUS_FAILED, error: '403 Client Error: Forbidden');
        $this->recording('2026-12-04 05:00:00');

        $this->get(route('admin.monitoring.audio'))
            ->assertOk()
            ->assertSeeInOrder(['Swarming', 'Beta', 'Active colony', '50%'], false)
            ->assertSee('Analysing…')
            ->assertSee('Analysis failed')
            ->assertSee('403 Client Error: Forbidden')
            ->assertSee('Not analysed');
    }

    #[Test]
    public function the_photo_gallery_has_no_sound_analysis(): void
    {
        $this->actingAsAdminWithPermission('view-monitoring-dashboard');

        $this->get(route('admin.monitoring.photos'))->assertOk()->assertDontSee('Not analysed');
    }

    #[Test]
    public function the_hive_page_summarises_the_last_seven_days(): void
    {
        $this->actingAsAdminWithPermission('manage-hives');

        $this->analysed($this->recording('2026-12-04 08:00:00'), ['active_colony' => 100.0]);
        $this->analysed($this->recording('2026-12-03 08:00:00'), ['swarming' => 50.0]);
        $this->analysed($this->recording('2026-11-20 08:00:00'), ['inactive_hive' => 100.0]); // older than 7 days

        $response = $this->get(route('admin.hives.show', $this->hive))->assertOk();

        $response->assertSee('Hive Sounds')
            ->assertSeeInOrder(['Last 7 days: 2 recordings', '4 clips'])
            ->assertViewHas('soundSummary', function (array $summary) {
                return $summary['analyses']->count() === 2
                    && $summary['analyses']->first()->primary_label === 'active_colony'
                    && $summary['shares']['active_colony'] === 50.0
                    && $summary['shares']['swarming'] === 25.0
                    && $summary['shares']['inactive_hive'] === 0.0;
            });
    }

    #[Test]
    public function the_hive_page_says_so_when_nothing_was_analysed(): void
    {
        $this->actingAsAdminWithPermission('manage-hives');

        $this->get(route('admin.hives.show', $this->hive))
            ->assertOk()
            ->assertSee('No analysed recordings in the last 7 days.');
    }

    /** @param  array<string, float>  $percentages */
    private function analysed(HiveAudio $audio, array $percentages): HiveAudioAnalysis
    {
        $result = $this->classifierResult($percentages);

        return $this->analysis($audio, HiveAudioAnalysis::STATUS_COMPLETED, result: $result);
    }

    private function analysis(HiveAudio $audio, string $status, ?array $result = null, ?string $error = null): HiveAudioAnalysis
    {
        return HiveAudioAnalysis::create([
            'hive_audio_id' => $audio->id,
            'hive_id' => $audio->hive_id,
            'status' => $status,
            'attempts' => 1,
            'runpod_job_id' => 'job-x',
            'primary_label' => $result ? HiveSoundClass::primaryFrom($result['percentages'])?->value : null,
            'result' => $result,
            'model_sha256' => $result ? '6df9b9ee9bc3' : null,
            'error' => $error,
            'submitted_at' => now(),
            'completed_at' => $status === HiveAudioAnalysis::STATUS_COMPLETED ? now() : null,
        ]);
    }
}
