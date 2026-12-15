<?php

declare(strict_types=1);

namespace Eip\Tests;

use Eip\Clock\FixedClock;
use Eip\Idempotency\IdempotentExecutor;
use Eip\Idempotency\InMemoryIdempotencyStore;
use Eip\Observability\InMemoryTelemetry;
use Eip\Retry\InMemoryDeadLetterStore;
use Eip\Retry\RetryingProcessor;
use Eip\Retry\RetryPolicy;
use Eip\Symfony\WebhookController;
use Eip\Sync\InMemoryErp;
use Eip\Sync\OrderMapper;
use Eip\Sync\OrderSyncHandler;
use Eip\Webhook\SignatureVerifier;
use Eip\Webhook\WebhookReceiver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** The whole integration wired with in-memory adapters: commerce webhook -> order sync -> ERP. */
final class Harness
{
    public const SECRET = 'whsec_test_only';

    public readonly FixedClock $clock;
    public readonly InMemoryErp $erp;
    public readonly InMemoryDeadLetterStore $deadLetters;
    public readonly InMemoryTelemetry $telemetry;
    public readonly OrderSyncHandler $sync;
    public readonly RetryingProcessor $processor;
    public readonly WebhookController $controller;

    public function __construct()
    {
        $this->clock = new FixedClock('2026-03-02T09:15:05Z');
        $this->erp = new InMemoryErp();
        $this->deadLetters = new InMemoryDeadLetterStore();
        $this->telemetry = new InMemoryTelemetry();
        $idempotency = new IdempotentExecutor(new InMemoryIdempotencyStore(), $this->clock);
        $this->sync = new OrderSyncHandler(new OrderMapper(), $this->erp, $idempotency);
        $policy = new RetryPolicy(maxAttempts: 5, baseDelaySeconds: 2, maxDelaySeconds: 60, random: static fn (int $a, int $b): int => $b);
        $this->processor = new RetryingProcessor($policy, $this->deadLetters, $this->clock, $this->telemetry);
        $receiver = new WebhookReceiver(
            new SignatureVerifier([self::SECRET], $this->clock),
            $idempotency,
            ['order.placed' => $this->sync],
            $this->deadLetters,
            $this->clock,
            $this->telemetry,
        );
        $this->controller = new WebhookController($receiver);
    }

    public function post(string $body, ?string $signature = null, string $secret = self::SECRET): JsonResponse
    {
        $request = Request::create('/webhooks/commerce', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        $request->headers->set('Webhook-Signature', $signature ?? SignatureVerifier::sign($secret, $this->clock->now()->getTimestamp(), $body));

        return ($this->controller)($request);
    }

    /** @return array<string, mixed> */
    public static function body(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
