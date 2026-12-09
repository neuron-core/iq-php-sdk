<?php

declare(strict_types=1);

namespace NeuronCore\IQ\Tests\Orchestration\Endpoint\Requests;

use Closure;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\HttpClient\HttpResponse;
use NeuronAI\Testing\FakeAIProvider;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use NeuronAI\Workflow\Workflow;
use NeuronCore\IQ\Tests\Stub\Flows\SupportAgent;
use NeuronCore\IQ\Tests\Stub\Requests\FailingQueue;
use NeuronCore\IQ\Tests\Stub\Requests\UnencodableRunWorkflow;
use NeuronCore\IQ\Tests\Stub\Units\RecordingPersistence;
use NeuronCore\IQ\Tests\Stub\WaitingWorkflow;
use NeuronCore\IQ\Tests\Support\Requests\RequestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function time;

/**
 * The table of statuses and codes of the wire protocol, row by row: each
 * status with each of its codes, reached the way the table says.
 */
class StatusTableTest extends RequestTestCase
{
    protected const THREAD_ID = 'thread:42';

    /**
     * @param Closure(self): HttpResponse $reach
     */
    #[DataProvider('rowsOfTheTable')]
    public function test_the_endpoint_answers_the_status_and_the_code_of_the_table(string $backend, Closure $reach, int $status, ?string $code): void
    {
        $this->shop($backend);

        $answer = $reach($this);

        self::assertSame([$status, $code], [$answer->statusCode, self::fieldsOf($answer)['code'] ?? null]);
    }

