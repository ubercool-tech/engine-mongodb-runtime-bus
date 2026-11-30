<?php

declare(strict_types=1);

namespace Engine\RuntimeBus\MongoDB;

use DateMalformedStringException;
use DateTimeImmutable;
use Engine\Core\Collection\Exception\CollectionIntegrityException;
use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\MongoDB\MongoDBClient;
use Engine\RuntimeBus\Contract\Message\RuntimeBusDispatchedMessageInterface;
use Engine\RuntimeBus\Contract\Message\RuntimeBusMessageInterface;
use Engine\RuntimeBus\Contract\Repository\RuntimeBusChannelRepositoryInterface;
use Engine\RuntimeBus\Criteria\RuntimeBusConsumeCriteria;
use Engine\RuntimeBus\Enum\RuntimeBusDispatchedMessageStatusEnum;
use Engine\RuntimeBus\RuntimeBusDispatchedMessageInterfaceCollection;
use Engine\RuntimeBus\Exception\RuntimeBusException;
use Engine\RuntimeBus\Message\RuntimeBusDispatchedMessage;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\Exception;

class MongoRuntimeBusChannelRepository implements RuntimeBusChannelRepositoryInterface
{
    public function __construct(
        private string $storageCollectionName,
        private MongoDBClient $storage,
    )
    {
    }

