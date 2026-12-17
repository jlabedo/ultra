<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\AsyncRetryPolicy;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Handler\MessageHandlerInterface;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling\Tests\Support\QueueMessage;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\Time\Duration;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

#[CoversClass(QueueWorker::class)]
final class QueueWorkerTest extends QueueTestCase
{
    public function test_standalone_queue_extension_consumes_without_a_message_router(): void
    {
        $container = new ContainerBuilder();
        new UnitOfWorkExtension()->build($container);
        new QueueExtension()->build($container);
        $container->getDefinition(UnitOfWork::class)->setPublic(true);
        $container->setAlias('test.sender', AsyncMessageSender::class)->setPublic(true);
        $container
            ->register('handler', MessageHandlerInterface::class)
            ->addTag(TagNames::ASYNC_HANDLER, ['route' => 'test.route'])
            ->setSynthetic(true)
            ->setPublic(true);
        $container->register('test.route', MessageHandlerInterface::class)->setSynthetic(true)->setPublic(true);
        $container->compile();
        $unrelated = $this->createMock(MessageHandlerInterface::class);
        $unrelated->expects(self::never())->method('__invoke');
        $container->set('test.route', $unrelated);
        $handler = $this->createMock(MessageHandlerInterface::class);
        $unit = $container->get(UnitOfWork::class);
        $handler
            ->expects(self::once())
            ->method('__invoke')
            ->willReturnCallback(static function () use ($unit): void {
                self::assertTrue($unit->isActive());
            });
        $container->set('handler', $handler);
        $unit->run(fn() => $container->get('test.sender')->enqueue($this->envelope('standalone')));
        self::assertSame(1, $container->get(QueueWorker::class)->drain('default'));
        self::assertFalse($unit->isActive());
    }

    #[DataProvider('backends')]
    public function test_worker_reserves_by_insertion_order_across_selected_queues(string $backend): void
    {
        $f = $this->fixture($backend);
        $first = $f->namedQueue('first');
        $second = $f->namedQueue('second');
        $first->enqueue($this->envelope('delayed'), new AsyncEnqueueOptions(delay: Duration::seconds(10)));
        $f->queue->enqueue($this->envelope('unselected'));
        $second->enqueue($this->envelope('produce'));
        $second->enqueue($this->envelope('next'));
        $first->enqueue($this->envelope('later'));

        $handled = [];
        $handler = $this->createStub(MessageHandlerInterface::class);
        $handler
            ->method('__invoke')
            ->willReturnCallback(function (QueueMessage $message) use (&$handled, $first): void {
                $handled[] = $message->value;
                if ('produce' === $message->value) {
                    $first->enqueue($this->envelope('follow-up'));
                }
            });
        $handlers = new Container();
        $handlers->set('test.route', $handler);
        $worker = new QueueWorker($f->queue, $handlers, new UnitOfWork([]));
        self::assertTrue($worker->processOne('first', 'second'));
        self::assertSame(['produce'], $handled);
        self::assertSame(3, $worker->drain('first', 'second', 'second'));
        self::assertSame(['produce', 'next', 'later', 'follow-up'], $handled);
        self::assertFalse($worker->processOne('first', 'second'));

        $f->clock->sleep(Duration::seconds(10));
        self::assertSame(2, $worker->drain());
        self::assertSame(['delayed', 'unselected'], array_slice($handled, -2));
    }

    #[DataProvider('backends')]
    public function test_a_shared_receiver_uses_the_originating_queues_retry_policy(string $backend): void
    {
        $f = $this->fixture($backend);
        $sender = $f->namedQueue('emails', new AsyncRetryPolicy(2, Duration::seconds(10)));
        $id = $sender->enqueue($this->envelope('retry'));
        $delivery = $f->queue->reserve();
        self::assertNotNull($delivery);
        self::assertSame('emails', $delivery->queueName);
        $f->queue->release($delivery, reason: new \RuntimeException('failed'));
        self::assertNull($f->queue->reserve());
        $f->clock->sleep(Duration::seconds(10));
        $retry = $f->queue->reserve(queues: ['emails']);
        self::assertNotNull($retry);
        $f->queue->release($retry);
        self::assertNull($f->queue->inspectFailed($id));
        self::assertSame(2, $sender->inspectFailed($id)?->attempts);
        self::assertTrue($sender->replayFailed($id));
        self::assertSame($id->value, $f->queue->reserve()?->messageId->value);
    }
}
