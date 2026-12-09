<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\EndToEnd\FailureTable;

use NeuronCore\IQ\Tests\Support\EndToEnd\FailureTableTestCase;
use NeuronCore\IQ\Tests\Support\ExampleApp\AwaitPaymentNode;
use NeuronCore\IQ\Orchestration\Verb;

use function array_column;
use function count;
use function sort;

/**
 * Row 1 of section 7 of the design: the queue of the shop delivers the same
 * start twice. The second copy finds its run ID in the ledger and reports
 * "rejected: already_claimed".
 */
class Row01StartDeliveredTwiceTest extends FailureTableTestCase
{
    protected const ORDER = 'R0101';

    public function test_a_start_the_queue_delivers_twice_runs_once_and_its_second_copy_is_rejected_as_already_claimed(): void
    {
        $runId = $this->checkout(self::ORDER);
        $this->theQueueDeliversTwice(Verb::Start);
        $this->startWorkers();

        $rejected = $this->awaitReport(self::ORDER, 'rejected');
        [$first] = $this->reports(self::ORDER);

        self::assertCount(2, $this->carried(self::ORDER, Verb::Start), 'The queue of the shop delivered the start twice.');
        self::assertSame(['suspended', 1, true], [$first['outcome'], $first['executedAttempt'], $first['claimed']]);
        self::assertSame(['already_claimed', null, true], [$rejected['code'], $rejected['executedAttempt'], $rejected['claimed']]);
        self::assertSame($this->stored(self::ORDER), $rejected['run'], 'The report of the second copy carries the snapshot.');
        self::assertSame(1, $this->shop->nodeRuns->timesEntered(AwaitPaymentNode::class, self::ORDER));
        $this->assertThePlatformHoldsTheStoredRun(self::ORDER, $runId);
        self::assertSame([], $this->platform->alerts());
    }

    public function test_a_start_the_queue_delivers_to_two_workers_at_once_runs_in_one_of_them(): void
    {
        $runId = $this->checkout(self::ORDER);
        $this->theQueueDeliversTwice(Verb::Start);

        $this->shop->startWorker();
        $this->startWorkers();
        $reports = $this->await('both copies were reported', fn (): array|false => count($this->reports(self::ORDER)) === 2 ? $this->reports(self::ORDER) : false);

        $outcomes = array_column($reports, 'outcome');
        sort($outcomes);
        self::assertSame(['rejected', 'suspended'], $outcomes);
        self::assertSame('already_claimed', $this->reports(self::ORDER, 'rejected')[0]['code']);
        self::assertSame(1, $this->shop->nodeRuns->timesEntered(AwaitPaymentNode::class, self::ORDER));
        $this->assertThePlatformHoldsTheStoredRun(self::ORDER, $runId);
        self::assertSame([], $this->platform->alerts());
    }
}
