<?php

declare(strict_types=1);

namespace Futsal\EventSourcing\Consumer;

use Aws\Sqs\SqsClient;
use Futsal\Contracts\EventEnvelope;
use Futsal\EventSourcing\Versioning\EventUpcasterRegistry;
use Psr\Log\LoggerInterface;
use Throwable;

final class SqsEventConsumer
{
    public function __construct(
        private readonly SqsClient $sqs,
        private readonly LoggerInterface $logger,
        private readonly EventUpcasterRegistry $upcasters,
    ) {}

    public function consume(string $queueUrl, DomainEventHandler $handler, int $maxMessages = 10): int
    {
        $result = $this->sqs->receiveMessage([
            'QueueUrl' => $queueUrl,
            'MaxNumberOfMessages' => $maxMessages,
            'WaitTimeSeconds' => 20,
            'VisibilityTimeout' => 60,
        ]);

        $processed = 0;

        foreach ($result->get('Messages') ?? [] as $message) {
            try {
                $payload = json_decode((string) $message['Body'], true, 512, JSON_THROW_ON_ERROR);
                $handler->handle($this->upcasters->upcast(EventEnvelope::fromArray($payload)));

                $this->sqs->deleteMessage([
                    'QueueUrl' => $queueUrl,
                    'ReceiptHandle' => $message['ReceiptHandle'],
                ]);

                $processed++;
            } catch (Throwable $exception) {
                $this->logger->error('Domain event processing failed', [
                    'queue' => $queueUrl,
                    'message_id' => $message['MessageId'] ?? null,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $processed;
    }
}
