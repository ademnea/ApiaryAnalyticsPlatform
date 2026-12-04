<?php

namespace Tests\Feature\AudioClassification;

use App\Models\HiveAudioAnalysis;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

/**
 * `hive-audio:classify`: batching, the process-since cutoff, collecting
 * results, retries and timeouts, against a fake RunPod endpoint.
 */
class ClassifyHiveAudioCommandTest extends AudioClassificationTestCase
{
    // ---- Configuration -----------------------------------------------------------

    #[Test]
    public function nothing_is_sent_until_every_setting_is_in_place(): void
    {
        config(['services.audio_classifier.enabled' => false, 'services.audio_classifier.process_since' => null]);
        $this->recording('2026-12-03 10:00:00');

        $this->artisan('hive-audio:classify', ['--force' => true])
            ->expectsOutputToContain('AUDIO_CLASSIFIER_ENABLED, AUDIO_CLASSIFIER_PROCESS_SINCE')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertDatabaseCount('hive_audio_analyses', 0);
    }

    #[Test]
    public function the_scheduler_runs_the_command_every_five_minutes(): void
    {
        $this->app->make(ConsoleKernel::class)->all(); // loads routes/console.php, where the schedule lives

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'hive-audio:classify'));

        $this->assertNotNull($event, 'hive-audio:classify is not scheduled');
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    // ---- What gets sent ------------------------------------------------------------

    #[Test]
    public function recordings_captured_before_the_cutoff_are_never_sent(): void
    {
        $before = $this->recording('2026-11-30 20:59:59'); // 23:59:59 Kampala, one second before the cutoff
        $atCutoff = $this->recording('2026-11-30 21:00:00');
        $recent = $this->recording('2026-12-03 10:00:00');

        $this->artisan('hive-audio:classify', ['--force' => true])->assertSuccessful();

        $this->assertSame([(string) $atCutoff->id, (string) $recent->id], array_column($this->sentBatches()[0], 'id'));
        $this->assertDatabaseMissing('hive_audio_analyses', ['hive_audio_id' => $before->id]);
    }

    #[Test]
    public function a_batch_waits_until_enough_recordings_are_waiting(): void
    {
        $this->recording('2026-12-04 08:40:00');
        $this->recording('2026-12-04 08:45:00');

        $this->artisan('hive-audio:classify')->expectsOutputToContain('No batch due.')->assertSuccessful();
        Http::assertNothingSent();

        $this->recording('2026-12-04 08:50:00');

        $this->artisan('hive-audio:classify')->expectsOutputToContain('Sent 3 of 3 waiting recordings as RunPod job job-1.');
        $this->assertCount(3, $this->sentBatches()[0]);
    }

    #[Test]
    public function a_small_batch_goes_out_once_the_oldest_recording_has_waited_long_enough(): void
    {
        $this->recording('2026-12-04 03:01:00'); // 5 h 59 min old

        $this->artisan('hive-audio:classify')->expectsOutputToContain('No batch due.');

        $this->travel(1)->minutes();
        $this->artisan('hive-audio:classify')->expectsOutputToContain('Sent 1 of 1 waiting recordings');
    }

    #[Test]
    public function the_batch_is_capped_and_takes_the_oldest_recordings_first(): void
    {
        config(['services.audio_classifier.batch_size' => 2]);
        $newest = $this->recording('2026-12-04 08:00:00');
        $oldest = $this->recording('2026-12-02 08:00:00');
        $middle = $this->recording('2026-12-03 08:00:00');

        $this->artisan('hive-audio:classify')->expectsOutputToContain('Sent 2 of 3 waiting recordings');

        $this->assertSame([(string) $oldest->id, (string) $middle->id], array_column($this->sentBatches()[0], 'id'));
        $this->assertDatabaseMissing('hive_audio_analyses', ['hive_audio_id' => $newest->id]);
    }

    #[Test]
    public function a_submitted_batch_carries_presigned_urls_and_is_recorded(): void
    {
        $audio = $this->recording('2026-12-03 10:00:00');

        $this->artisan('hive-audio:classify', ['--force' => true])->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.runpod.ai/v2/ep-test/run'
            && $request->hasHeader('Authorization', 'Bearer rp-test-key')
            && $request->data()['input']['items'] === [['id' => (string) $audio->id, 'audio_url' => 'https://media.test/'.$audio->file_path]]);

        $this->assertDatabaseHas('hive_audio_analyses', [
            'hive_audio_id' => $audio->id,
            'hive_id' => $this->hive->id,
            'status' => HiveAudioAnalysis::STATUS_SUBMITTED,
            'runpod_job_id' => 'job-1',
            'attempts' => 1,
        ]);
    }

    #[Test]
    public function a_recording_already_with_runpod_is_not_sent_again(): void
    {
        $this->recording('2026-12-03 10:00:00');

        $this->artisan('hive-audio:classify', ['--force' => true]);
        $this->artisan('hive-audio:classify', ['--force' => true])->expectsOutputToContain('No batch due.');

        $this->assertCount(1, $this->sentBatches());
    }

    #[Test]
    public function when_runpod_refuses_a_batch_nothing_is_recorded(): void
    {
        $this->submitStatus = 503;
        $this->recording('2026-12-03 10:00:00');

        $this->artisan('hive-audio:classify', ['--force' => true])
            ->expectsOutputToContain('RunPod did not accept the batch')
            ->assertFailed();

        $this->assertDatabaseCount('hive_audio_analyses', 0);
    }

    // ---- Collecting results --------------------------------------------------------

    #[Test]
    public function finished_results_are_stored_per_recording(): void
    {
        $healthy = $this->recording('2026-12-03 10:00:00');
        $unreadable = $this->recording('2026-12-03 11:00:00');
        $missing = $this->recording('2026-12-03 12:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);

        $this->statuses['job-1'] = [
            'status' => 'COMPLETED',
            'executionTime' => 7300,
            'delayTime' => 1200,
            'output' => [
                'results' => [
                    ['id' => (string) $healthy->id, 'status' => 'ok', 'result' => $this->classifierResult(['active_colony' => 100.0])],
                    ['id' => (string) $unreadable->id, 'status' => 'error', 'error' => 'Could not process audio (NoBackendError)'],
                ],
                'model_sha256' => '6df9b9ee9bc3',
            ],
        ];

        $this->artisan('hive-audio:classify', ['--collect-only' => true])
            ->expectsOutputToContain('Collected: 1 completed, 2 failed, 0 still with RunPod.')
            ->assertSuccessful();

        $done = HiveAudioAnalysis::where('hive_audio_id', $healthy->id)->sole();
        $this->assertSame(HiveAudioAnalysis::STATUS_COMPLETED, $done->status);
        $this->assertSame('active_colony', $done->primary_label);
        $this->assertSame('6df9b9ee9bc3', $done->model_sha256);
        $this->assertSame(100.0, $done->percentages()['active_colony']);
        $this->assertCount(2, $done->timeline());
        $this->assertNotNull($done->completed_at);

        $this->assertDatabaseHas('hive_audio_analyses', ['hive_audio_id' => $unreadable->id, 'status' => 'failed', 'error' => 'Could not process audio (NoBackendError)']);
        $this->assertDatabaseHas('hive_audio_analyses', ['hive_audio_id' => $missing->id, 'status' => 'failed', 'error' => 'No result was returned for this recording']);
    }

    #[Test]
    public function the_primary_label_is_the_most_flagged_class_and_a_tie_goes_to_the_more_urgent_one(): void
    {
        $mostlyActive = $this->recording('2026-12-03 10:00:00');
        $tie = $this->recording('2026-12-03 11:00:00');
        $silent = $this->recording('2026-12-03 12:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);

        $this->statuses['job-1'] = ['status' => 'COMPLETED', 'output' => ['results' => [
            ['id' => (string) $mostlyActive->id, 'status' => 'ok', 'result' => $this->classifierResult(['active_colony' => 66.67, 'swarming' => 33.33], clips: 3)],
            ['id' => (string) $tie->id, 'status' => 'ok', 'result' => $this->classifierResult(['active_colony' => 50.0, 'swarming' => 50.0])],
            ['id' => (string) $silent->id, 'status' => 'ok', 'result' => $this->classifierResult([])],
        ]]];

        $this->artisan('hive-audio:classify', ['--collect-only' => true]);

        $this->assertSame('active_colony', HiveAudioAnalysis::where('hive_audio_id', $mostlyActive->id)->value('primary_label'));
        $this->assertSame('swarming', HiveAudioAnalysis::where('hive_audio_id', $tie->id)->value('primary_label'));
        $this->assertNull(HiveAudioAnalysis::where('hive_audio_id', $silent->id)->value('primary_label'));
    }

    #[Test]
    public function a_job_still_in_progress_is_left_alone(): void
    {
        $this->recording('2026-12-03 10:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);
        $this->statuses['job-1'] = ['status' => 'IN_PROGRESS'];

        $this->artisan('hive-audio:classify', ['--collect-only' => true])
            ->expectsOutputToContain('Collected: 0 completed, 0 failed, 1 still with RunPod.');

        $this->assertDatabaseHas('hive_audio_analyses', ['status' => 'submitted', 'runpod_job_id' => 'job-1']);
    }

    #[Test]
    public function a_job_runpod_failed_or_forgot_marks_its_recordings_failed(): void
    {
        $first = $this->recording('2026-12-03 10:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);
        $second = $this->recording('2026-12-03 11:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);

        $this->statuses['job-1'] = ['status' => 'FAILED', 'error' => 'handler crashed'];
        $this->statuses['job-2'] = 404;

        $this->artisan('hive-audio:classify', ['--collect-only' => true])
            ->expectsOutputToContain('Collected: 0 completed, 2 failed');

        $this->assertStringContainsString('RunPod job FAILED. handler crashed', HiveAudioAnalysis::where('hive_audio_id', $first->id)->value('error'));
        $this->assertStringContainsString('no longer has this job', HiveAudioAnalysis::where('hive_audio_id', $second->id)->value('error'));
    }

    #[Test]
    public function a_job_stuck_past_the_timeout_is_cancelled(): void
    {
        $this->recording('2026-12-03 10:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);

        $this->travel(121)->minutes();
        $this->artisan('hive-audio:classify', ['--collect-only' => true])->expectsOutputToContain('1 failed');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.runpod.ai/v2/ep-test/cancel/job-1');
        $this->assertStringContainsString('still IN_QUEUE after 120 minutes', HiveAudioAnalysis::value('error'));
    }

    #[Test]
    public function a_failed_recording_is_retried_until_its_attempts_run_out(): void
    {
        config(['services.audio_classifier.max_attempts' => 2]);
        $audio = $this->recording('2026-12-03 10:00:00');
        $failItem = fn (string $job) => ['status' => 'COMPLETED', 'output' => ['results' => [
            ['id' => (string) $audio->id, 'status' => 'error', 'error' => '403 Client Error: Forbidden'],
        ]]];

        $this->artisan('hive-audio:classify', ['--force' => true]);
        $this->statuses['job-1'] = $failItem('job-1');

        // Collects the failure, then sends the recording again in the same run.
        $this->artisan('hive-audio:classify', ['--force' => true])->expectsOutputToContain('as RunPod job job-2');
        $this->assertDatabaseHas('hive_audio_analyses', ['hive_audio_id' => $audio->id, 'status' => 'submitted', 'attempts' => 2]);

        $this->statuses['job-2'] = $failItem('job-2');
        $this->artisan('hive-audio:classify', ['--force' => true])->expectsOutputToContain('No batch due.');

        $this->assertCount(2, $this->sentBatches());
        $this->assertDatabaseHas('hive_audio_analyses', ['hive_audio_id' => $audio->id, 'status' => 'failed', 'attempts' => 2]);
    }

    #[Test]
    public function a_rejected_batch_fails_every_recording_in_it(): void
    {
        $this->recording('2026-12-03 10:00:00');
        $this->artisan('hive-audio:classify', ['--force' => true]);
        $this->statuses['job-1'] = ['status' => 'COMPLETED', 'output' => ['error' => 'Item ids must be unique within a batch']];

        $this->artisan('hive-audio:classify', ['--collect-only' => true])->expectsOutputToContain('1 failed');

        $this->assertSame('Classifier rejected the batch: Item ids must be unique within a batch', HiveAudioAnalysis::value('error'));
    }
}
