<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\EndToEnd\FailureTable;

use NeuronCore\IQ\Tests\Support\EndToEnd\FailureTableTestCase;
use NeuronCore\IQ\Tests\Support\EndToEnd\WireLog;
use NeuronCore\IQ\Tests\Support\ExampleApp\AwaitPaymentNode;
use NeuronCore\IQ\Tests\Support\ExampleApp\Faults;
use NeuronCore\IQ\Tests\Support\ExampleApp\FaultyStore;
use NeuronCore\IQ\Tests\Support\ExampleApp\SpoolDispatcher;

use function json_decode;
use function json_encode;
use function time;

use const JSON_THROW_ON_ERROR;

/**
 * Row 3 of section 7 of the design: a start arrives after its use-by time.
 * It is reported "rejected: expired" and nothing is claimed: the time is
 * checked where execution happens, and again at the claim.
 *
 * A start rejected before it was announced is closed as lost. A start
 * rejected at the claim was announced first, and an announced run may have
 * run: the platform closes it as ended with an unknown outcome.
 *
 * A start of the shop may wait in its queue for an hour, longer than a test
 * lasts: the test takes the start the checkout queued and puts the same
 * message back with a use-by time that passes sooner, which is how a worker
 * would find a start that waited that long.
 */
class Row03StartAfterItsUseByTimeTest extends FailureTableTestCase
{
    protected const ORDER = 'R0301';

    /** A run the platform knows from a report alone is asked about a moment after it. */
    protected const PLATFORM = ['startSilence' => 0.3] + parent::PLATFORM;

    /** Seconds of the lease a worker announces: the platform asks once it has passed, after the worker reported. */
    protected const LEASE_LONGER_THAN_THE_HOLD = ['SHOP_LEASE' => '6'];

    public function test_a_start_that_waited_in_the_queue_past_its_use_by_time_is_rejected_before_anything_is_claimed(): void
    {
        $runId = $this->checkout(self::ORDER);
        $this->theStartWaitsInTheQueueUntil(time() - 1);

        $this->startWorkers();
        $rejected = $this->awaitReport(self::ORDER, 'rejected');
        $this->awaitClosed($runId, 'lost');

        self::assertSame(['expired', null, null, true], [$rejected['code'], $rejected['claimed'], $rejected['run'], $rejected['snapshotRead']]);
        self::assertSame([], $this->crossed(WireLog::ANNOUNCEMENT, self::ORDER), 'An expired start is refused before it is announced.');
        $this->assertNothingRanAndNothingWasClaimed();
    }

    public function test_a_start_held_up_between_the_check_of_its_use_by_time_and_its_claim_is_rejected_at_the_claim(): void
    {
        $runId = $this->checkout(self::ORDER);
        $this->theStartWaitsInTheQueueUntil(time() + 2);
        // The first read of the store by a worker is the read of the ledger, for the claim: it takes longer than the start has left.
        $this->shop->faults->plan(FaultyStore::READ, Faults::SLEEP . ' 3');

        $this->startWorkers(self::LEASE_LONGER_THAN_THE_HOLD);
        $rejected = $this->awaitReport(self::ORDER, 'rejected');
        $this->awaitClosed($runId, 'ended_unknown');

        self::assertSame(['expired', null, null, true], [$rejected['code'], $rejected['claimed'], $rejected['run'], $rejected['snapshotRead']]);
        self::assertCount(1, $this->crossed(WireLog::ANNOUNCEMENT, self::ORDER), 'The start had passed the first check: it was announced.');
        $this->assertNothingRanAndNothingWasClaimed();
    }

    /**
     * The start the checkout queued waits until a use-by time: the test takes it from the queue and puts back the
     * same message with that use-by time.
     */
    protected function theStartWaitsInTheQueueUntil(int $expiresAt): void
    {
        $queue = $this->shop->queue();
        $start = json_decode($queue->pop(SpoolDispatcher::SEGMENTS), true, flags: JSON_THROW_ON_ERROR);

        $queue->push(SpoolDispatcher::SEGMENTS, json_encode(['expiresAt' => $expiresAt] + $start, JSON_THROW_ON_ERROR));
    }

    /**
     * Seen from both sides: the store of the shop holds nothing at all, and its endpoint told the platform so.
     */
    protected function assertNothingRanAndNothingWasClaimed(): void
    {
        [$asked] = $this->crossed(WireLog::INSPECT, self::ORDER);

        self::assertSame(0, $this->shop->nodeRuns->timesEntered(AwaitPaymentNode::class, self::ORDER));
        self::assertSame([], $this->shop->stored(), 'Neither a run nor a ledger entry was written.');
        self::assertSame([null, false], [$asked['answer']['run'], $asked['answer']['claimed']]);
        self::assertSame([], $this->platform->alerts());
    }
}
