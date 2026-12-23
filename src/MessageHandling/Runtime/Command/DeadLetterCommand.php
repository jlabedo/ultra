<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Command;

use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncHeaders;
use Ultra\MessageHandling\Async\AsyncMessageId;
use Ultra\MessageHandling\Async\DeadLetter;
use Ultra\MessageHandling\Async\DeadLetterCursor;
use Ultra\MessageHandling\Async\DeadLetterQueue;
use Ultra\Time\Instant;

/** @internal */
final class DeadLetterCommand extends Command
{
    private const string LISTING = 'ultra:queue:failed:list';
    private const string SHOW = 'ultra:queue:failed:show';
    private const string REPLAY = 'ultra:queue:failed:replay';
    private const string DISCARD = 'ultra:queue:failed:discard';
    private const string PURGE = 'ultra:queue:failed:purge';

    /** @var array<string, string> */
    public const array DESCRIPTIONS = [
        self::LISTING => 'List dead letters in failure order',
        self::SHOW => 'Inspect a dead letter and its envelope',
        self::REPLAY => 'Return a dead letter to its queue for immediate delivery',
        self::DISCARD => 'Permanently delete a dead letter',
        self::PURGE => 'Delete one batch of dead letters older than a cutoff',
    ];

    public function __construct(
        string $name,
        private readonly ContainerInterface $queues,
    ) {
        parent::__construct($name);
        $this->setDescription(self::DESCRIPTIONS[$name]);
        $this->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Registered queue name', 'default');
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format (text or json)', 'text');
        if (self::LISTING === $name || self::PURGE === $name) {
            $this->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum number of messages',
                self::LISTING === $name ? '100' : '1000',
            );
        } else {
            $this->addArgument('id', InputArgument::REQUIRED, 'Message ID');
        }
        if (self::LISTING === $name) {
            $this->addOption('after', null, InputOption::VALUE_REQUIRED, 'Cursor returned by the previous page');
        }
        if (self::PURGE === $name) {
            $this->addOption(
                'before',
                null,
                InputOption::VALUE_REQUIRED,
                'Exclusive ISO timestamp with UTC offset (required)',
            );
            $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview the batch without deleting messages');
        }
        if (self::DISCARD === $name || self::PURGE === $name) {
            $this->addOption('force', null, InputOption::VALUE_NONE, 'Delete without confirmation');
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        $name = (string) $input->getOption('queue');
        try {
            if (!in_array($format, ['text', 'json'], true)) {
                throw new \InvalidArgumentException('Use --format=text or --format=json.');
            }
            if (!$this->queues->has($name)) {
                throw new \InvalidArgumentException(sprintf('Unknown queue "%s".', $name));
            }
            $queue = $this->queues->get($name);
            if (!$queue instanceof DeadLetterQueue) {
                throw new \InvalidArgumentException(sprintf('Queue "%s" does not support dead letters.', $name));
            }
            $result = match ($this->getName()) {
                self::LISTING => $this->listing($queue, $input),
                self::PURGE => $this->purge($queue, $input, $output),
                default => $this->single($queue, $input, $output),
            };
            $status = isset($result['error']) ? self::FAILURE : self::SUCCESS;
        } catch (\InvalidArgumentException $e) {
            $result = ['error' => $e->getMessage()];
            $status = self::INVALID;
        }

        $report = ['queue' => $name] + $result;
        if ('json' === $format) {
            $output->writeln(self::json($report), OutputInterface::OUTPUT_RAW);
        } else {
            self::writeText($output, $report);
        }
        return $status;
    }

    /** @param array<string, mixed> $report */
    private static function writeText(OutputInterface $output, array $report): void
    {
        foreach ($report as $key => $value) {
            if ('messages' === $key) {
                /** @var list<array{failedAt: string, id: string, attempts: int, failureMessage: string}> $value */
                $output->writeln(sprintf('%d dead letters', count($value)));
                foreach ($value as $row) {
                    $output->writeln(
                        sprintf(
                            '%s  %s  attempts=%d  %s',
                            $row['failedAt'],
                            self::text($row['id']),
                            $row['attempts'],
                            self::text($row['failureMessage']),
                        ),
                        OutputInterface::OUTPUT_RAW,
                    );
                }
            } elseif (null !== $value) {
                $output->writeln(
                    $key . ': ' . (is_string($value) ? self::text($value) : self::json($value)),
                    OutputInterface::OUTPUT_RAW,
                );
            }
        }
    }

