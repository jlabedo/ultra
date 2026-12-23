<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncMessageId;
use Ultra\MessageHandling\Async\AsyncMessageReceiver;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\AsyncRetryPolicy;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Command\DeadLetterCommand;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling\Tests\Support\QueueFixture;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\MessageHandling_PostgresQueue\PostgresAsyncQueue;
use Ultra\Time\Duration;
use Ultra\UnitOfWork\UnitOfWorkExtension;

#[CoversClass(DeadLetterCommand::class)]
#[CoversClass(QueueExtension::class)]
final class DeadLetterCommandTest extends QueueTestCase
{
    #[DataProvider('backends')]
    public function test_list_cursor_survives_replay_and_show_inspects_the_selected_queue(string $backend): void
    {
        $f = $this->fixture($backend, new AsyncRetryPolicy(maxAttempts: 1));
        $named = $f->namedQueue('emails');
        $app = $this->console($f);
        $this->failDelivery($f->queue, 'default-id');
        $this->failDelivery($named, 'a');
        $this->failDelivery($named, 'b');
        $list = new CommandTester($app->find('ultra:queue:failed:list'));
        $list->execute([]);
        $list->assertCommandIsSuccessful();
        self::assertStringContainsString('default-id', $list->getDisplay());
        self::assertStringContainsString('failed <info>', $list->getDisplay());
        $options = ['--queue' => 'emails', '--format' => 'json'];
        $list->execute($options + ['--limit' => '1']);
        $page = $this->report($list);
        self::assertSame(['a'], array_column($page['messages'], 'id'));
        self::assertStringNotContainsString('private payload', $list->getDisplay());
        self::assertIsString($page['nextCursor']);

        $show = new CommandTester($app->find('ultra:queue:failed:show'));
        self::assertSame(Command::FAILURE, $show->execute(['id' => 'a']));
        $show->execute($options + ['id' => 'a']);
        $detail = $this->report($show);
        self::assertSame('failed <info>', $detail['failureMessage']);
        self::assertSame(1, $detail['attempts']);
        self::assertSame(['traceId' => 'trace-1'], $detail['envelope']['attributes']);
        self::assertStringContainsString('private payload', $show->getDisplay());
        self::assertStringContainsString('test.route', $show->getDisplay());

        $replay = new CommandTester($app->find('ultra:queue:failed:replay'));
        $replay->execute($options + ['id' => 'a']);
        self::assertSame('a', $this->report($replay)['replayed']);
        self::assertSame('a', $named->reserve()?->messageId->value);
        self::assertSame(Command::FAILURE, $replay->execute($options + ['id' => 'a']));
        $list->execute($options + ['--after' => $page['nextCursor']]);
        $next = $this->report($list);
        self::assertSame(['b'], array_column($next['messages'], 'id'));
        self::assertNull($next['nextCursor']);
        self::assertSame(1, $f->queue->countFailed());
    }

    #[DataProvider('backends')]
    public function test_discard_requires_confirmation_or_force_and_purge_previews_one_exclusive_batch(string $backend): void
    {
        $f = $this->fixture($backend, new AsyncRetryPolicy(maxAttempts: 1));
        $app = $this->console($f);
        foreach (['a', 'b', 'c', 'd'] as $id) {
            $this->failDelivery($f->queue, $id);
        }
        $f->clock->sleep(Duration::seconds(1));
        $this->failDelivery($f->queue, 'boundary');
        $discard = new CommandTester($app->find('ultra:queue:failed:discard'));
        self::assertSame(Command::INVALID, $discard->execute(['id' => 'a'], ['interactive' => false]));
        $discard->setInputs(['no']);
        self::assertSame(Command::FAILURE, $discard->execute(['id' => 'a'], ['interactive' => true]));
        self::assertSame(5, $f->queue->countFailed());
        $discard->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $discard->execute(['id' => 'a'], ['interactive' => true]));
        $discard->execute(['id' => 'b', '--force' => true, '--format' => 'json']);
        self::assertSame('b', $this->report($discard)['discarded']);
        self::assertSame(3, $f->queue->countFailed());

