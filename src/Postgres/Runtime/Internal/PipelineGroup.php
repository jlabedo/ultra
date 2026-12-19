<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Closure;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Statement;

/** @internal Progressive Bind/Execute frames on a reserved session, bounded by encoded size. */
final class PipelineGroup
{
    private const int MAX_BYTES = 1_048_576;

    /** @var list<Preparation|null> */
    private array $preparations = [];
    /** @var array<string, true> */
    private array $names = [];
    /** @var list<RowSet> Only completed commands preceding an ErrorResponse. */
    public array $completed = [];
    private int $bytes = 0;
    public bool $independent {
        get => 'I' === $this->session->transaction;
    }

    public function __construct(
        private readonly Connection $client,
        private readonly Session $session,
    ) {}

    /** @param Closure(): void $operation */
    public function control(Closure $operation): void
    {
        $this->session->control($this, $operation);
    }

    public function pending(): bool
    {
        return [] !== $this->preparations;
    }

    /**
     * @param list<mixed> $params
     * @param Closure(): void $synchronize Finish the previous group before an oversized submission.
     */
    public function submit(string|Statement $sql, array $params, Closure $synchronize): void
    {
        // A failed Bind can skip Describe without skipping the next autocommit command.
        // Run repeats anonymously until the named statement has confirmed column metadata.
        if (
            $this->independent
            && $sql instanceof Statement
            && null === $sql->preparation->columns
            && isset($this->names[$sql->preparation->name])
        ) {
            $sql = $sql->queryString;
        }
        $bind = $sql instanceof Statement ? $sql->encodeBind($this->session, $params) : '';
        $request = $sql instanceof Statement
            ? $sql->request($bind, $this->names)
            : $this->client->extended($sql, $params);
        $sync = $this->independent ? Session::SYNC : '';
        if (0 !== $this->bytes && ($this->bytes + strlen($request) + strlen($sync)) > self::MAX_BYTES) {
            $synchronize();
            if ($sql instanceof Statement) {
                $request = $sql->request($bind, $this->names);
            }
        }
        $this->preparations[] = $sql instanceof Statement ? $sql->preparation : null;
        $this->session->send($this, $request . $sync, 0 === $this->bytes || $this->independent);
        $this->bytes += strlen($request) + strlen($sync);
    }

    /** Each autocommit command already carries its own Sync. Consume exactly one ReadyForQuery. */
    public function receiveOne(): RowSet
    {
        $preparation = array_shift($this->preparations);
        try {
            return $this->session->run('', pipeline: [$preparation], group: $this)[0];
        } finally {
            if ([] === $this->preparations) {
                $this->reset();
            }
        }
    }

    /** @return list<RowSet> */
    public function receive(): array
    {
        try {
            return $this->session->run(Session::SYNC, pipeline: $this->preparations, group: $this);
        } finally {
            $this->reset();
        }
    }

    public function reset(): void
    {
        $this->names = [];
        $this->preparations = [];
        $this->bytes = 0;
    }
}
