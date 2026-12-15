<?php

declare(strict_types=1);

namespace Eip\Retry;

use Eip\Clock\Clock;
use Eip\Observability\Telemetry;

/**
 * Runs one attempt of a message's handler and decides what happens next:
 * delivered, retry later (with backoff), or dead-lettered.
 *
 * The queue itself (Messenger, SQS, RabbitMQ, a database table) is outside this class: it
 * redelivers the returned message at `retryAt`. That keeps the decision logic testable.
 */
final class RetryingProcessor
{
    public function __construct(
        private readonly RetryPolicy $policy,
        private readonly DeadLetterStore $deadLetters,
        private readonly Clock $clock,
        private readonly Telemetry $telemetry,
    ) {
    }

    /** @param callable(Message): array<string, mixed> $handler */
    public function process(Message $message, callable $handler): Outcome
    {
        $attempt = $message->nextAttempt();
        $context = ['message_id' => $attempt->id, 'type' => $attempt->type, 'correlation_id' => $attempt->correlationId, 'attempt' => $attempt->attempts];

        try {
            $result = $handler($attempt);
        } catch (PermanentFailure $e) {
            return $this->deadLetter($attempt, 'permanent_failure', $e, $context);
        } catch (\Throwable $e) {
            // Anything not known to be permanent is treated as transient, but only up to maxAttempts.
            if (!$this->policy->shouldRetry($attempt->attempts)) {
                return $this->deadLetter($attempt, 'retries_exhausted', $e, $context);
            }
            $delay = $this->policy->delayFor($attempt->attempts);
            $this->telemetry->event('warning', 'message.retry_scheduled', $context + ['delay_s' => $delay, 'error' => $e->getMessage()]);
            $this->telemetry->increment('messages_retried_total', ['type' => $attempt->type]);

            return Outcome::retryAt($attempt, $this->clock->now()->modify("+{$delay} seconds"));
        }

        $this->telemetry->event('info', 'message.delivered', $context);
        $this->telemetry->increment('messages_delivered_total', ['type' => $attempt->type]);

        return Outcome::delivered($attempt, $result);
    }

    /** @param array<string, scalar|null> $context */
    private function deadLetter(Message $message, string $reason, \Throwable $e, array $context): Outcome
    {
        $this->deadLetters->put(new DeadLetter($message, $reason, $e->getMessage(), $this->clock->now()));
        $this->telemetry->event('error', 'message.dead_lettered', $context + ['reason' => $reason, 'error' => $e->getMessage()]);
        $this->telemetry->increment('messages_dead_lettered_total', ['type' => $message->type, 'reason' => $reason]);

        return Outcome::deadLettered($message);
    }
}
