<?php

declare(strict_types=1);

namespace Eip\Symfony;

use Eip\Webhook\WebhookReceiver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Symfony adapter for WebhookReceiver. Register it as a controller, for example:
 *
 *   # config/routes.yaml
 *   commerce_webhook:
 *     path: /webhooks/commerce
 *     methods: [POST]
 *     controller: Eip\Symfony\WebhookController
 *
 * It reads the raw body: the signature covers the exact bytes the provider sent.
 */
final class WebhookController
{
    public function __construct(
        private readonly WebhookReceiver $receiver,
        private readonly string $signatureHeader = 'Webhook-Signature',
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $correlationId = $request->headers->get('X-Correlation-Id');
        if ($correlationId !== null && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $correlationId) !== 1) {
            $correlationId = null; // never echo untrusted header values into logs as-is
        }

        $result = $this->receiver->receive(
            $request->getContent(),
            $request->headers->get($this->signatureHeader),
            $correlationId,
        );

        return new JsonResponse($result->body, $result->status, $result->headers);
    }
}
