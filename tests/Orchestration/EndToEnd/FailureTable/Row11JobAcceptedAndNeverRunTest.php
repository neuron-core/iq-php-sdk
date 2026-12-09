<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\EndToEnd\FailureTable;

use NeuronCore\IQ\Tests\Support\EndToEnd\FailureTableTestCase;
use NeuronCore\IQ\Tests\Support\EndToEnd\WireLog;
use NeuronCore\IQ\Tests\Support\ExampleApp\AwaitPaymentNode;
use NeuronCore\IQ\Tests\Support\ExampleApp\Faults;
use NeuronCore\IQ\Tests\Support\ExampleApp\ShipOrderNode;
use NeuronCore\IQ\Tests\Support\ExampleApp\SpoolDispatcher;
use NeuronCore\IQ\Orchestration\Verb;

use function array_column;
use function microtime;

use const SIGKILL;

/**
 * Row 11 of section 7 of the design: a job is accepted and never runs. The
 * platform hears nothing and asks about a wake, which it sends again: a 202
 * promised nothing. A start of the shop whose job is lost before it
 * announced anything is never heard of.
 *
 * The queue of the shop hands a message out once: a worker that dies with a
 * message it has just taken loses the job.
 */
class Row11JobAcceptedAndNeverRunTest extends FailureTableTestCase
{
    protected const ORDER = 'R1101';

    /** A wake is asked about after half a second of silence. */
    protected const PLATFORM = ['wakeSilence' => 0.5] + parent::PLATFORM;

    /** Seconds the test watches the platform after the start was lost: more than any silence it asks after. */
    protected const WATCHED = 1.5;

    public function test_a_wake_that_was_accepted_and_never_ran_is_asked_about_and_sent_again(): void
    {
        $worker = $this->shop->startWorker();
        $runId = $this->theOrderWaitsForItsPayment(self::ORDER);
        // The worker takes the payment and runs it, then takes the wake of the timer and dies with it.
        $this->shop->faults->plan('worker.taken', Faults::PASS, Faults::DIE);
        $this->theOrderIsPaid(self::ORDER, $runId);

        $this->await('the worker died with the wake of the timer', static fn (): bool => !$worker->isRunning());
        $this->shop->startWorker();
        $this->awaitClosed($runId, 'completed');

        $wakes = $this->crossed(WireLog::WAKE, self::ORDER);
        [$asked] = $this->crossed(WireLog::INSPECT, self::ORDER);
        self::assertSame(SIGKILL, $worker->endedBy());
        self::assertSame([202, 202], array_column($wakes, 'status'));
        self::assertSame($wakes[0]['fields'], $wakes[1]['fields'], 'The same wake, with the same fence.');
        self::assertSame(['suspended', 2], [$asked['answer']['run']['status'], $asked['answer']['run']['attempt']], 'The platform asked, and the attempt was unchanged.');
        self::assertCount(2, $this->carried(self::ORDER, Verb::Wake));
        self::assertSame(2, $this->shop->nodeRuns->timesEntered(ShipOrderNode::class, self::ORDER), 'Once for the payment and once for the wake that ran.');
        $this->assertNodeBodiesFinished(self::ORDER, awaitPayment: 1, ship: 1);
    }

    public function test_a_start_of_the_shop_whose_job_is_lost_before_it_announced_anything_is_never_heard_of(): void
    {
        $this->shop->faults->plan('worker.taken', Faults::DIE);
        $worker = $this->shop->startWorker();
        $runId = $this->checkout(self::ORDER);
        $this->await('the worker died with the start', static fn (): bool => !$worker->isRunning());

        $this->startWorkers();
        $watchedUntil = microtime(true) + self::WATCHED;
        $this->await('the platform was watched long enough', static fn (): bool => microtime(true) >= $watchedUntil);

        self::assertSame(SIGKILL, $worker->endedBy());
        self::assertSame([], $this->shop->queue()->waiting(SpoolDispatcher::SEGMENTS), 'The queue handed the start out once.');
        self::assertNull($this->platform->find($runId), 'The platform never heard of the run.');
        self::assertSame([], $this->platform->wire()->of(WireLog::ANNOUNCEMENT, self::workflowIdOf(self::ORDER)));
        self::assertSame([], $this->crossed(WireLog::INSPECT, self::ORDER), 'Nobody asks about a run nobody heard of.');
        self::assertSame(0, $this->shop->nodeRuns->timesEntered(AwaitPaymentNode::class, self::ORDER));
        self::assertSame([], $this->shop->stored(), 'Neither a run nor a ledger entry exists.');
        self::assertSame([], $this->platform->alerts());
    }
}
