<?php

declare(strict_types=1);

namespace Ultra\Dbal;

interface Pipeline
{
    /** A later SQL failure is visible while checking earlier, acknowledged commands. */
    public ?\Throwable $error { get; }

    /**
     * @param list<mixed> $params
     * @return Future<Result>
     */
    public function query(string $sql, array $params = []): Future;

    /**
     * @param list<mixed> $params
     * @return Future<int>
     */
    public function execute(string $sql, array $params = []): Future;

    public function synchronize(): void;
}