    /**
     * @return array<string, array<int, mixed>> the backend, what the platform does, the status and the code it is answered
     */
    public static function rowsOfTheTable(): array
    {
        return self::onEveryBackend([
            '202 for a wake that is verified and valid' => [static fn (self $table): HttpResponse => $table->deliver($table->wake(attempt: 1)), 202, null],
            '200 for an inspect' => [static fn (self $table): HttpResponse => $table->deliver($table->inspect(self::RUN_ID)), 200, null],
            '200 for a ping' => [static fn (self $table): HttpResponse => $table->post(self::PING), 200, null],
            '200 for a sync the platform asks for' => [
                static function (self $table): HttpResponse {
                    $table->iq
                        ->setPersistence(static fn (): PersistenceInterface => new RecordingPersistence())
                        ->setEndpointUrl('https://shop.example.com/iq');

                    return $table->deliver(['verb' => 'sync']);
                },
                200,
                null,
            ],
            '200 for an abandon of a start that is still in the queue' => [
                static function (self $table): HttpResponse {
                    $table->queueStart();

                    return $table->deliver($table->abandon());
                },
                200,
                null,
            ],
            '400 invalid_request for a malformed message' => [
                static fn (self $table): HttpResponse => $table->deliver($table->wake(1, ['workflowId' => '__order'])),
                400,
                'invalid_request',
            ],
            '400 invalid_request for an unknown verb' => [
                static fn (self $table): HttpResponse => $table->deliver(['verb' => 'retire'] + $table->wake(attempt: 1)),
                400,
                'invalid_request',
            ],
            '400 invalid_request for a start, which the platform never sends' => [
                static fn (self $table): HttpResponse => $table->deliver(['verb' => 'start', 'expiresAt' => time() + 900] + $table->wake(attempt: 1)),
                400,
                'invalid_request',
            ],
            '400 invalid_request for an abandon without an attempt' => [
                static function (self $table): HttpResponse {
                    $abandon = $table->abandon();
                    unset($abandon['attempt']);

                    return $table->deliver($abandon);
                },
                400,
                'invalid_request',
            ],
            '400 invalid_request for an inspect that names another definition than the one that started the run' => [
                static fn (self $table): HttpResponse => $table->deliver($table->underAnotherDefinition($table->inspect(self::RUN_ID))),
                400,
                'invalid_request',
            ],
            '400 invalid_request for an abandon that names another definition than the one that started the run' => [
                static fn (self $table): HttpResponse => $table->deliver($table->underAnotherDefinition($table->abandon(self::RUN_ID, attempt: 1))),
                400,
                'invalid_request',
            ],
            '400 unsupported_protocol for another protocol' => [
                static fn (self $table): HttpResponse => $table->deliver(['protocol' => 2] + $table->wake(attempt: 1)),
                400,
                'unsupported_protocol',
            ],
            '405 invalid_request for a request that is not a POST' => [
                static fn (self $table): HttpResponse => $table->post(self::PING, method: 'GET'),
                405,
                'invalid_request',
            ],
            '401 invalid_signature for a signature of another key' => [
                static function (self $table): HttpResponse {
                    $timestamp = (string) time();

                    return $table->post(self::PING, [
                        'webhook-id' => self::WEBHOOK_ID,
                        'webhook-timestamp' => $timestamp,
                        'webhook-signature' => self::signature('a key the platform never held', self::WEBHOOK_ID, $timestamp, self::PING),
                    ]);
                },
                401,
                'invalid_signature',
            ],
            '404 unknown_definition for a definition this deployment lacks' => [
                static fn (self $table): HttpResponse => $table->deliver($table->wake(1, ['definition' => 'nightly-reconciliation'])),
                404,
                'unknown_definition',
            ],
            '404 unknown_version for a version this deployment lacks' => [
                static fn (self $table): HttpResponse => $table->deliver($table->wake(1, ['runId' => '2-0192f3a8'])),
                404,
                'unknown_version',
            ],
            '409 with a refusal of Neuron for an abandon the state of the run refuses' => [
                static function (self $table): HttpResponse {
                    $table->orderWaitingForPayment();

                    return $table->deliver($table->abandon(self::RUN_ID, attempt: 7));
                },
                409,
                'stale_attempt',
            ],
            '409 stale_run for an abandon whose run ID was already in the ledger while no run holds the workflow ID' => [
                static function (self $table): HttpResponse {
                    $table->deliver($table->abandon());

                    return $table->deliver($table->abandon());
                },
                409,
                'stale_run',
            ],
            '409 abandon_refused for an abandon the guard of an agent refuses' => [
                static fn (self $table): HttpResponse => $table->deliver(
                    ['definition' => 'support-agent', 'workflowId' => self::THREAD_ID] + $table->abandon($table->turnWaitingForAnApproval(), attempt: 1),
                ),
                409,
                'abandon_refused',
            ],
            '409 sync_refused for a sync the deployment could not publish' => [
                static fn (self $table): HttpResponse => $table->deliver(['verb' => 'sync']),
                409,
                'sync_refused',
            ],
            '503 dispatch_failed when the queue fails' => [
                static function (self $table): HttpResponse {
                    $table->iq->setDispatcher(new FailingQueue(new RuntimeException('The queue is down.')));

                    return $table->deliver($table->wake(attempt: 1));
                },
                503,
                'dispatch_failed',
            ],
            '503 unavailable when the store fails during an abandon' => [
                static function (self $table): HttpResponse {
                    $table->failTheStore();

                    return $table->deliver($table->abandon());
                },
                503,
                'unavailable',
            ],
            '500 internal_error for anything else that is thrown' => [
                static function (self $table): HttpResponse {
                    $table->iq->register(self::DEFINITION, static fn (): Workflow => new UnencodableRunWorkflow());

                    return $table->deliver($table->inspect());
                },
                500,
                'internal_error',
            ],
        ]);
    }

    /**
     * The application started the order and a worker ran its first segment: attempt 1 waits for a payment.
     */
    protected function orderWaitingForPayment(): void
    {
        $this->queueStart();
        $this->work();
    }

    /**
     * The order waits for a payment, and the platform asks about it under "nightly-reconciliation", which this
     * deployment registers too.
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    protected function underAnotherDefinition(array $message): array
    {
        $executions = $this->bench->executions;
        $this->iq->register('nightly-reconciliation', static fn (): Workflow => new WaitingWorkflow($executions));
        $this->orderWaitingForPayment();

        return ['definition' => 'nightly-reconciliation'] + $message;
    }

    /**
     * A chat turn stopped at the approval of a tool call: the conversation ends on a call nobody answered.
     *
     * @return string the run ID
     */
    protected function turnWaitingForAnApproval(): string
    {
        $executions = $this->bench->executions;
        $conversations = new InMemoryMessageStore();
        $provider = new FakeAIProvider(new ToolCallMessage(null, [new ToolCall('refund', 'call_refund_1', ['iban' => 'IT60X0542811101000000123456'])]));
        $this->iq->register('support-agent', static fn (): Agent => new SupportAgent($provider, $conversations, $executions));

        return (string) $this->iq->workflow('support-agent', self::THREAD_ID)->start(new UserMessage('Refund order 123.'))->run()->getRunId();
    }
}
