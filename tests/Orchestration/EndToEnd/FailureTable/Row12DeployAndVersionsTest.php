<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\EndToEnd\FailureTable;

use NeuronCore\IQ\Tests\Support\EndToEnd\FailureTableTestCase;
use NeuronCore\IQ\Tests\Support\EndToEnd\Process;
use NeuronCore\IQ\Tests\Support\EndToEnd\WireLog;
use NeuronCore\IQ\Tests\Support\ExampleApp\AwaitPaymentNode;
use NeuronCore\IQ\Tests\Support\ExampleApp\Shop;
use NeuronCore\IQ\Tests\Support\ExampleApp\SpoolDispatcher;
use NeuronCore\IQ\Orchestration\Verb;

use function array_column;
use function array_unique;
use function count;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Row 12 of section 7 of the design: a deploy removes or has not yet
 * delivered a version. An old worker reports a start "aborted" and leaves it
 * for the queue to try again; the endpoint answers a wake 404, and the
 * platform sends it again while the version is in the manifest. A version
 * that left the manifest is never invoked: runs meet the code they were
 * started on.
 */
class Row12DeployAndVersionsTest extends FailureTableTestCase
{
    protected const ORDER = 'R1201';

    /** The code of the next release holds both versions; the one after it drops the first. */
    protected const BOTH_VERSIONS = ['SHOP_VERSIONS' => '1,2'];

    protected const SECOND_VERSION_ONLY = ['SHOP_VERSIONS' => '2'];

    public function test_a_start_for_a_version_an_old_worker_lacks_is_left_for_later_until_the_new_code_runs_it(): void
    {
        // The sync of the release published version 2, and the web tier runs the new code before the workers do.
        self::assertSame(0, $this->shop->sync(self::BOTH_VERSIONS)['exitCode']);
        $this->shop->stopServing();
        $this->shop->serve(self::BOTH_VERSIONS);
        $oldWorker = $this->startWorkers();
        $runId = $this->checkout(self::ORDER);
        $aborted = $this->awaitReport(self::ORDER, 'aborted');
        [$leftForLater] = $this->await('the old worker left the start for later', fn (): array|false => $this->shop->queue()->waiting(SpoolDispatcher::SEGMENTS . ':later') ?: false);

        $oldWorker->stop();
        $this->shop->startWorker(SpoolDispatcher::SEGMENTS, self::BOTH_VERSIONS);
        $this->shop->retryLater();
        $this->awaitWait($runId, 'wait_for_event');

        [$queued] = $this->carried(self::ORDER, Verb::Start);
        [$ran] = $this->reports(self::ORDER, 'suspended');
        self::assertStringStartsWith('2-', $runId, 'The new code mints a start with the current version.');
        self::assertSame(['unknown_version', null, null, null], [$aborted['code'], $aborted['errorClass'], $aborted['claimed'], $aborted['run']]);
        self::assertSame($queued->runId, json_decode($leftForLater, true, flags: JSON_THROW_ON_ERROR)['runId'], 'The queue tries the same start again.');
        self::assertSame(['start', 1, true], [$ran['verb'], $ran['executedAttempt'], $ran['claimed']]);
        self::assertSame([[], []], [$this->crossed(WireLog::WAKE, self::ORDER), $this->crossed(WireLog::INSPECT, self::ORDER)], 'The platform sends nothing.');
        self::assertSame(1, $this->shop->nodeRuns->timesEntered(AwaitPaymentNode::class, self::ORDER));
        $this->assertThePlatformHoldsTheStoredRun(self::ORDER, $runId);
        self::assertSame([], $this->platform->alerts());
    }

    public function test_a_run_of_a_version_the_deploy_removed_is_answered_404_then_never_invoked_until_its_code_is_back(): void
    {
        $worker = $this->startWorkers();
        $runId = $this->theOrderWaitsForItsPayment(self::ORDER);
        $this->theOrderIsPaid(self::ORDER, $runId);

        // The release restarts the web tier and the workers on code that dropped version 1. Its sync comes last.
        $worker = $this->redeploy($worker, self::SECOND_VERSION_ONLY);
        $this->await('the endpoint refused the wake of the timer twice', fn (): bool => count($this->crossed(WireLog::WAKE, self::ORDER)) >= 2);
        $sync = $this->shop->sync(self::SECOND_VERSION_ONLY);
        $refused = $this->crossed(WireLog::WAKE, self::ORDER);
        $held = $this->platform->run($runId);

        foreach ($refused as $wake) {
            self::assertSame([404, 'unknown_version'], [$wake['status'], $wake['answer']['code']]);
        }
        self::assertCount(1, array_unique(array_column($refused, 'body')), 'Sent again as the same wake while the version was in the manifest.');
        self::assertSame([], $this->shop->queue()->waiting(SpoolDispatcher::SEGMENTS), 'The new code queued nothing for a version it does not have.');
        self::assertSame(0, $sync['exitCode'], 'The sync is accepted anyway.');
        self::assertSame([Shop::DEFINITION => [1 => 1]], json_decode($sync['printed'], true, flags: JSON_THROW_ON_ERROR)['stranded']);
        self::assertSame(['wake', 'stranded_version'], [$held['timers'][0]['action'], $held['timers'][0]['held']]);
        self::assertSame([], $this->platform->tick(), 'A stranded version is never invoked.');
        self::assertSame(['suspended', 2], [$this->stored(self::ORDER)['status'] ?? null, $this->stored(self::ORDER)['attempt'] ?? null], 'The run was not touched.');

        // A release that holds the code of version 1 again.
        $this->redeploy($worker, self::BOTH_VERSIONS);
        self::assertSame(0, $this->shop->sync(self::BOTH_VERSIONS)['exitCode']);
        $this->awaitClosed($runId, 'completed');
        $this->assertNodeBodiesFinished(self::ORDER, awaitPayment: 1, ship: 1);
    }

    /**
     * The web tier and the worker of the segments are stopped, then started on the code of a release. The
     * platform ticks only while a test waits, so nothing reaches the endpoint in between.
     *
     * @param array<string, string> $release the environment of the code that is deployed
     * @return Process the worker of the segments of the release
     */
    protected function redeploy(Process $worker, array $release): Process
    {
        $worker->stop();
        $this->shop->stopServing();
        $this->shop->serve($release);

        return $this->shop->startWorker(SpoolDispatcher::SEGMENTS, $release);
    }
}
