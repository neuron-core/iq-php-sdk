<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Orchestration\Runtime;

use NeuronCore\IQ\Code;
use NeuronCore\IQ\Orchestration\Invocation;
use NeuronCore\IQ\Orchestration\Verb;
use NeuronCore\IQ\Protocol;

use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function ltrim;

/**
 * A message the platform sent the endpoint, decoded after its signature was
 * verified: an order (wake, abandon), a question (inspect, ping) or the
 * request for a sync, with every field of its verb checked against its
 * format.
 *
 * @internal
 */
final class PlatformMessage
{
    public const WAKE = 'wake';

    public const INSPECT = 'inspect';

    public const ABANDON = 'abandon';

    public const PING = 'ping';

    /** The platform asks for the manifest a sync publishes, and takes it in from the answer. */
    public const SYNC = 'sync';

    /**
     * What each verb carries. "start", "answer" and "signal" are reserved: the platform sends none of them in
     * protocol 1, and the endpoint refuses them as it refuses a verb it does not know.
     */
    protected const FIELDS = [
        self::WAKE => ['invocationId', 'definition', 'workflowId', 'runId', 'attempt'],
        self::INSPECT => ['definition', 'workflowId', 'runId'],
        self::ABANDON => ['definition', 'workflowId', 'runId', 'attempt'],
        self::PING => [],
        self::SYNC => [],
    ];

    /**
     * @param string|null $definition null for a ping and a sync only, like the workflow ID
     * @param string|null $runId null for a ping, a sync, and an inspect that names no run
     * @param int|null $attempt the fence of a wake and of an abandon
     * @param string|null $invocationId of a wake: the webhook-id header, the same on every re-send
     */
    protected function __construct(
        public readonly string $verb,
        public readonly ?string $definition = null,
        public readonly ?string $workflowId = null,
        public readonly ?string $runId = null,
        public readonly ?int $attempt = null,
        public readonly ?string $invocationId = null,
    ) {
    }

    /**
     * @param string $webhookId the webhook-id header the signature was verified with
     * @return self|Code the message, or what its body is refused with: invalid_request, unsupported_protocol
     */
    public static function decode(string $body, string $webhookId): self|Code
    {
        // Decoded as an array: PHP refuses to decode into an object a field whose name begins with U+0000,
        // and a receiver ignores the fields it does not know.
        $fields = json_decode($body, true);

        if (!is_array($fields) || ltrim($body, " \t\n\r")[0] !== '{') {
            // A list, a scalar or no JSON at all: only an object can be a message.
            return Code::InvalidRequest;
        }

        if (($fields['protocol'] ?? null) !== Protocol::VERSION) {
            return Code::UnsupportedProtocol;
        }

        $verb = $fields['verb'] ?? null;
        if (!is_string($verb) || !isset(self::FIELDS[$verb])) {
            return Code::InvalidRequest;
        }

        // Only the fields of the verb are read: what exists only in the application's queue (the origin,
        // a use-by time, a payload, a signal, an event, a body) is never taken from the wire.
        $carried = array_intersect_key($fields, array_flip(self::FIELDS[$verb]));

        return self::isWellFormed($verb, $carried, $webhookId) ? new self($verb, ...$carried) : Code::InvalidRequest;
    }

    /**
     * A wake as it waits in the application's queue.
     */
    public function invocation(): Invocation
    {
        return new Invocation(
            $this->invocationId,
            Verb::from($this->verb),
            Origin::PLATFORM,
            $this->definition,
            $this->workflowId,
            $this->runId,
            $this->attempt,
        );
    }

    /**
     * @param array<string, mixed> $carried the fields of the verb that the body holds
     */
    protected static function isWellFormed(string $verb, array $carried, string $webhookId): bool
    {
        $runId = $carried['runId'] ?? null;
        $attempt = $carried['attempt'] ?? null;

        $isAddressed = Format::isDefinition($carried['definition'] ?? null) && Format::isWorkflowId($carried['workflowId'] ?? null);
        // The invocation ID of a platform message is its webhook-id header, which is the one the signature covers.
        $isIdentified = Format::isInvocationId($webhookId) && ($carried['invocationId'] ?? null) === $webhookId;

        return match ($verb) {
            self::WAKE => $isAddressed && $isIdentified && Format::isRunId($runId) && self::isAttempt($attempt),
            self::INSPECT => $isAddressed && (!array_key_exists('runId', $carried) || Format::isRunId($runId)),
            // The platform abandons only a run a snapshot named, under the attempt that snapshot showed.
            self::ABANDON => $isAddressed && Format::isRunId($runId) && self::isAttempt($attempt),
            // A ping and a sync carry nothing.
            self::PING, self::SYNC => true,
            default => false,
        };
    }

    protected static function isAttempt(mixed $value): bool
    {
        return is_int($value) && $value >= 1;
    }
}
