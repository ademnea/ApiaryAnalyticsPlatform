<?php

use App\Contracts\IotQueueTransportContract;
use App\Services\Iot\Transport\SqsIotQueueTransport;
use Aws\Credentials\Credentials;
use Aws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SqsIotQueueTransportTest extends TestCase
{
    private const QUEUE_URL = 'https://sqs.eu-north-1.amazonaws.com/123456789012/ademnea-iot-ingest';

    #[Test]
    public function it_uses_the_aws_keys_from_config_when_they_are_not_in_the_environment(): void
    {
        // Production caches its config, so .env values never reach getenv().
        $this->withoutAwsEnvironment(function () {
            config([
                'services.iot.queue_driver' => 'sqs',
                'services.iot.sqs_queue_url' => self::QUEUE_URL,
                'services.iot.aws_key' => 'AKIACONFIGKEY',
                'services.iot.aws_secret' => 'config-secret',
            ]);

            $credentials = $this->credentialsOf(app(IotQueueTransportContract::class));

            $this->assertSame('AKIACONFIGKEY', $credentials->getAccessKeyId());
            $this->assertSame('config-secret', $credentials->getSecretKey());
        });
    }

    #[Test]
    public function it_keeps_the_sdk_lookup_when_no_keys_are_configured(): void
    {
        putenv('AWS_ACCESS_KEY_ID=AKIAENVKEY');
        putenv('AWS_SECRET_ACCESS_KEY=env-secret');

        try {
            $credentials = $this->credentialsOf(new SqsIotQueueTransport(self::QUEUE_URL, 'eu-north-1'));

            $this->assertSame('AKIAENVKEY', $credentials->getAccessKeyId());
        } finally {
            putenv('AWS_ACCESS_KEY_ID');
            putenv('AWS_SECRET_ACCESS_KEY');
        }
    }

    #[Test]
    public function it_gives_up_on_a_dead_connection_instead_of_waiting_forever(): void
    {
        $http = $this->clientOf(new SqsIotQueueTransport(self::QUEUE_URL, 'eu-north-1', true, 'key', 'secret'))
            ->getCommand('ReceiveMessage', ['QueueUrl' => self::QUEUE_URL])['@http'];

        $this->assertSame(5, $http['connect_timeout']);
        $this->assertSame(30, $http['timeout']);
    }

    private function credentialsOf(SqsIotQueueTransport $transport): Credentials
    {
        return $this->clientOf($transport)->getCredentials()->wait();
    }

    private function clientOf(SqsIotQueueTransport $transport): SqsClient
    {
        return (new ReflectionProperty($transport, 'client'))->getValue($transport);
    }

    private function withoutAwsEnvironment(callable $test): void
    {
        $saved = [];
        foreach (['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN'] as $name) {
            $saved[$name] = getenv($name);
            putenv($name);
        }

        try {
            $test();
        } finally {
            foreach ($saved as $name => $value) {
                if ($value !== false) {
                    putenv("{$name}={$value}");
                }
            }
        }
    }
}