        $purge = new CommandTester($app->find('ultra:queue:failed:purge'));
        $options = ['--format' => 'json', '--before' => (string) $f->clock->instant()];
        self::assertSame(Command::INVALID, $purge->execute($options, ['interactive' => true]));
        self::assertStringContainsString('--force', $purge->getDisplay());
        $purge->execute($options + ['--dry-run' => true, '--force' => true, '--limit' => '1']);
        self::assertSame(['c'], $this->report($purge)['ids']);
        self::assertSame(3, $f->queue->countFailed());
        $purge->execute($options + ['--force' => true, '--limit' => '1']);
        self::assertSame(1, $this->report($purge)['deleted']);
        $purge->execute($options + ['--dry-run' => true]);
        self::assertSame(['d'], $this->report($purge)['ids']);
        $purge->execute($options + ['--force' => true]);
        self::assertSame(1, $this->report($purge)['deleted']);
        self::assertSame('boundary', $f->queue->listFailed()[0]->messageId->value);
    }

    public function test_invalid_options_cannot_fall_back_to_the_default_queue_or_an_unbounded_purge(): void
    {
        $f = $this->fixture(retryPolicy: new AsyncRetryPolicy(maxAttempts: 1));
        $app = $this->console($f);
        $this->failDelivery($f->queue, 'keep');
        $purge = new CommandTester($app->find('ultra:queue:failed:purge'));
        $before = ['--before' => '2030-01-01T00:00:00Z'];
        foreach ([
            [],
            ['--before' => 'yesterday'],
            $before + ['--queue' => 'missing'],
            $before + ['--queue' => 'send-only'],
            $before + ['--limit' => '0'],
            $before + ['--format' => 'xml'],
        ] as $options) {
            self::assertSame(Command::INVALID, $purge->execute($options + ['--force' => true]));
        }
        $list = new CommandTester($app->find('ultra:queue:failed:list'));
        self::assertSame(Command::INVALID, $list->execute(['--after' => '!']));
        self::assertSame(1, $f->queue->countFailed());
    }

    private function failDelivery(InMemoryQueue|PostgresAsyncQueue $queue, string $id): void
    {
        $queue->enqueue(
            $this->envelope('private payload'),
            new AsyncEnqueueOptions(messageId: new AsyncMessageId($id)),
        );
        $delivery = $queue->reserve();
        self::assertNotNull($delivery);
        $queue->release($delivery, reason: new \RuntimeException('failed <info>'));
    }

    /** @return array<string, mixed> */
    private function report(CommandTester $tester): array
    {
        $tester->assertCommandIsSuccessful();
        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function console(QueueFixture $fixture): Application
    {
        $builder = new ContainerBuilder();
        new UnitOfWorkExtension()->build($builder);
        new QueueExtension()->build($builder);
        $builder->register(QueueFixture::class)->setSynthetic(true)->setPublic(true);
        foreach (['default', 'emails'] as $name) {
            $builder
                ->register('queue.' . $name, $fixture->queue::class)
                ->setFactory([new Reference(QueueFixture::class), 'namedQueue'])
                ->setArguments([$name]);
        }
        $builder->setAlias(AsyncMessageSender::class, 'queue.default');
        $builder->setAlias(AsyncMessageReceiver::class, 'queue.default');
        $builder->getDefinition('queue.emails')->addTag(TagNames::ASYNC_SENDER, ['channel' => 'emails']);
        $builder
            ->register('queue.send-only', AsyncMessageSender::class)
            ->setSynthetic(true)
            ->setPublic(true)
            ->addTag(TagNames::ASYNC_SENDER, ['channel' => 'send-only']);
        $builder->addCompilerPass(new AddConsoleCommandPass());
        $builder->compile();
        $builder->set(QueueFixture::class, $fixture);
        $builder->set('queue.send-only', $this->createStub(AsyncMessageSender::class));
        $loader = $builder->get('console.command_loader');
        self::assertInstanceOf(CommandLoaderInterface::class, $loader);
        $app = new Application();
        $app->setCommandLoader($loader);
        return $app;
    }
}
