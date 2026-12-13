<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\Testing\InMemory\WithInMemoryTestSession;

/** @internal */
final class FacultyHttpTest extends WebTestCase
{
    use WithInMemoryTestSession;

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            restore_exception_handler();
        }
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    public function test_an_enrolled_student_can_subscribe_across_requests_and_reboots(): void
    {
        $client = self::createClient(['environment' => 'test_memory']);
        $client->jsonRequest('POST', '/faculty/courses', ['courseId' => 'ddd', 'name' => 'DDD', 'capacity' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $firstContainer = self::$kernel?->getContainer();

        $client->jsonRequest('POST', '/faculty/students', [
            'studentId' => 'ada',
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertNotSame($firstContainer, self::$kernel?->getContainer());

        $client->jsonRequest('POST', '/faculty/courses/ddd/subscriptions', ['studentId' => 'ada']);
        self::assertResponseIsSuccessful();

        /** @var QueueWorker $worker */
        $worker = self::getContainer()->get('test.queue_worker');
        $worker->drain();
        self::getContainer()->get('ultra.projection.refresh.consumer')->drain();

        $client->request('GET', '/faculty/students/ada');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            '{"studentId":"ada","firstName":"Ada","lastName":"Lovelace","subscribedCourseIds":["ddd"],"subscriptionCount":1}',
            (string) $client->getResponse()->getContent(),
        );

        $client->request('GET', '/faculty/courses/ddd');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(
            '{"courseId":"ddd","name":"DDD","capacity":1,"subscribedStudents":1,"availableSpots":0,"fullyBooked":true}',
            (string) $client->getResponse()->getContent(),
        );
    }

    public function test_each_scenario_starts_with_an_empty_faculty(): void
    {
        $client = self::createClient(['environment' => 'test_memory']);
        $client->request('GET', '/faculty/courses/ddd');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $client->request('GET', '/faculty/students/ada');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $client->jsonRequest('POST', '/faculty/courses', ['courseId' => 'ddd', 'name' => 'DDD', 'capacity' => 1]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }
}
