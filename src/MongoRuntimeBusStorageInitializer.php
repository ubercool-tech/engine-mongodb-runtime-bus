<?php

declare(strict_types=1);

namespace Engine\RuntimeBus\MongoDB;

use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\MongoDB\MongoDBClient;
use Engine\RuntimeBus\Contract\Storage\RuntimeBusStorageInitializerInterface;

class MongoRuntimeBusStorageInitializer implements RuntimeBusStorageInitializerInterface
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
    public function isInitialized(): bool
    {
        return $this->storage->isDataStorageExists($this->storageCollectionName);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function initialize(): void
    {
        if ($this->isInitialized()) {
            return;
        }

        $this->storage->createDataStorage($this->storageCollectionName);

        $this->storage->createIndex(
            dataStorageName: $this->storageCollectionName,
            keys: [
                'status' => 1,
                'availableAt' => 1,
            ],
            options: [
                'name' => 'runtime_bus_available_idx',
            ],
        );

        $this->storage->createIndex(
            dataStorageName: $this->storageCollectionName,
            keys: [
                'messageClassName' => 1,
            ],
            options: [
                'name' => 'runtime_bus_message_idx',
            ],
        );

        $this->storage->createIndex(
            dataStorageName: $this->storageCollectionName,
            keys: [
                'channelName' => 1,
            ],
            options: [
                'name' => 'runtime_bus_channel_idx',
            ],
        );

        $this->storage->createIndex(
            dataStorageName: $this->storageCollectionName,
            keys: [
                'concurrencyKey' => 1,
            ],
            options: [
                'name' => 'runtime_bus_concurrency_idx',
            ],
        );
    }
}
