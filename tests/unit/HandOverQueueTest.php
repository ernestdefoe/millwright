<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Run\StepJob;
use ErnestDefoe\Millwright\Run\StepRunner;
use Illuminate\Contracts\Queue\Queue;
use PHPUnit\Framework\TestCase;

/**
 * Dev, 2026-12-06: after the hand-over swap removed Millwright, two Millwright
 * StepJobs failed in Horizon as an "incomplete class".
 */
class HandOverQueueTest extends TestCase
{
    /** After the swap it runs no more old code and queues nothing: finalise is the Extension Manager's, driven by the page. */
    public function test_after_the_hand_over_it_stops_and_queues_nothing(): void
    {
        $runner = $this->createMock(StepRunner::class);
        $runner->expects($this->never())->method('step');
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->never())->method('push');
        $queue->expects($this->never())->method('pushRaw');

        (new HandedOverStepJob('r1'))->handle($runner, $this->createMock(RunStore::class), $queue);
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
