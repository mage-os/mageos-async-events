<?php

declare(strict_types=1);

namespace MageOS\AsyncEvents\Test\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MageOS\AsyncEvents\Helper\QueueMetadataInterface;
use MageOS\AsyncEvents\Model\Config;
use MageOS\AsyncEvents\Service\AsyncEvent\HttpNotifier;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\ConsumerFactory;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\TestFramework\Fixture\AppIsolation;
use Magento\TestFramework\Fixture\Config as ConfigFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Amqp;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

#[AppIsolation(true)]
#[DataFixture('MageOS_AsyncEvents::Test/_files/http_async_events.php')]
class EventRetryTest extends TestCase
{
    /**
     * The trigger publisher and consumer must agree on both the database and AMQP transports.
     */
    public function testTriggerDelivery(): void
    {
        $this->publishAndConsume(new Response(200, [], 'delivered'));

        $logs = $this->getDeliveries();
        self::assertCount(1, $logs);
        self::assertSame(1, (int) $logs[0]['success']);
        self::assertSame('delivered', $logs[0]['response_data']);
    }

    /**
     * Delayed retries require RabbitMQ. Keep the queue and HTTP notifier real, replacing only the remote endpoint.
     */
    #[ConfigFixture('system/async_events/max_deaths', 3)]
    public function testRetry(): void
    {
        $objects = Bootstrap::getObjectManager();
        if (!$objects->get(DeploymentConfig::class)->get(Amqp::CONFIG_PATH_HOST)) {
            self::markTestSkipped('Delayed retries require RabbitMQ.');
        }

        $this->publishAndConsume(...array_fill(0, 4, new Response(503, ['Retry-After' => '1'], 'unavailable')));
        $consumer = $objects->get(ConsumerFactory::class)->get('event.retry.consumer');
        $deadline = microtime(true) + 20;
        do {
            usleep(100000);
            $consumer->process(1);
            $logs = $this->getDeliveries();
        } while (count($logs) < 4 && microtime(true) < $deadline);

        self::assertCount(4, $logs);
        self::assertCount(1, array_unique(array_column($logs, 'uuid')));
        self::assertSame(array_fill(0, 4, 'unavailable'), array_column($logs, 'response_data'));
    }

    /**
     * Run the configured consumer in this process so it sees the test event and the stub HTTP responses.
     *
     * @param Response ...$responses
     * @return void
     */
    private function publishAndConsume(Response ...$responses): void
    {
        $objects = Bootstrap::getObjectManager();
        $objects->addSharedInstance($objects->create(TestConfig::class), Config::class);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
        $objects->addSharedInstance($objects->create(HttpNotifier::class, ['client' => $client]), HttpNotifier::class);
        $objects->get(PublisherInterface::class)->publish(
            QueueMetadataInterface::EVENT_QUEUE,
            ['example.event', $objects->get(Json::class)->serialize(['countryId' => 'AU'])]
        );
        $objects->get(ConsumerFactory::class)->get('event.trigger.consumer')->process(1);
    }

    /**
     * Get the delivery attempts for the fixture subscription.
     *
     * @return array
     */
    private function getDeliveries(): array
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        return $connection->fetchAll(
            $connection->select()
                ->from($resource->getTableName('async_event_subscriber_log'), ['uuid', 'success', 'response_data'])
                ->where('subscription_id = ?', 1)
        );
    }
}
