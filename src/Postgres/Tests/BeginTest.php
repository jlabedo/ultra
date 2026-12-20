<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Ultra\Postgres\Connection;
use Ultra\Postgres\PostgresException;

final class BeginTest extends TestCase
{
    /** @param list<string> $commands */
    #[TestWith([['INSERT INTO t VALUES (1)', 'INSERT INTO t VALUES (2)']], 'first group at the command limit')]
    #[TestWith([[]], 'explicit synchronization before any commands')]
    public function test_begin_is_confirmed_only_at_the_first_sync(array $commands): void
    {
        // Withhold all replies until Sync, then reject BEGIN and skip the submitted writes.
        $peer = new Process([PHP_BINARY, '-r', <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            $socket = stream_socket_accept($server, 5);
            function payload($socket): string {
                $length = unpack('N', stream_get_contents($socket, 4))[1] - 4;
                return stream_get_contents($socket, $length);
            }
            function frame(string $type, string $body): string {
                return $type . pack('N', strlen($body) + 4) . $body;
            }
            payload($socket);
            $ready = frame('Z', 'I');
            fwrite($socket, frame('R', pack('N', 0)) . $ready);
            while (false !== ($type = fgetc($socket))) {
                $body = payload($socket);
                if ('P' === $type) {
                    $sql = explode("\0", $body)[1];
                }
                if ('E' === $type) {
                    echo $sql, "\n";
                }
                if ('S' === $type || 'Q' === $type) {
                    fwrite($socket, frame('E', "SERROR\0C25000\0Mbegin failed\0\0") . $ready);
                    break;
                }
            }
            PHP]);
        $peer->start();
        self::assertTrue($peer->waitUntil(static fn(string $type, string $out): bool => str_contains($out, "\n")));
        $address = trim($peer->getOutput());
        $db = new Connection("postgresql://{$address}/test?connect_timeout=3", pipelineSize: 2);
        $tx = $db->transactions();
        $tx->beginTransaction();
        self::assertTrue($tx->isTransactionActive());
        $reads = [];
        foreach ($commands as $sql) {
            $future = $db->execute($sql)->then(static fn() => self::fail('Skipped command'));
            $reads[] = $future->await(...);
        }
        if ([] === $reads) {
            $reads[] = $db->synchronize(...);
        }
        foreach ($reads as $read) {
            try {
                $read();
                self::fail('BEGIN failed.');
            } catch (PostgresException $error) {
                self::assertSame('25000', $error->sqlState);
                self::assertSame('BEGIN', $error->sql);
                self::assertNull($error->pipelineIndex);
                self::assertSame([], $error->completedRowCounts);
            }
        }
        self::assertFalse($tx->isTransactionActive());
        self::assertNull($db->pipelineError);
        self::assertSame(0, $peer->wait(), $peer->getErrorOutput());
        self::assertSame([$address, 'BEGIN', ...$commands], explode("\n", trim($peer->getOutput())));
    }
}
