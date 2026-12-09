<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Orchestration\Runtime;

use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\RefusalReason;
use NeuronAI\Workflow\Workflow;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;
use NeuronCore\IQ\Code;
use NeuronCore\IQ\IQException;
use NeuronCore\IQ\Orchestration\DispatcherInterface;
use NeuronCore\IQ\Orchestration\Invocation;
use NeuronCore\IQ\Orchestration\Outcome;
use NeuronCore\IQ\Orchestration\Report;
use NeuronCore\IQ\Orchestration\Verb;
use NeuronCore\IQ\PlatformClient;
use Throwable;

use function time;

/**
 * The body of a queue job: it executes one segment and tells the platform,
 * or posts one of the SDK's own notices.
 *
 * @internal
 */
final class Runner
{
    public function __construct(
        protected Registry $registry,
        protected WorkflowBuilder $builder,
        protected Ledger $ledger,
        protected PlatformClient $platform,
        protected DispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @throws IQException when the message was not dealt with: the reason tells the worker what to do
     */
    public function invoke(Invocation $invocation): Report
    {
        return match ($invocation->verb) {
            Verb::Announce => $this->postAnnouncement($invocation),
            Verb::Observe => $this->observe($invocation),
            default => $this->runSegment($invocation),
        };
    }

    /**
     * @throws IQException
     */
    protected function runSegment(Invocation $invocation): Report
    {
        $this->assertFenced($invocation);

        $settlement = $this->settle($invocation);
        $report = $this->reportWithSnapshot($invocation, $settlement);
        $this->deliver($invocation, $settlement, $report);

        $this->assertDealtWith($invocation, $settlement);

        return $report;
    }

    /**
     * Neuron reads a missing attempt as "no fence": every copy of the message would then execute.
     *
     * @throws IQException invalid_request
     */
    protected function assertFenced(Invocation $invocation): void
    {
        if ($invocation->verb !== Verb::Start && $invocation->attempt === null) {
            throw new IQException(
                "The {$invocation->verb->value} '{$invocation->invocationId}' carries no attempt: nothing would fence its copies.",
                Code::InvalidRequest,
            );
        }
    }

    protected function settle(Invocation $invocation): Settlement
    {
        $starting = $invocation->verb === Verb::Start;

        try {
            $definition = $this->registry->pinned($invocation->definition, $invocation->runId);
        } catch (IQException $unknown) {
            // A worker still running old code during a deploy is the usual cause.
            return Settlement::aborted($unknown->reason);
        }

        if ($starting && time() >= $this->useBy($invocation)) {
            return Settlement::rejected(Code::Expired);
        }

        try {
            $workflow = $this->builder->build($definition, $invocation->workflowId, $invocation->runId);
        } catch (Throwable $e) {
            return Settlement::aborted(Code::NotExecuted, $e);
        }

        try {
            $request = $this->request($invocation, $workflow);
        } catch (IQException) {
            // Only a start can fail here: its event broke a rule, or cannot be stored with a run.
            return Settlement::rejected(Code::InvalidStart);
        } catch (Throwable $e) {
            // A hook of the workflow threw while the start event or the graph was built, or Neuron cannot hold
            // the input of an answer or a signal: nothing ran, as when the factory throws.
            return Settlement::aborted(Code::NotExecuted, $e);
        }

        $unannounced = $this->announce($invocation, $definition);
        if ($unannounced instanceof Throwable) {
            return Settlement::aborted(Code::AnnounceFailed, $unannounced);
        }

        return $starting
            ? $this->claimAndExecute($invocation, $workflow, $request)
            : $this->execute($invocation, $definition, $workflow, $request);
    }

    /**
     * Every queued start carries a use-by time: one without it counts as long past.
     */
    protected function useBy(Invocation $start): int
    {
        return $start->expiresAt ?? 0;
    }

    /**
     * The fence of a wake, an answer or a signal is the one the invocation
     * carries: it is never read again at job time.
     *
     * @throws IQException invalid_start, when the event of a start cannot ignite a run
     * @throws Throwable what a hook of the workflow threw, or what Neuron threw for an input it cannot hold
     */
    protected function request(Invocation $invocation, Workflow $workflow): ExecutionRequest
    {
        return match ($invocation->verb) {
            Verb::Start => StartEvents::request(
                StartEvents::resolve($workflow, $invocation->event),
                $invocation->runId,
                $invocation->definition,
            ),
            Verb::Answer => ExecutionRequest::resume($invocation->payload ?? [], $invocation->runId, $invocation->attempt),
            Verb::Signal => ExecutionRequest::signal(
                (string) $invocation->signal,
                $invocation->payload ?? [],
                $invocation->runId,
                $invocation->attempt,
            ),
            // A wake has no input: Neuron decides whether a timer is due or a failed or dead run must be finished.
            default => ExecutionRequest::resume(null, $invocation->runId, $invocation->attempt),
        };
    }

    /**
     * A notice, not a question: nothing depends on the platform's answer. A job
     * posts it once and, if that fails for any reason, leaves it to the queue.
     *
     * @return Throwable|null why the segment must not ignite: what the queue threw; null when it may
     */
    protected function announce(Invocation $invocation, Definition $definition): ?Throwable
    {
        $announcement = Notices::announcement($invocation, $definition->leaseTimeout);

        try {
            $this->platform->announce($announcement);

            return null;
        } catch (IQException) {
            // Final or not, the answer changes nothing here: the announcement goes to the queue.
        }

        try {
            $this->dispatcher->dispatch(Notices::announce($invocation, $announcement));

            return null;
        } catch (Throwable $undispatched) {
            // The platform already knows a wake it ordered. It would never find a segment of the application's own.
            return $invocation->origin === Origin::PLATFORM ? null : $undispatched;
        }
    }

    /**
     * The claim is never undone, whatever happens next: nothing can then run a start twice.
     */
    protected function claimAndExecute(Invocation $start, Workflow $workflow, ExecutionRequest $request): Settlement
    {
        try {
            $claim = $this->ledger->claim($start->workflowId, $start->runId, $this->useBy($start));
        } catch (Throwable $e) {
            return Settlement::aborted(Code::Unavailable, $e);
        }

        return match ($claim) {
            Claim::Expired => Settlement::rejected(Code::Expired),
            Claim::AlreadyThere => Settlement::rejected(Code::AlreadyClaimed)->withClaim(),
            Claim::Written => Execution::of($workflow, $request)->settlement->withClaim(),
        };
    }

    /**
     * A wake, an answer or a signal: only a wake reads the run before Neuron is asked.
     */
    protected function execute(Invocation $invocation, Definition $definition, Workflow $workflow, ExecutionRequest $request): Settlement
    {
        try {
            $refusal = $invocation->verb === Verb::Wake ? $this->refusalOfWake($invocation, $definition, $workflow) : null;
        } catch (Throwable $unread) {
            // The store could not be read for the guard: nothing ran.
            return Settlement::aborted(Code::NotExecuted, $unread);
        }

        return $refusal ?? Execution::of($workflow, $request)->settlement;
    }

    /**
     * The guard before a wake, on one read of the store. A run another definition started would be continued
     * by the nodes of this one. A run that is running with no lease was started outside the SDK, and a wake
     * would take it over while its process may be alive.
     *
     * @return Settlement|null why the wake does not execute; null when it may
     * @throws Throwable when the store cannot be read
     */
    protected function refusalOfWake(Invocation $wake, Definition $definition, Workflow $workflow): ?Settlement
    {
        $run = $workflow->inspect();

        // Neuron is not asked about a run this read did not show: one that took the workflow ID afterwards
        // would be continued with its tag unread.
        if (!$run instanceof WorkflowRunSnapshot || $run->runId !== $wake->runId) {
            return Settlement::refused(RefusalReason::StaleRun);
        }

        // The tag belongs to the run, whatever its attempt: a wake of another definition is final.
        if (!$definition->mayActOn($run)) {
            return Settlement::rejected(Code::WrongDefinition);
        }

        // A wake whose attempt is no longer current is left to Neuron, which refuses it as stale.
        return $run->executionAttempt === $wake->attempt && $run->status === WorkflowStatus::Running && $run->leaseExpiresAt === null
            ? Settlement::refused(RefusalReason::Executing)
            : null;
    }

    /**
     * The snapshot is read after the outcome was committed, in its own try: a
     * store that cannot be read must not hide how the call ended.
     */
    protected function reportWithSnapshot(Invocation $invocation, Settlement $settlement): Report
    {
        try {
            $run = $this->readRun($invocation);
            $snapshotRead = true;
        } catch (Throwable) {
            $run = null;
            $snapshotRead = false;
        }

        return $this->buildReport($invocation, $settlement->facts($invocation), $run, $settlement->claimed, $snapshotRead, $settlement->cause);
    }

    /**
     * The run holding the workflow ID now, read through a newly built workflow.
     *
     * @return array<string, mixed>|null
     * @throws Throwable when the store cannot be read
     */
    protected function readRun(Invocation $invocation): ?array
    {
        $definition = $this->registry->reader($invocation->definition, $invocation->runId);
        $snapshot = $this->builder->build($definition, $invocation->workflowId, null)->inspect();

        return $snapshot instanceof WorkflowRunSnapshot ? RunProjection::of($snapshot) : null;
    }

    /**
     * A job posts its report once. An observe follows only when the platform
     * did not record it, whatever it answered: after a recorded report whose
     * snapshot could not be read, the platform asks by itself.
     */
    protected function deliver(Invocation $invocation, Settlement $settlement, Report $report): void
    {
        try {
            $this->platform->report($report);

            return;
        } catch (IQException) {
            // Final or not, the answer changes nothing here: the outcome goes to the queue.
        }

        try {
            $this->dispatcher->dispatch(Notices::observe($invocation, $settlement->facts($invocation)));
        } catch (Throwable) {
            // The job still ends normally: the platform learns the state when it asks.
        }
    }

    /**
     * The platform sends its own aborted wake again; nobody does that for an
     * invocation the application issued, so its worker is told. A start that
     * was already claimed is the exception: it cannot run again.
     *
     * @throws IQException
     */
    protected function assertDealtWith(Invocation $invocation, Settlement $settlement): void
    {
        $mayRunLater = $invocation->origin === Origin::APPLICATION
            && $settlement->outcome === Outcome::Aborted
            && $settlement->claimed !== true;

        if ($mayRunLater) {
            throw new IQException(
                "The {$invocation->verb->value} of '{$invocation->definition}' for workflow ID '{$invocation->workflowId}' "
                . "(run ID '{$invocation->runId}') was aborted before anything ran ({$settlement->code}): "
                . 'give it to invoke() again later.',
                Code::from((string) $settlement->code),
                $settlement->cause,
            );
        }
    }

    /**
     * @throws IQException report_undelivered, or the reason the platform refused the announcement for good
     */
    protected function postAnnouncement(Invocation $invocation): Report
    {
        $announcement = $invocation->body ?? [];
        $this->platform->announce($announcement);

        return $this->buildReport($invocation, $announcement);
    }

    /**
     * A worker reads the store as it is now and posts one report: with the
     * outcome the observe carries, or "observed" when it carries none. A store
     * that cannot be read does not hold the report back: the report says so,
     * and the platform asks by itself.
     *
     * @throws IQException report_undelivered, or the reason the platform refused the report for good; either
     *                        way with the report, because what the store shows does not wait for the platform
     */
    protected function observe(Invocation $invocation): Report
    {
        $facts = $invocation->body ?? [];
        $ofStart = $facts['verb'] === Verb::Start->value;

        try {
            $run = $this->readRun($invocation);
            $claimed = $ofStart ? $this->ledger->has($invocation->workflowId, $invocation->runId) : null;
            $snapshotRead = true;
        } catch (Throwable) {
            $run = null;
            $claimed = null;
            $snapshotRead = false;
        }

        $report = $this->buildReport($invocation, $facts, $run, $claimed, $snapshotRead);

        try {
            $this->platform->report($report);
        } catch (IQException $unrecorded) {
            throw new IQException($unrecorded->getMessage(), $unrecorded->reason, $unrecorded->getPrevious(), $report);
        }

        return $report;
    }

    /**
     * @param Invocation $about the segment, or a notice that speaks for it
     * @param array<string, mixed> $facts the segment's invocation ID and verb, and how it ended when that is known
     * @param array<string, mixed>|null $run
     * @param Throwable|null $exception what the call threw, when this process executed it
     */
    protected function buildReport(
        Invocation $about,
        array $facts,
        ?array $run = null,
        ?bool $claimed = null,
        bool $snapshotRead = false,
        ?Throwable $exception = null,
    ): Report {
        return new Report(
            $facts['invocationId'],
            Verb::from($facts['verb']),
            $about->origin,
            $about->definition,
            $about->workflowId,
            $about->runId,
            Outcome::tryFrom($facts['outcome'] ?? '') ?? Outcome::Observed,
            $facts['code'] ?? null,
            $facts['errorClass'] ?? null,
            $facts['executedAttempt'] ?? null,
            $run,
            $claimed,
            $snapshotRead,
            time(),
            $exception,
        );
    }
}