    /**
     * @throws CoreDatabaseException
     */
    public function save(
        RuntimeBusDispatchedMessageInterface $message,
    ): RuntimeBusDispatchedMessageInterface
    {
        if ($message->getId() !== '') {
            $this->storage->update(
                dataStorageName: $this->storageCollectionName,
                values: $this->toDocument($message),
                condition: [
                    '_id' => new ObjectId($message->getId()),
                ],
                additionalParams: [
                    'upsert' => false,
                ],
                trackChange: false,
            );

            return $message;
        }

        $id = $this->storage->insert(
            dataStorageName: $this->storageCollectionName,
            values: $this->toDocument($message),
        );

        return new RuntimeBusDispatchedMessage(
            id: (string) $id,
            message: $message->getMessage(),
            channelName: $message->getChannelName(),
            dispatchedAt: $message->getDispatchedAt(),
            availableAt: $message->getAvailableAt(),
            touchedAt: $message->getTouchedAt(),
            consumedAt: $message->getConsumedAt(),
            status: $message->getStatus(),
            attemptCount: $message->getAttemptCount(),
            retryMaxAttempts: $message->getRetryMaxAttempts(),
            retryDelaySeconds: $message->getRetryDelaySeconds(),
            lastErrorMessage: $message->getLastErrorMessage(),
        );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function saveIfUnchanged(
        RuntimeBusDispatchedMessageInterface $expected,
        RuntimeBusDispatchedMessageInterface $updated,
    ): bool
    {
        return $this->storage->update(
            dataStorageName: $this->storageCollectionName,
            values: $this->toDocument($updated),
            condition: [
                '_id' => new ObjectId($expected->getId()),
                'status' => $expected->getStatus()->value,
                'attemptCount' => $expected->getAttemptCount(),
            ],
            additionalParams: ['upsert' => false],
        );
    }

    /**
     * @throws CoreDatabaseException
     * @throws RuntimeBusException
     * @throws Exception
     * @throws CollectionIntegrityException
     * @throws DateMalformedStringException
     */
    public function findByCriteria(
        RuntimeBusConsumeCriteria $criteria,
        ?DateTimeImmutable $processingStartedBefore = null,
    ): RuntimeBusDispatchedMessageInterfaceCollection
    {
        $condition = [
            'status' => [
                '$in' => [
                    RuntimeBusDispatchedMessageStatusEnum::pending->value,
                    RuntimeBusDispatchedMessageStatusEnum::retryScheduled->value,
                ],
            ],
            'availableAt' => [
                '$lte' => new UTCDateTime(),
            ],
        ];

        if ($processingStartedBefore !== null) {
            $condition = [
                '$or' => [
                    $condition,
                    [
                        'status' => RuntimeBusDispatchedMessageStatusEnum::processing->value,
                        'touchedAt' => ['$lte' => $this->toMongoDate($processingStartedBefore)],
                    ],
                ],
            ];
        }

        if ($criteria->channelName !== null) {
            $condition['channelName'] = (string) $criteria->channelName;
        }

        if ($criteria->messageClassName !== null) {
            $condition['messageClassName'] = (string) $criteria->messageClassName;
        }

        $documents = $this->storage->select(
            dataStorageName: $this->storageCollectionName,
            condition: $condition,
            sort: [
                'availableAt' => 1,
                '_id' => 1,
            ],
            limit: $criteria->limit,
        );

        $messages = [];

        foreach ($documents as $document) {
            $messages[] = $this->fromDocument($document);
        }

        return new RuntimeBusDispatchedMessageInterfaceCollection(...$messages);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function delete(
        RuntimeBusDispatchedMessageInterface $message,
    ): void
    {
        $this->storage->delete(
            dataStorageName: $this->storageCollectionName,
            condition: [
                '_id' => new ObjectId($message->getId()),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toDocument(RuntimeBusDispatchedMessageInterface $message): array
    {
        return [
            'channelName' => (string) $message->getChannelName(),
            'messageClassName' => $message->getMessage()::class,
            'concurrencyKey' => $message->getMessage()->getConcurrencyKey(),
            'payload' => $message->getMessage()->toArray(),
            'status' => $message->getStatus()->value,
            'attemptCount' => $message->getAttemptCount(),
            'retryMaxAttempts' => $message->getRetryMaxAttempts(),
            'retryDelaySeconds' => $message->getRetryDelaySeconds(),
            'lastErrorMessage' => $message->getLastErrorMessage(),
            'dispatchedAt' => $this->toMongoDate($message->getDispatchedAt()),
            'availableAt' => $this->toMongoDate(
                $message->getAvailableAt() ?? $message->getDispatchedAt(),
            ),
            'touchedAt' => $this->toNullableMongoDate($message->getTouchedAt()),
            'consumedAt' => $this->toNullableMongoDate($message->getConsumedAt()),
        ];
    }

    /**
     * @param array<string, mixed> $document
     *
     * @throws RuntimeBusException|DateMalformedStringException
     */
    private function fromDocument(array $document): RuntimeBusDispatchedMessageInterface
    {
        $messageClassName = (string) $document['messageClassName'];

        if (!is_a($messageClassName, RuntimeBusMessageInterface::class, true)) {
            throw new RuntimeBusException(
                message: 'Runtime bus persisted message class is invalid.',
                sourceClass: self::class,
                context: [
                    'messageClassName' => $messageClassName,
                ],
            );
        }

        if (!is_array($document['payload'] ?? null)) {
            throw new RuntimeBusException(
                message: 'Runtime bus persisted message payload is invalid.',
                sourceClass: self::class,
                context: [
                    'id' => $document['_id'] ?? null,
                ],
            );
        }

        return new RuntimeBusDispatchedMessage(
            id: (string) $document['_id'],
            message: $messageClassName::buildFromArray($document['payload']),
            channelName: (string) $document['channelName'],
            dispatchedAt: $this->fromMongoDate($document['dispatchedAt']),
            availableAt: $this->fromMongoDate($document['availableAt']),
            touchedAt: $this->fromNullableMongoDate($document['touchedAt'] ?? null),
            consumedAt: $this->fromNullableMongoDate($document['consumedAt'] ?? null),
            status: RuntimeBusDispatchedMessageStatusEnum::from((string) $document['status']),
            attemptCount: (int) $document['attemptCount'],
            retryMaxAttempts: (int) ($document['retryMaxAttempts'] ?? 3),
            retryDelaySeconds: (int) ($document['retryDelaySeconds'] ?? 60),
            lastErrorMessage: $document['lastErrorMessage'] === null
                ? null
                : (string) $document['lastErrorMessage'],
        );
    }

    private function toMongoDate(DateTimeImmutable $date): UTCDateTime
    {
        return new UTCDateTime($date->getTimestamp() * 1000);
    }

    private function toNullableMongoDate(?DateTimeImmutable $date): ?UTCDateTime
    {
        if ($date === null) {
            return null;
        }

        return $this->toMongoDate($date);
    }

    /**
     * @throws DateMalformedStringException
     */
    private function fromMongoDate(mixed $date): DateTimeImmutable
    {
        if ($date instanceof UTCDateTime) {
            return new DateTimeImmutable($date->toDateTime()->format(DATE_ATOM));
        }

        return new DateTimeImmutable((string) $date);
    }

    /**
     * @throws DateMalformedStringException
     */
    private function fromNullableMongoDate(mixed $date): ?DateTimeImmutable
    {
        if ($date === null || $date === '') {
            return null;
        }

        return $this->fromMongoDate($date);
    }
}
