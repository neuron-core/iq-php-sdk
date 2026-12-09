<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\EndToEnd;

use NeuronCore\IQ\Tests\Support\EndToEnd\Deployment;
use NeuronCore\IQ\Tests\Support\EndToEnd\EndToEndTestCase;
use NeuronCore\IQ\Tests\Support\EndToEnd\Http;
use NeuronCore\IQ\Tests\Support\EndToEnd\SimulatedPlatform;
use NeuronCore\IQ\Tests\Support\EndToEnd\WireLog;
use NeuronCore\IQ\Tests\Support\ExampleApp\AwaitPaymentNode;
use NeuronCore\IQ\Tests\Support\ExampleApp\Faults;
use NeuronCore\IQ\Tests\Support\ExampleApp\FaultyStore;
use NeuronCore\IQ\Tests\Support\ExampleApp\OrderWorkflow;
use NeuronCore\IQ\Tests\Support\ExampleApp\SpoolDispatcher;

use function array_column;

/**
 * An operator asks the platform simulator to abandon an order of the shop of
 * example (a), over real HTTP: rules 2 and 5 and the abandon answers of rule
 * 7 of appendix B of the design, against the real endpoint.
 */
class AbandonTest extends EndToEndTestCase
{
    protected const ORDER = 'A2001';

    protected Deployment $deployment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deployment = $this->forThisTest(new Deployment());
        self::assertSame(0, $this->deployment->shop->sync()['exitCode']);
    }

    public function test_an_abandon_frees_the_workflow_id_of_a_run_that_waits(): void
    {
        $this->startWorkers();
        $runId = $this->theOrderWaitsForItsPayment();

        $this->platform()->abandon($runId);
        $abandoned = $this->platform()->await('the run is abandoned', fn (): array|false => $this->closed($runId));

        self::assertSame('abandoned', $abandoned['state']);
        self::assertNull($this->deployment->shop->runOf(self::workflowId()));
        self::assertSame([1], array_column(array_column($this->platform()->wire()->of(WireLog::ABANDON), 'fields'), 'attempt'));
    }

    public function test_an_abandon_of_a_run_no_snapshot_has_named_yet_is_refused_and_the_run_carries_on(): void
    {
        // The first write of the worker is its claim. It stands before Neuron's first write of the run until the
        // operator has been answered.
        $this->deployment->shop->faults->plan(FaultyStore::WRITE, Faults::PASS, Faults::HOLD);
        $this->startWorkers();
        $runId = $this->checkout();
        $this->platform()->await(
            'the worker announced and claimed the start, and stands before the first write of the run',
            fn (): bool => $this->deployment->shop->faults->pending(FaultyStore::WRITE) === [] && $this->platform()->find($runId) !== null,
        );

        $refused = Http::send('POST', $this->platform()->url() . '/_operator/abandons', ['runId' => $runId]);
        $this->deployment->shop->faults->release(FaultyStore::WRITE);
        $this->awaitTheOrderWaitsForItsPayment($runId);
        $this->platform()->abandon($runId);
        $abandoned = $this->platform()->await('the run is abandoned', fn (): array|false => $this->closed($runId));

        self::assertSame(422, $refused['status'], 'The platform holds no attempt to fence an abandon with.');
        self::assertSame('abandoned', $abandoned['state']);
        self::assertSame([1], array_column(array_column($this->platform()->wire()->of(WireLog::ABANDON), 'fields'), 'attempt'), 'Only the second request reached the endpoint.');
        self::assertSame(1, $this->deployment->shop->nodeRuns->timesEntered(AwaitPaymentNode::class, self::ORDER));
        self::assertNull($this->deployment->shop->runOf(self::workflowId()));
    }

    protected function platform(): SimulatedPlatform
    {
        return $this->deployment->platform;
    }

    protected function startWorkers(): void
    {
        $this->deployment->shop->startWorker();
        $this->deployment->shop->startWorker(SpoolDispatcher::NOTICES);
    }

    /**
     * A customer checks out: the shop queues the start of the order.
     *
     * @return string the run ID the SDK minted
     */
    protected function checkout(): string
    {
        $checkout = $this->deployment->shop->checkout(self::ORDER, 'Leave it at the door.');
        self::assertSame(202, $checkout['status'], 'The checkout did not queue the order.');

        return (string) $checkout['body']['runId'];
    }

    /**
     * @return string the run ID of the order the shop started
     */
    protected function theOrderWaitsForItsPayment(): string
    {
        $runId = $this->checkout();
        $this->awaitTheOrderWaitsForItsPayment($runId);

        return $runId;
    }

    protected function awaitTheOrderWaitsForItsPayment(string $runId): void
    {
        $this->platform()->await('the order waits for its payment', fn (): bool => ($this->platform()->find($runId)['run']['status'] ?? null) === 'suspended');
    }

    /**
     * @return array<string, mixed>|false what the platform holds for the run once it is closed
     */
    protected function closed(string $runId): array|false
    {
        $held = $this->platform()->run($runId);

        return $held['state'] === 'open' ? false : $held;
    }

    protected static function workflowId(): string
    {
        return OrderWorkflow::workflowIdOf(self::ORDER);
    }
}
