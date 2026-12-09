<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\Endpoint\Requests;

use DateTimeImmutable;
use Error;
use ErrorException;
use NeuronAI\Workflow\Workflow;
use NeuronCore\IQ\IQException;
use NeuronCore\IQ\Code;
use NeuronCore\IQ\IQ;
use NeuronCore\IQ\Orchestration\Invocation;
use NeuronCore\IQ\Orchestration\Outcome;
use NeuronCore\IQ\Tests\Stub\AwaitPaymentNode;
use NeuronCore\IQ\Tests\Stub\Requests\FailingQueue;
use NeuronCore\IQ\Tests\Stub\WaitingWorkflow;
use NeuronCore\IQ\Tests\Support\Requests\RequestTestCase;
use NeuronCore\IQ\Tests\Support\TestBench;
use NeuronCore\IQ\Tests\Support\Units\Queued;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;
use TypeError;

use function array_map;

/**
 * Step 5 of the endpoint: when the dispatcher throws, whatever it throws, the
 * platform is answered 503 dispatch_failed with a Retry-After, and sends the
 * same message again.
 */
class DispatcherFailureTest extends RequestTestCase
{
    protected const DISPATCH_FAILED = [503, '{"code":"dispatch_failed"}'];

    protected const QUEUE_FAILURE = 'Connection refused [tcp://queue.internal:6379] for user shop-worker';

    #[DataProvider('whatAQueueThrows')]
    public function test_a_wake_the_queue_does_not_take_is_answered_503_dispatch_failed(string $backend, Throwable $failure): void
    {
        $this->shop($backend);
        $this->iq->setDispatcher(new FailingQueue($failure));

        $answer = $this->deliver($this->wake(attempt: 1));

        self::assertSame(self::DISPATCH_FAILED, self::statusAndBody($answer));
    }

    #[DataProvider('backends')]
    public function test_a_503_says_in_how_many_seconds_the_platform_may_send_again(string $backend): void
    {
        $this->shop($backend);
        $this->iq->setDispatcher(new FailingQueue(new RuntimeException(self::QUEUE_FAILURE)));

        $answer = $this->deliver($this->wake(attempt: 1));

        self::assertMatchesRegularExpression('/^[1-9][0-9]{0,3}$/D', (string) $answer->header('Retry-After'));
    }

    #[DataProvider('backends')]
    public function test_a_wake_the_queue_does_not_take_opens_no_store_builds_no_workflow_and_runs_nothing(string $backend): void
    {
        $this->shop($backend);
        $this->iq->setDispatcher(new FailingQueue(new RuntimeException(self::QUEUE_FAILURE)));

        $this->deliver($this->wake(attempt: 1));

        $this->assertNothingWasDone();
    }

    #[DataProvider('backends')]
    public function test_the_same_wake_sent_again_once_the_queue_is_back_is_queued_once(string $backend): void
    {
        $this->shop($backend);
        $body = self::encode($this->wake(attempt: 1));
        $headers = $this->signed($body, 'inv_wake_1');
        $this->iq->setDispatcher(new FailingQueue(new RuntimeException(self::QUEUE_FAILURE)));
        $this->post($body, $headers);
        $this->iq->setDispatcher($this->queue);

        $answer = $this->post($body, $headers);

        self::assertSame(202, $answer->statusCode);
        self::assertSame(['inv_wake_1'], array_map(static fn (Invocation $queued): string => $queued->invocationId, $this->queue->dispatched()));
    }

    #[DataProvider('messagesAnsweredInTheRequest')]
    public function test_a_message_answered_in_the_request_is_answered_while_the_queue_is_down(string $backend, string $verb): void
    {
        $this->shop($backend);
        $this->iq->setDispatcher(new FailingQueue(new RuntimeException(self::QUEUE_FAILURE)));

        $answer = $this->deliver(['verb' => $verb] + $this->abandon());

        self::assertSame(200, $answer->statusCode);
    }

    #[DataProvider('backends')]
    public function test_with_no_dispatcher_set_a_wake_runs_its_segment_in_the_request_and_is_answered_202(string $backend): void
    {
        $bench = $this->shop($backend);
        $executions = $bench->executions;
        // The payment did not come before its deadline: a wake continues the run.
        $this->iq = (new IQ(TestBench::API_KEY, $bench->platform->signingKey, TestBench::PLATFORM_URL, $bench->platform))
            ->setPersistence($bench->persistence)
            ->register(self::DEFINITION, static fn (): Workflow => new WaitingWorkflow($executions, new DateTimeImmutable('-1 minute')));
        $started = $this->iq->invoke(Queued::start(self::DEFINITION));

        $answer = $this->deliver($this->wake((int) $started->run['attempt']));

        self::assertSame([202, 2], [$answer->statusCode, $executions->count(AwaitPaymentNode::class)]);
        $bench->platform->assertReported(self::WORKFLOW_ID, Outcome::Suspended);
    }

    public function test_with_no_dispatcher_and_no_persistence_set_a_wake_is_answered_503_dispatch_failed(): void
    {
        $bench = $this->shop(TestBench::IN_MEMORY);
        $executions = $bench->executions;
        $this->iq = (new IQ(TestBench::API_KEY, $bench->platform->signingKey, TestBench::PLATFORM_URL, $bench->platform))
            ->register(self::DEFINITION, static fn (): Workflow => new WaitingWorkflow($executions));

        $answer = $this->deliver($this->wake(attempt: 1));

        self::assertSame(self::DISPATCH_FAILED, self::statusAndBody($answer));
        self::assertSame(0, $executions->total());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function whatAQueueThrows(): array
    {
        return self::onEveryBackend([
            'an exception' => [new RuntimeException(self::QUEUE_FAILURE)],
            'an exception of the SDK' => [new IQException(self::QUEUE_FAILURE, Code::NotConfigured)],
            'a warning a framework turned into an exception' => [new ErrorException(self::QUEUE_FAILURE)],
            'an Error' => [new Error(self::QUEUE_FAILURE)],
            'a TypeError' => [new TypeError(self::QUEUE_FAILURE)],
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function messagesAnsweredInTheRequest(): array
    {
        return self::onEveryBackend(['an inspect' => ['inspect'], 'an abandon' => ['abandon'], 'a ping' => ['ping']]);
    }
}
