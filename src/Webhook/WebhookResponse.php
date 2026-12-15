<?php

declare(strict_types=1);

namespace Eip\Webhook;

/** Framework-neutral response; the Symfony controller turns it into a JsonResponse. */
final class WebhookResponse
{
    /**
     * @param array<string, scalar|null> $body
     * @param array<string, string> $headers
     */
    public function __construct(public readonly int $status, public readonly array $body, public readonly array $headers = [])
    {
    }
}