    /** @param DeadLetterQueue<object> $queue
     * @return array<string, mixed> */
    private function listing(DeadLetterQueue $queue, InputInterface $input): array
    {
        $limit = self::limit($input);
        $after = $input->getOption('after');
        $cursor = null;
        if (null !== $after) {
            $parts = explode("\n", (string) base64_decode((string) $after, true), 2);
            if (2 !== count($parts)) {
                throw new \InvalidArgumentException('Invalid --after cursor.');
            }
            $cursor = new DeadLetterCursor(Instant::parse($parts[0]), new AsyncMessageId($parts[1]));
        }
        $letters = $queue->listFailed($limit + 1, $cursor);
        $next = null;
        if (count($letters) > $limit) {
            array_pop($letters);
            $last = $letters[$limit - 1];
            $next = base64_encode((string) $last->failedAt . "\n" . $last->messageId->value);
        }

        return ['messages' => array_map(self::summary(...), $letters), 'nextCursor' => $next];
    }

    /** @param DeadLetterQueue<object> $queue
     * @return array<string, mixed> */
    private function single(DeadLetterQueue $queue, InputInterface $input, OutputInterface $output): array
    {
        $id = new AsyncMessageId((string) $input->getArgument('id'));
        $missing = ['error' => sprintf('Dead letter "%s" not found.', $id->value)];
        if (self::REPLAY === $this->getName()) {
            return $queue->replayFailed($id) ? ['replayed' => $id->value] : $missing;
        }
        $letter = $queue->inspectFailed($id);
        if (null === $letter) {
            return $missing;
        }
        if (self::DISCARD === $this->getName()) {
            if (!$this->confirm($input, $output, sprintf('discard "%s"', $id->value))) {
                return ['error' => 'Discard cancelled.'];
            }
            return $queue->discardFailed($id) ? ['discarded' => $id->value] : $missing;
        }

        $envelope = $letter->envelope;
        $details = $envelope instanceof AsyncEnvelope
            ? [
                'messageClass' => $envelope->message::class,
                'message' => $envelope->message,
                'headers' => $envelope->headers,
                'attributes' => $envelope->messageContext->propagated()->all(),
            ]
            : get_object_vars($envelope);
        if (($details['headers'] ?? null) instanceof AsyncHeaders) {
            $details['headers'] = $details['headers']->all();
        }
        return self::summary($letter) + ['envelope' => $details];
    }

    /** @param DeadLetterQueue<object> $queue
     * @return array<string, mixed> */
    private function purge(DeadLetterQueue $queue, InputInterface $input, OutputInterface $output): array
    {
        $limit = self::limit($input);
        $cutoff = $input->getOption('before');
        if (!is_string($cutoff) || '' === $cutoff) {
            throw new \InvalidArgumentException('Provide --before with an ISO timestamp and UTC offset.');
        }
        $before = Instant::parse($cutoff);
        if ($input->getOption('dry-run')) {
            $ids = [];
            foreach ($queue->listFailed($limit) as $letter) {
                if ($letter->failedAt >= $before) {
                    break;
                }
                $ids[] = $letter->messageId->value;
            }
            return ['before' => (string) $before, 'wouldDelete' => count($ids), 'ids' => $ids];
        }
        if (!$this->confirm($input, $output, sprintf('purge up to %d failures before %s', $limit, $before))) {
            return ['error' => 'Purge cancelled.'];
        }
        return ['before' => (string) $before, 'deleted' => $queue->purgeFailedBefore($before, $limit)];
    }

    private function confirm(InputInterface $input, OutputInterface $output, string $action): bool
    {
        if ($input->getOption('force')) {
            return true;
        }
        if (!$input->isInteractive() || 'json' === $input->getOption('format')) {
            throw new \InvalidArgumentException('Deletion requires --force in JSON or non-interactive mode.');
        }
        return new SymfonyStyle($input, $output)->confirm(
            OutputFormatter::escape(self::text(sprintf(
                'Permanently %s from queue "%s"?',
                $action,
                (string) $input->getOption('queue'),
            ))),
            false,
        );
    }

    private static function limit(InputInterface $input): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if (false === $limit || $limit < 1 || PHP_INT_MAX === $limit) {
            throw new \InvalidArgumentException('Provide a positive integer for --limit below PHP_INT_MAX.');
        }
        return $limit;
    }

    /** @param DeadLetter<object> $letter
     * @return array<string, mixed> */
    private static function summary(DeadLetter $letter): array
    {
        return [
            'id' => $letter->messageId->value,
            'failedAt' => (string) $letter->failedAt,
            'attempts' => $letter->attempts,
            'failureClass' => $letter->failureClass,
            'failureMessage' => $letter->failureMessage,
        ];
    }

    private static function text(string $value): string
    {
        // Keep failure messages and identifiers from injecting terminal control sequences.
        return addcslashes($value, "\000..\037\177");
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }
}
