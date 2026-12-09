<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Stub\Units;

use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Workflow;

/**
 * Starts with an event of its own class, which its startEvent() hook builds
 * from the workflow ID when the start carries none, as an invocation built by
 * hand may.
 */
class OrderWorkflow extends Workflow
{
    protected function startEvent(): Event
    {
        return new OrderPlaced((string) $this->getWorkflowId());
    }

    protected function nodes(): array
    {
        return [new ShipOrderNode()];
    }
}
