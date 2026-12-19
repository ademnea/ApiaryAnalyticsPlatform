<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'access_token' => env('FCM_ACCESS_TOKEN'),
    ],

    'iot' => [
        // redis = local/VPS queue fed by apigateway.py; sqs = AWS API Gateway + SQS.
        'queue_driver' => env('IOT_QUEUE_DRIVER', 'redis'),
        'queue_name' => env('IOT_QUEUE_NAME', 'ademnea-iot-ingest'),
        'dead_letter_name' => env('IOT_QUEUE_NAME', 'ademnea-iot-ingest').'-dlq',
        'redis_connection' => env('IOT_REDIS_CONNECTION', 'iotredis'),
        'max_delivery_attempts' => (int) env('IOT_MAX_DELIVERY_ATTEMPTS', 5),
        'sqs_queue_url' => env('IOT_SQS_QUEUE_URL'),
        'aws_region' => env('AWS_DEFAULT_REGION', 'eu-north-1'),
        // Read here, not by the AWS SDK from the environment: with the config
        // cached in production, .env values never reach getenv().
        'aws_key' => env('AWS_ACCESS_KEY_ID'),
        'aws_secret' => env('AWS_SECRET_ACCESS_KEY'),
        'verify_ssl' => (bool) env('AWS_VERIFY_SSL', true),
    ],

    // Hive sound classifier on RunPod Serverless (the bee model image).
    // `php artisan hive-audio:classify` runs every five minutes: it collects
    // finished batches, then submits the next batch only when one is due.
    'audio_classifier' => [
        'enabled' => (bool) env('AUDIO_CLASSIFIER_ENABLED', false),
        'base_url' => env('AUDIO_CLASSIFIER_BASE_URL', 'https://api.runpod.ai/v2'),
        'endpoint_id' => env('AUDIO_CLASSIFIER_ENDPOINT_ID'),
        'api_key' => env('AUDIO_CLASSIFIER_API_KEY'),

        // Only recordings captured at or after this moment are ever sent;
        // older ones in S3 are never processed. Read in APP_TIMEZONE unless it
        // carries an offset, e.g. "2026-12-05 00:00" or "2026-12-04T21:00:00Z".
        // Nothing is sent while it is empty.
        'process_since' => env('AUDIO_CLASSIFIER_PROCESS_SINCE'),

        // Cost controls. A batch goes out when at least min_batch recordings
        // are waiting, or the oldest has waited max_wait_minutes. Each batch
        // is one RunPod job: one worker start and one model load.
        'batch_size' => (int) env('AUDIO_CLASSIFIER_BATCH_SIZE', 50),
        'min_batch' => (int) env('AUDIO_CLASSIFIER_MIN_BATCH', 10),
        'max_wait_minutes' => (int) env('AUDIO_CLASSIFIER_MAX_WAIT_MINUTES', 360),

        // A recording whose analysis fails is retried until it has been sent this many times.
        'max_attempts' => (int) env('AUDIO_CLASSIFIER_MAX_ATTEMPTS', 3),
        // A job still queued or running after this long is cancelled and its recordings retried.
        'job_timeout_minutes' => (int) env('AUDIO_CLASSIFIER_JOB_TIMEOUT_MINUTES', 120),
        // Seconds to wait for RunPod's API. A call must never hang the scheduler.
        'http_timeout' => (int) env('AUDIO_CLASSIFIER_HTTP_TIMEOUT', 30),
    ],

    'africastalking' => [
        'api_key' => env('AFRICASTALKING_API_KEY'),
        'username' => env('AFRICASTALKING_USERNAME'),
        'admin_phone_numbers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('AFRICASTALKING_ADMIN_PHONE_NUMBERS', ''))
        ))),
    ],
];
