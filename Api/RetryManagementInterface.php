<?php

namespace MageOS\AsyncEvents\Api;

use CloudEvents\V1\CloudEventImmutable;

interface RetryManagementInterface
{
    /**
     * Schedule the first retry for a failed delivery.
     *
     * @param int $subscriptionId
     * @param CloudEventImmutable $event
     * @param string $uuid
     * @return void
     */
    public function init(int $subscriptionId, CloudEventImmutable $event, string $uuid): void;

    /**
     * Schedule the next attempt using the supplied delay or the default backoff.
     *
     * @param int $deathCount
     * @param int $subscriptionId
     * @param CloudEventImmutable $event
     * @param string $uuid
     * @param int|null $backoff Delay in seconds.
     * @return void
     */
    public function place(
        int $deathCount,
        int $subscriptionId,
        CloudEventImmutable $event,
        string $uuid,
        ?int $backoff
    ): void;

    /**
     * Send an event to the dead-letter queue when retries are exhausted.
     *
     * @param int $subscriptionId
     * @param CloudEventImmutable $event
     * @return void
     */
    public function kill(int $subscriptionId, CloudEventImmutable $event): void;
}
