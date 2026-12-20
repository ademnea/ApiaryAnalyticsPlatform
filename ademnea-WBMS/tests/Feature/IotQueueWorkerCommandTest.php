<?php

use App\Contracts\IotQueueTransportContract;
use App\Support\Iot\IotQueueMessage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IotQueueWorkerCommandTest extends TestCase
{
    #[Test]
    public function it_lifts_the_time_limit_for_the_endless_worker(): void
    {
        $transport = $this->fakeTransport([null]);

        // What bootstrap/app.php sets for every artisan command.
        ini_set('max_execution_time', '300');

        try {
            $this->artisan('iot:work', ['--stop-when-empty' => true])->assertExitCode(0)->run();
        } finally {
            set_time_limit(0);
        }

        $this->assertSame(['0'], $transport->limitsSeen);
    }

    #[Test]
    public function it_keeps_polling_after_the_queue_connection_fails(): void
    {
        Sleep::fake();
        $transport = $this->fakeTransport([new RuntimeException('cURL error 28: Operation timed out'), null]);

        $this->artisan('iot:work', ['--stop-when-empty' => true])
            ->expectsOutputToContain('Queue receive failed: cURL error 28')
            ->assertExitCode(0)
            ->run();

        $this->assertSame(2, $transport->pops);
        Sleep::assertSleptTimes(1);
    }

    /**
     * @param  array<int, IotQueueMessage|Throwable|null>  $steps  what each pop() returns or throws; null is an empty queue
     */
    private function fakeTransport(array $steps): IotQueueTransportContract
    {
        $transport = new class($steps) implements IotQueueTransportContract
        {
            public int $pops = 0;

            public array $limitsSeen = [];

            public function __construct(private array $steps) {}

            public function pop(int $waitSeconds): ?IotQueueMessage
            {
                $this->pops++;
                $this->limitsSeen[] = ini_get('max_execution_time');
                $step = array_shift($this->steps);

                if ($step instanceof Throwable) {
                    throw $step;
                }

                return $step;
            }

            public function acknowledge(IotQueueMessage $message): void {}

            public function fail(IotQueueMessage $message, string $reason): void {}
        };

        $this->app->instance(IotQueueTransportContract::class, $transport);

        return $transport;
    }
}
