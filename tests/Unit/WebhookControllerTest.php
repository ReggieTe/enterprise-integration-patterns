<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Sync\ErpUnavailable;
use Eip\Tests\Fixtures;
use Eip\Tests\Harness;
use PHPUnit\Framework\TestCase;

final class WebhookControllerTest extends TestCase
{
    private Harness $h;
    private string $body;

    protected function setUp(): void
    {
        $this->h = new Harness();
        $this->body = Fixtures::raw('examples/order-placed.json');
    }

    public function testProcessesASignedEvent(): void
    {
        $response = $this->h->post($this->body);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'processed', 'event_id' => 'evt_01JH8Z4K2M9Q', 'erp_document' => 'SO000001', 'external_reference' => '100004211', 'replayed' => false], Harness::body($response));
    }

    public function testRejectsABadSignatureWithoutProcessing(): void
    {
        $response = $this->h->post($this->body, secret: 'guessed');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(0, $this->h->erp->calls);
    }

    public function testRejectsAMissingSignature(): void
    {
        self::assertSame(401, $this->h->post($this->body, signature: '')->getStatusCode());
    }

    public function testRejectsMalformedJson(): void
    {
        self::assertSame(400, $this->h->post('{"id":')->getStatusCode());
        self::assertSame(400, $this->h->post('{"type":"order.placed"}')->getStatusCode());
    }

    public function testAcknowledgesEventTypesItDoesNotHandle(): void
    {
        $response = $this->h->post('{"id":"evt_x","type":"customer.updated"}');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ignored', Harness::body($response)['status']);
    }

    public function testReplaysDuplicatesWithoutCallingTheErpAgain(): void
    {
        $this->h->post($this->body);
        $response = $this->h->post($this->body);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('duplicate', Harness::body($response)['status']);
        self::assertSame('SO000001', Harness::body($response)['erp_document']);
        self::assertSame(1, $this->h->erp->calls);
    }

    public function testRefusesAReusedEventIdWithDifferentContent(): void
    {
        $this->h->post($this->body);
        $tampered = str_replace('"qty": 1', '"qty": 2', $this->body);

        self::assertSame(422, $this->h->post($tampered)->getStatusCode());
        self::assertSame(1, $this->h->erp->calls);
    }

    public function testAsksTheProviderToRetryWhenTheErpIsDown(): void
    {
        $this->h->erp->failNext(new ErpUnavailable('timeout'));

        $response = $this->h->post($this->body);
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('60', $response->headers->get('Retry-After'));

        self::assertSame('processed', Harness::body($this->h->post($this->body))['status']);
        self::assertCount(1, $this->h->erp->documents);
    }

    public function testDeadLettersAnOrderThatDoesNotAddUpAndStopsTheProviderRetrying(): void
    {
        $body = Fixtures::raw('examples/order-placed.invalid-totals.json');

        self::assertSame('dead_lettered', Harness::body($this->h->post($body))['status']);
        self::assertSame('duplicate', Harness::body($this->h->post($body))['status']);
        self::assertCount(1, $this->h->deadLetters->all(), 'the duplicate is not dead-lettered twice');
        self::assertSame(0, $this->h->erp->calls);
    }

    public function testDropsUnsafeCorrelationIds(): void
    {
        $request = \Symfony\Component\HttpFoundation\Request::create('/w', 'POST', content: $this->body);
        $request->headers->set('Webhook-Signature', \Eip\Webhook\SignatureVerifier::sign(Harness::SECRET, $this->h->clock->now()->getTimestamp(), $this->body));
        $request->headers->set('X-Correlation-Id', "abc\nINJECTED");
        ($this->h->controller)($request);

        self::assertSame('evt_01JH8Z4K2M9Q', $this->h->telemetry->events[array_key_last($this->h->telemetry->events)]['context']['correlation_id']);
    }
}
