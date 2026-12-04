<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per hive recording sent to the sound classifier on RunPod.
 *
 * A row is created when its recording is submitted in a batch, so recordings
 * that were never sent (older than AUDIO_CLASSIFIER_PROCESS_SINCE) have none.
 * `result` keeps the classifier's whole output (percentages, per-clip timeline,
 * beta warning) as returned, so the display can grow without a migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hive_audio_analyses', function (Blueprint $table) {
            $table->id();

            $table->foreignId('hive_audio_id')->unique()
                ->constrained('hive_audios', indexName: 'fk_hive_audio_analyses_audio')
                ->cascadeOnDelete();
            $table->foreignId('hive_id')
                ->constrained('hives', indexName: 'fk_hive_audio_analyses_hive')
                ->cascadeOnDelete();

            // submitted → completed | failed. Failed rows are retried until attempts reaches the limit.
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('runpod_job_id', 64)->nullable()->index();

            $table->string('primary_label', 32)->nullable();
            $table->json('result')->nullable();
            $table->string('model_sha256', 16)->nullable();
            $table->string('error', 500)->nullable();

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'attempts']);
            $table->index(['hive_id', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hive_audio_analyses');
    }
};
