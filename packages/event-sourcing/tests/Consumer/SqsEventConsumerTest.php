<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Tests\Consumer;

use Aws\Result;
use Aws\Sqs\SqsClient;
use DateTimeImmutable;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Consumer\DomainEventHandler;
use Futsal\EventSourcing\Consumer\SqsEventConsumer;
use Futsal\EventSourcing\Versioning\EventUpcaster;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

if (! interface_exists(LoggerInterface::class)) {
    require_once __DIR__.'/../Support/LoggerInterface.php';
}

final class SqsEventConsumerTest extends TestCase
{
    public function test_consume_upcasts_decoded_envelope_before_dispatch(): void
    {
        $event = new EventEnvelope(
            eventId: '11111111-1111-4111-8111-111111111111',
            eventType: 'team.created',
            eventVersion: 0,
            aggregateType: 'team',
            aggregateId: '44444444-4444-4444-8444-444444444444',
            aggregateVersion: 1,
            payload: ['name' => 'Tigers'],
            metadata: [],
            occurredAt: new DateTimeImmutable('2026-11-29T10:00:00+00:00'),
            producer: 'team-service',
        );

        $sqs = new class(json_encode($event->toArray(), JSON_THROW_ON_ERROR)) extends SqsClient
        {
            public array $deleted = [];

            public function __construct(private readonly string $body) {}

            public function receiveMessage(array $args): Result
            {
                return new Result([
                    'Messages' => [[
                        'Body' => $this->body,
                        'ReceiptHandle' => 'receipt-1',
                        'MessageId' => 'msg-1',
                    ]],
                ]);
            }

            public function deleteMessage(array $args): Result
            {
                $this->deleted[] = $args;

                return new Result([]);
            }
        };

        $handler = new class implements DomainEventHandler
        {
            public ?EventEnvelope $received = null;

            public function handle(EventEnvelope $event): void
            {
                $this->received = $event;
            }
        };

        $registry = new EventUpcasterRegistry;
        $registry->register(new class implements EventUpcaster
        {
            public function supports(EventEnvelope $event): bool
            {
                return $event->eventType === 'team.created' && $event->eventVersion === 0;
            }

            public function upcast(EventEnvelope $event): EventEnvelope
            {
                return new EventEnvelope(
                    eventId: $event->eventId,
                    eventType: $event->eventType,
                    eventVersion: 1,
                    aggregateType: $event->aggregateType,
                    aggregateId: $event->aggregateId,
                    aggregateVersion: $event->aggregateVersion,
                    payload: [...$event->payload, 'display_name' => $event->payload['name']],
                    metadata: $event->metadata,
                    occurredAt: $event->occurredAt,
                    producer: $event->producer,
                );
            }
        });

        $consumer = new SqsEventConsumer($sqs, new NullLogger, $registry);

        $this->assertSame(1, $consumer->consume('queue-url', $handler));
        $this->assertNotNull($handler->received);
        $this->assertSame(1, $handler->received->eventVersion);
        $this->assertSame('Tigers', $handler->received->payload['display_name']);
        $this->assertCount(1, $sqs->deleted);
    }
}
