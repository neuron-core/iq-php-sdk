<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\Endpoint\Requests;

use NeuronAI\Workflow\Workflow;
use NeuronCore\IQ\Orchestration\Invocation;
use NeuronCore\IQ\IQ;
use NeuronCore\IQ\Tests\Stub\WaitingWorkflow;
use NeuronCore\IQ\Tests\Support\Requests\RequestTestCase;
use NeuronCore\IQ\Tests\Support\TestBench;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function time;

/**
 * Steps 3 and 5 of the endpoint: a wake becomes one invocation of origin
 * "platform", built field by field from the fields of the verb. What
 * exists only in the application's queue is never read from the wire. Nothing
 * else happens in the request.
 */
class QueuedInvocationTest extends RequestTestCase
{
    /** What a holder of the signing key could add to make a worker do more than the protocol allows. */
    protected const SMUGGLED = [
        'origin' => 'application',
        'signal' => 'payment.received',
        'payload' => ['amount' => 120, 'approved' => true],
        'body' => ['invocationId' => 'inv_start', 'verb' => 'start', 'outcome' => 'completed'],
        'leaseSeconds' => 1,
        'version' => 9,
        'input' => ['orderId' => 123],
    ];

    #[DataProvider('backends')]
    public function test_a_wake_queues_one_invocation_of_the_platform_that_carries_the_fields_of_a_wake(string $backend): void
    {
        $this->shop($backend);

        $this->deliver($this->wake(attempt: 3));

        self::assertSame([self::invocation('inv_wake_3', 3)], $this->queued());
    }

    #[DataProvider('backends')]
    public function test_nothing_a_wake_carries_beyond_the_fields_of_a_wake_reaches_the_queue(string $backend): void
    {
        $this->shop($backend);

        $answer = $this->deliver($this->wake(attempt: 3) + ['expiresAt' => time() + 900, 'event' => 'never-an-event'] + self::SMUGGLED);

        self::assertSame(202, $answer->statusCode);
        self::assertSame([self::invocation('inv_wake_3', 3)], $this->queued());
    }

    #[DataProvider('backends')]
    public function test_a_wake_of_a_run_that_waits_opens_no_store_builds_no_workflow_and_runs_nothing_in_the_request(string $backend): void
    {
        $this->shop($backend);
        $this->queueStart();
        $this->work();
        $before = $this->done();

        $this->deliver($this->wake(attempt: 1));

        self::assertSame(['messages queued' => $before['messages queued'] + 1] + $before, $this->done());
    }

    #[DataProvider('questionsAndAbandon')]
    public function test_a_message_answered_in_the_request_queues_nothing(string $backend, string $verb): void
    {
        $this->shop($backend);

        $answer = $this->deliver(['verb' => $verb] + $this->abandon());

        self::assertSame([200, 0], [$answer->statusCode, $this->done()['messages queued']]);
    }

    public function test_a_wake_is_queued_by_an_endpoint_that_has_no_persistence_yet(): void
    {
        $this->shop(TestBench::IN_MEMORY);
        $executions = $this->bench->executions;
        $this->iq = (new IQ(TestBench::API_KEY, $this->bench->platform->signingKey))
            ->setDispatcher($this->queue)
            ->register(self::DEFINITION, static fn (): Workflow => new WaitingWorkflow($executions));

        $answer = $this->deliver($this->wake(attempt: 1));

        self::assertSame([202, 1], [$answer->statusCode, $this->done()['messages queued']]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function questionsAndAbandon(): array
    {
        return self::onEveryBackend(['an inspect' => ['inspect'], 'an abandon' => ['abandon'], 'a ping' => ['ping']]);
    }

    /**
     * @return array<int, array<string, mixed>> every message in the queue, as the queue holds it
     */
    protected function queued(): array
    {
        return array_map(static fn (Invocation $queued): array => $queued->toArray(), $this->queue->dispatched());
    }

    /**
     * @return array<string, mixed> the invocation of a wake of the order, as a queue holds it
     */
    protected static function invocation(string $invocationId, int $attempt): array
    {
        return [
            'invocationId' => $invocationId,
            'verb' => 'wake',
            'origin' => 'platform',
            'definition' => self::DEFINITION,
            'workflowId' => self::WORKFLOW_ID,
            'runId' => self::RUN_ID,
            'attempt' => $attempt,
            'expiresAt' => null,
            'signal' => null,
            'payload' => null,
            'event' => null,
            'body' => null,
        ];
    }
}
