<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\StepJob;
use ErnestDefoe\Millwright\Run\StepRunner;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Queue\NullQueue;
use PHPUnit\Framework\TestCase;

/**
 * Dev, 2026-12-06: after the hand-over swap removed Millwright, two Millwright
 * StepJobs failed in Horizon as an "incomplete class", and the run sat in
 * finalise with nobody driving it.
 */
class HandOverQueueTest extends TestCase
{
    public function test_after_the_hand_over_the_extension_managers_job_is_queued_and_never_millwrights(): void
    {
        $queue = new CapturingQueue();
        $queue->setContainer(new Container());
        $cache = new Repository(new ArrayStore());
        $runner = $this->createMock(StepRunner::class);
        $runner->expects($this->never())->method('step');

        (new HandedOverStepJob('r1'))->handle($runner, $this->createMock(RunStore::class), $queue, $cache);

        $this->assertCount(1, $queue->raw);
        $payload = json_decode($queue->raw[0], true);
        $this->assertSame(StepJob::EXTENSION_MANAGER_JOB, $payload['data']['commandName']);
        $this->assertStringNotContainsString('Millwright', $payload['data']['command']);

        // The worker that unserializes it builds the Extension Manager's job for the same run.
        $job = unserialize($payload['data']['command'], ['allowed_classes' => false]);
        $this->assertSame(StepJob::EXTENSION_MANAGER_JOB, get_object_vars($job)['__PHP_Incomplete_Class_Name']);
        $this->assertSame('r1', (array) $job === [] ? null : array_values(array_filter((array) $job, fn ($k) => str_ends_with((string) $k, 'runId'), ARRAY_FILTER_USE_KEY))[0]);

        // And every worker restarts, so it loads the Extension Manager's classes.
        $this->assertNotNull($cache->get('illuminate:queue:restart'));
    }

    public function test_before_the_hand_over_it_carries_on_as_before(): void
    {
        $this->assertFalse((fn () => $this->handedOver())->call(new StepJob('r1')), 'Millwright\'s own files are on disk.');
    }
}

class HandedOverStepJob extends StepJob
{
    protected function handedOver(): bool
    {
        return true;
    }
}

class CapturingQueue extends NullQueue
{
    /** @var list<string> */
    public array $raw = [];

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $this->raw[] = $payload;

        return null;
    }
}
