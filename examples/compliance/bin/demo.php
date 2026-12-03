#!/usr/bin/env php
<?php

declare(strict_types=1);

use ComplianceExample\CliDatabase;
use ComplianceExample\Compliance;
use ComplianceExample\Requirements;
use ComplianceExample\Runtime;
use ComplianceExample\Schema;

require dirname(__DIR__) . '/bootstrap.php';

function provide_initial_evidence(Compliance $compliance, string $account): void
{
    $compliance->define($account, 'base', new Requirements([['id', 'passport'], ['insurance']]));
    $compliance->provide($account, 'ada', 'passport', 'passport');
    $compliance->provide($account, 'ada', 'insurance', 'insurance');
    $compliance->provide($account, 'lin', 'id', 'id');
}

if ($argc > 1) {
    $mode = $argv[1];
    if (3 !== $argc || !in_array($mode, ['--write', '--withdraw', '--read'], true)) {
        fwrite(STDERR, "Usage: php bin/demo.php [(--write | --withdraw | --read) <account>]\n");
        exit(2);
    }

    $account = $argv[2];
    $connection = CliDatabase::connect();
    CliDatabase::selectSchema($connection, CliDatabase::schema());
    $runtime = new Runtime($connection);
    if ('--write' === $mode) {
        provide_initial_evidence($runtime->compliance, $account);
    } elseif ('--withdraw' === $mode) {
        $runtime->compliance->withdraw($account, 'ada', 'insurance');
    } else {
        $qualifications = $runtime->queries->qualifications($account, 'ada');
        printf(
            "Habilitations d’Ada (%s) : %s\n",
            $account,
            [] === $qualifications ? 'aucune' : implode(', ', $qualifications),
        );
    }
    exit(0);
}

$connection = CliDatabase::connect();
$schema = 'compliance_demo_' . bin2hex(random_bytes(8));
$connection->executeStatement('CREATE SCHEMA ' . $schema);
try {
    CliDatabase::selectSchema($connection, $schema);
    $connection->transactional(Schema::install(...));
    $runtime = new Runtime($connection, subjectBatchSize: 1);
    $workerId = bin2hex(random_bytes(16));
    $compliance = $runtime->compliance;
    provide_initial_evidence($compliance, 'acme');
    $runtime->maintain($workerId);
    printf("Sujets habilités (base) : %s\n", implode(', ', $runtime->queries->subjects('acme', 'base')));

    $compliance->define('acme', 'base_v2', new Requirements([['id', 'passport'], ['insurance'], ['rge']]));
    $runtime->maintain($workerId, maxStepsPerModel: 1);
    $duringBuild = $runtime->queries->qualifications('acme', 'ada');
    printf("Habilitations d’Ada pendant la construction : %s\n", implode(', ', $duringBuild));
    $runtime->maintain($workerId);
    $compliance->provide('acme', 'ada', 'rge', 'rge');
    $runtime->maintain($workerId);
    printf("Après recalcul d’Ada : %s\n", implode(', ', $runtime->queries->qualifications('acme', 'ada')));

    $compliance->withdraw('acme', 'ada', 'insurance');
    printf("Avant rafraîchissement : %s\n", implode(', ', $runtime->queries->qualifications('acme', 'ada')));
    $runtime->maintain($workerId);
    printf("Après retrait : %d habilitation(s)\n", count($runtime->queries->qualifications('acme', 'ada')));
} finally {
    $connection->executeStatement('RESET search_path');
    $connection->executeStatement('DROP SCHEMA ' . $schema . ' CASCADE');
    $connection->close();
}
