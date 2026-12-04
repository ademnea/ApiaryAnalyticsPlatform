# Hive Sound Classification

Hive recordings are classified by the bee audio model running on RunPod
Serverless. SmartHive sends recordings in batches, stores the results in
`hive_audio_analyses`, and shows them on the audio gallery, the hive page and
the farmer API. The model is still being tested, so every screen marks its
results as beta.

## Flow

1. A device uploads a WAV to S3 and confirms it; a `hive_audios` row is created
   (unchanged).
2. Every five minutes the scheduler runs `php artisan hive-audio:classify`.
3. The command first **collects**: for each RunPod job still marked
   `submitted`, it reads `/status/{job_id}` and stores each recording's result,
   or marks it failed.
4. It then **submits** a batch if one is due: it takes up to
   `AUDIO_CLASSIFIER_BATCH_SIZE` waiting recordings, oldest first, creates a
   6-hour presigned URL for each, and posts them as one job to `/run`.

A recording is waiting when it was captured at or after
`AUDIO_CLASSIFIER_PROCESS_SINCE` and either was never sent or failed with
attempts left. The model never lists the bucket; it only downloads the URLs it
is given, so recordings captured before the cutoff are never processed.

## Cost controls

RunPod bills worker time, and every job pays for one worker start and one
model load. A batch shares that cost across all its recordings: 30 real
recordings took 7.3 s in one cold job on a laptop CPU, about 0.24 s each.

| Setting | Default | Effect |
| --- | --- | --- |
| `AUDIO_CLASSIFIER_MIN_BATCH` | 10 | Wait until this many recordings are waiting |
| `AUDIO_CLASSIFIER_MAX_WAIT_MINUTES` | 360 | ...unless the oldest has waited this long |
| `AUDIO_CLASSIFIER_BATCH_SIZE` | 50 | Recordings per job (the model accepts up to 100) |
| `AUDIO_CLASSIFIER_MAX_ATTEMPTS` | 3 | Times a recording is sent before it is left as failed |
| `AUDIO_CLASSIFIER_JOB_TIMEOUT_MINUTES` | 120 | A job still queued or running after this is cancelled and retried |

With two devices recording hourly, the defaults send about one job every five
hours. `php artisan hive-audio:classify --force` sends whatever is waiting now.

## Data

`hive_audio_analyses`: one row per recording sent.

| Column | Meaning |
| --- | --- |
| `hive_audio_id` | The recording (unique) |
| `hive_id` | Copied from the recording for per-hive queries |
| `status` | `submitted`, `completed` or `failed` |
| `attempts` | Times the recording has been sent |
| `runpod_job_id` | The batch job it was last sent in |
| `primary_label` | The class flagged in the largest share of clips; null when none was |
| `result` | The model's output as returned: `percentages`, `timeline`, `clips`, `beta_warning` |
| `model_sha256` | First 12 hex digits of the model file's SHA-256, as reported by the model |
| `error` | Why the last attempt failed |

## Configuration

```dotenv
AUDIO_CLASSIFIER_ENABLED=true
AUDIO_CLASSIFIER_ENDPOINT_ID=<RunPod endpoint id>
AUDIO_CLASSIFIER_API_KEY=<RunPod API key>
AUDIO_CLASSIFIER_PROCESS_SINCE="2026-12-05 00:00"
```

The RunPod endpoint needs `AUDIO_ALLOWED_HOSTS` set to the bucket's host,
for example `ademnea-iot-media-mj.s3.eu-north-1.amazonaws.com`, and an image
with batch support (`honeybee-hive-audio-classifier:v3` or later).

The scheduler needs the usual cron entry running `php artisan schedule:run`
every minute. Run `php artisan schedule:list` to confirm `hive-audio:classify`
is listed.

## Known limitation

The sensors record 16 kHz audio; the model was trained on 22.05 kHz. A test on
30 real recordings (24 Nov 2026) gave unstable labels. Treat results as a beta
indicator until the hardware recording quality is improved and the results
have been checked against what beekeepers see in the hives.
