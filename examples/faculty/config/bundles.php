<?php

return [
    Ultra\SymfonyBundle\UltraBundle::class => ['all' => true],
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class => ['all' => true],
    Ultra\Testing\InMemory\InMemoryTestBundle::class => ['test_memory' => true],
];
