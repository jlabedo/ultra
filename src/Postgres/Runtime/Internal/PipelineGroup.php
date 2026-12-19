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
    /** @var array<string, Statement> Preserve cached column descriptions until ReadyForQuery. */
    public array $releases = [];
    private int $bytes = 0;

    public function __construct(
        private readonly Connection $client,
        private readonly Session $session,
    ) {}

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
        $bind = $sql instanceof Statement ? $sql->encodeBind($this->session, $params) : '';
        $request = $sql instanceof Statement
            ? $sql->request($bind, $this->names)
            : $this->client->extended($sql, $params);
        if (0 !== $this->bytes && ($this->bytes + strlen($request)) > self::MAX_BYTES) {
            $synchronize();
            if ($sql instanceof Statement) {
                $request = $sql->request($bind, $this->names);
            }
        }
        if ($sql instanceof Statement) {
            $sql->preparation->pending = $this;
        }
        $this->preparations[] = $sql instanceof Statement ? $sql->preparation : null;
        $this->session->send($this, $request, 0 === $this->bytes);
        $this->bytes += strlen($request);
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
        foreach ($this->preparations as $preparation) {
            if (null === $preparation) {
                continue;
            }
            $preparation->pending = null;
        }
        foreach ($this->releases as $statement) {
            $statement->release();
        }
        $this->releases = [];
        $this->names = [];
        $this->preparations = [];
        $this->bytes = 0;
    }
}
