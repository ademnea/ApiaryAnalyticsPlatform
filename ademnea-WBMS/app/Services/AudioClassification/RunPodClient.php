<?php

namespace App\Services\AudioClassification;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * The three RunPod Serverless calls the classifier needs: submit a job,
 * read its status and output, cancel it.
 *
 * Every call has a connect and a total timeout. A network call without one
 * can wait forever on a dead connection, which is what froze the SQS
 * ingest worker in November.
 */
class RunPodClient
{
    /** Job states after which RunPod will not change the job again. */
    public const FINISHED_STATES = ['COMPLETED', 'FAILED', 'CANCELLED', 'TIMED_OUT'];

    /** Returned by status() when RunPod no longer knows the job (results expire about 30 minutes after it ends). */
    public const NOT_FOUND = 'NOT_FOUND';

    /**
     * Starts one asynchronous job.
     *
     * @param  array<int, array{id: string, audio_url: string}>  $items
     * @return string the RunPod job id
     *
     * @throws ConnectionException|RequestException
     */
    public function submit(array $items): string
    {
        $response = $this->request()->post('run', ['input' => ['items' => $items]])->throw();
        $jobId = $response->json('id');

        if (! is_string($jobId) || $jobId === '') {
            throw new \UnexpectedValueException('RunPod accepted the batch but returned no job id: '.$response->body());
        }

        return $jobId;
    }

    /**
     * The job's state (IN_QUEUE, IN_PROGRESS, COMPLETED, FAILED, CANCELLED,
     * TIMED_OUT, or NOT_FOUND) with its output and timings when RunPod sends them.
     *
     * @return array{status: string, output: mixed, error: mixed, executionTime: ?int, delayTime: ?int}
     *
     * @throws ConnectionException|RequestException
     */
    public function status(string $jobId): array
    {
        $response = $this->request()->get('status/'.rawurlencode($jobId));

        if ($response->status() === 404) {
            return ['status' => self::NOT_FOUND, 'output' => null, 'error' => null, 'executionTime' => null, 'delayTime' => null];
        }

        $response->throw();

        return [
            'status' => (string) $response->json('status', 'UNKNOWN'),
            'output' => $response->json('output'),
            'error' => $response->json('error'),
            'executionTime' => $response->json('executionTime'),
            'delayTime' => $response->json('delayTime'),
        ];
    }

    /** Best effort: a job that has already ended cannot be cancelled, and that is fine. */
    public function cancel(string $jobId): void
    {
        try {
            $this->request()->post('cancel/'.rawurlencode($jobId));
        } catch (ConnectionException) {
            // Nothing to do; the job is treated as failed either way.
        }
    }

    private function request(): PendingRequest
    {
        $config = config('services.audio_classifier');

        return Http::baseUrl(rtrim((string) $config['base_url'], '/').'/'.$config['endpoint_id'].'/')
            ->withToken((string) $config['api_key'])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(max(5, (int) $config['http_timeout']));
    }
}
