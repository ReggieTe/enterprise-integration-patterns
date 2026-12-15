<?php

declare(strict_types=1);

namespace Eip\Webhook;

use Eip\Clock\Clock;
use Eip\Idempotency\IdempotencyConflict;
use Eip\Idempotency\IdempotentExecutor;
use Eip\Observability\Telemetry;
use Eip\Retry\DeadLetter;
use Eip\Retry\DeadLetterStore;
use Eip\Retry\Message;
use Eip\Retry\PermanentFailure;

/**
 * Receives signed webhooks (payment provider, commerce platform, ERP) and runs each event once.
 *
 * | Situation                              | Status | Why                                             |
 * |----------------------------------------|--------|-------------------------------------------------|
 * | Bad or missing signature, stale time   | 401    | Not from the provider; never processed          |
 * | Body isn't JSON / no id or type        | 400    | Malformed; retrying won't help                  |
 * | Event type we don't handle             | 200    | Acknowledge so the provider stops resending     |
 * | Processed now                          | 200    |                                                 |
 * | Already processed (provider retry)     | 200    | Stored result replayed, handler not run again   |
 * | Same event still being processed       | 409    | Provider retries later                          |
 * | Same event id, different body          | 422    | Suspicious; logged, not processed               |
 * | Handler failed permanently             | 200    | Dead-lettered for a person; resending won't fix |
 * | Handler failed transiently             | 503    | Provider retries with its own backoff           |
 */
final class WebhookReceiver
{
    /** @param array<string, callable(Message): array<string, mixed>> $handlers event type => handler */
    public function __construct(
        private readonly SignatureVerifier $verifier,
        private readonly IdempotentExecutor $idempotency,
        private readonly array $handlers,
        private readonly DeadLetterStore $deadLetters,
        private readonly Clock $clock,
        private readonly Telemetry $telemetry,
    ) {
    }

    public function receive(string $rawBody, ?string $signature, ?string $correlationId = null): WebhookResponse
    {
        try {
            $this->verifier->verify($signature ?? '', $rawBody);
        } catch (InvalidSignature $e) {
            $this->telemetry->event('warning', 'webhook.rejected', ['reason' => $e->getMessage()]);
            $this->telemetry->increment('webhooks_total', ['result' => 'rejected']);

            return new WebhookResponse(401, ['error' => 'invalid_signature']);
        }

        try {
            $event = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new WebhookResponse(400, ['error' => 'invalid_json']);
        }
        if (!is_array($event) || !is_string($event['id'] ?? null) || !is_string($event['type'] ?? null)) {
            return new WebhookResponse(400, ['error' => 'missing_id_or_type']);
        }

        $id = $event['id'];
        $type = $event['type'];
        $correlationId ??= $id;
        $context = ['event_id' => $id, 'type' => $type, 'correlation_id' => $correlationId];
        $handler = $this->handlers[$type] ?? null;
        if ($handler === null) {
            $this->telemetry->increment('webhooks_total', ['result' => 'ignored']);

            return new WebhookResponse(200, ['status' => 'ignored', 'event_id' => $id]);
        }

        $message = new Message($id, $type, $event['data'] ?? [], $correlationId);
        try {
            $run = $this->idempotency->execute(
                'webhook:' . $id,
                IdempotentExecutor::fingerprint($event),
                function () use ($handler, $message, $context): array {
                    try {
                        return ['status' => 'processed'] + $handler($message);
                    } catch (PermanentFailure $e) {
                        $this->deadLetters->put(new DeadLetter($message, 'permanent_failure', $e->getMessage(), $this->clock->now()));
                        $this->telemetry->event('error', 'webhook.dead_lettered', $context + ['error' => $e->getMessage()]);

                        return ['status' => 'dead_lettered'];
                    }
                },
            );
        } catch (IdempotencyConflict $e) {
            $inProgress = $e->inProgress;
            $this->telemetry->event('warning', 'webhook.conflict', $context + ['error' => $e->getMessage()]);

            return $inProgress
                ? new WebhookResponse(409, ['error' => 'in_progress'], ['Retry-After' => '30'])
                : new WebhookResponse(422, ['error' => 'event_id_reused']);
        } catch (\Throwable $e) {
            $this->telemetry->event('warning', 'webhook.failed', $context + ['error' => $e->getMessage()]);
            $this->telemetry->increment('webhooks_total', ['result' => 'failed']);

            return new WebhookResponse(503, ['error' => 'temporarily_unavailable'], ['Retry-After' => '60']);
        }

        $status = $run['replayed'] ? 'duplicate' : (string) $run['result']['status'];
        $this->telemetry->event('info', 'webhook.' . $status, $context);
        $this->telemetry->increment('webhooks_total', ['result' => $status]);
        $body = ['status' => $status, 'event_id' => $id];
        foreach ($run['result'] as $k => $v) {
            if ($k !== 'status' && is_scalar($v)) {
                $body[$k] = $v;
            }
        }

        return new WebhookResponse(200, $body);
    }
}
