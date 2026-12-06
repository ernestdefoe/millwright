<?php

namespace ErnestDefoe\Millwright\Run;

use Flarum\Locale\TranslatorInterface;
use Flarum\Queue\AbstractJob;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Queue as QueueBase;

/**
 * Turns the handle from a queue worker, where a forum has one.
 *
 * An option, never the path. When the queue is the only way work happens, a job
 * that dies takes the update with it, leaves its record saying `running`, and
 * every later update is silently refused. Here the queue is one of three interchangeable drivers — the admin
 * page polling and `millwright:update --resume` are the others — and the run is complete state on
 * disk that any of them can pick up. Kill this job and an admin refreshing the
 * page finishes the update.
 *
 * It re-dispatches itself rather than looping to the end. A worker timeout is
 * as real a limit as a web request's, and the whole design is built on never
 * needing a long one. Each job does a few seconds of work and hands on.
 */
class StepJob extends AbstractJob
{
    /**
     * How long one job keeps taking turns before handing on to a fresh one.
     *
     * This is a budget, not a limit: it is checked BETWEEN turns, so a
     * single long turn overruns it by however long that turn takes. Planning is
     * the one that does — see $timeout below.
     */
    protected const BUDGET_SECONDS = 20;

    /**
     * One try, on purpose.
     *
     * Retrying is what turns one dead job into "has been attempted too many
     * times" and a wedged queue. There is nothing to retry anyway: the run's
     * state is on disk, so the correct recovery is for any driver to call step()
     * again — which the admin page does every couple of seconds regardless.
     */
    public int $tries = 1;

    /**
     * Long enough for the one step that genuinely takes minutes.
     *
     * The budget above keeps each TURN of the loop short, and the comment
     * beside it says nothing here needs to be near a worker timeout. That was
     * wrong about exactly one thing: planning. Working out what changes runs a
     * composer resolution, StepRunner deliberately gives it a whole turn of its
     * own, and on a small host that single call can run for minutes. The budget
     * is only checked BETWEEN turns, so the worker's own 60-second alarm fired
     * in the middle of it and killed the run before it had touched anything.
     *
     * A job-level timeout beats the worker's default, so this raises the alarm
     * for this job alone rather than making every other queue on the forum wait
     * fifteen minutes to notice a wedged job.
     */
    public int $timeout = 900;

    public function __construct(protected string $runId)
    {
        parent::__construct();
    }

    /** Flarum's Extension Manager's own step job: the same shape as this one (AbstractJob, `runId`). */
    public const EXTENSION_MANAGER_JOB = 'Flarum\\ExtensionManager\\Run\\StepJob';

    public function handle(StepRunner $runner, RunStore $store, Queue $queue, Cache $cache): void
    {
        $until = time() + self::BUDGET_SECONDS;

        do {
            // Checked before every turn: a page request may have done the swap while this job slept.
            if ($this->handedOver()) {
                $this->handOn($queue, $cache);

                return;
            }

            $run = $runner->step($this->runId);

            /*
             * Finished — or waiting on something only the admin page can do
             * on this host (see NeedsWebRequest). Re-dispatching would spin
             * the queue until somebody opened the page; the page carries on.
             */
            if ($run->isFinished() || $runner->needsWebRequest()) {
                return;
            }

            /*
             * Another driver has the lock — almost always the admin page,
             * which polls from the moment the run starts. This used to RETURN,
             * and nothing ever dispatched another job: the page won the first
             * race, the worker bowed out in 3ms, and the run was driven by the
             * browser alone. Close the tab and the update stopped dead halfway,
             * on a screen that had just promised it "will carry on even if you
             * close this page". Proved on the demo: stuck in apply for minutes
             * with the worker idle.
             *
             * So it waits its turn instead. The lock already makes two drivers
             * safe; the cost is one worker sleeping between turns, which is the
             * job it was dispatched to do.
             *
             * A waiting step is waiting on the CLOCK, not on us. Calling it
             * again immediately would spin the loop as fast as the filesystem
             * answers for the whole budget, on a host that has just been made
             * to run a Composer install.
             */
            if ($runner->wasBusy() || $runner->wasWaiting()) {
                sleep(2);
            }
        } while (time() < $until);

        // Out of budget with work left. Hand on to a fresh job rather than
        // running past a worker timeout and being killed mid-item.
        if ($this->handedOver()) {
            $this->handOn($queue, $cache);

            return;
        }

        $queue->push(new self($this->runId));
    }

    /**
     * Whether the swap has removed Millwright, which a hand-over to Flarum's
     * Extension Manager does. From then on this process is running code that
     * is no longer on disk.
     *
     * @phpstan-impure the swap can happen between two calls
     */
    protected function handedOver(): bool
    {
        return ! is_file(__FILE__);
    }

    /**
     * Pass the run to the Extension Manager's worker, and never queue a job of
     * this class again: one would fail as an "incomplete class" in any worker
     * started after the swap, and the run would sit unfinished (dev,
     * 2026-12-06: two such jobs, and the run stuck in finalise).
     *
     * Workers keep the autoloader they started with, which has neither
     * Millwright (gone) nor the Extension Manager (new), so they are asked to
     * restart after their current job, as `queue:restart` does. The job queued
     * here is this job's own payload with the Extension Manager's class name:
     * the two have the same shape, and its class cannot be loaded in this
     * process to build it.
     */
    protected function handOn(Queue $queue, Cache $cache): void
    {
        $cache->forever('illuminate:queue:restart', time());

        // Laravel builds the payload (uuid, timeout, tries) as for any push; only the class name changes.
        if (! $queue instanceof QueueBase) {
            return;
        }

        $payload = json_decode((string) (new \ReflectionMethod($queue, 'createPayload'))->invoke($queue, new self($this->runId), ''), true);
        $from = 'O:'.strlen(self::class).':"'.self::class.'"';
        $to = 'O:'.strlen(self::EXTENSION_MANAGER_JOB).':"'.self::EXTENSION_MANAGER_JOB.'"';

        $payload['displayName'] = self::EXTENSION_MANAGER_JOB;
        $payload['data']['commandName'] = self::EXTENSION_MANAGER_JOB;
        $payload['data']['command'] = str_replace($from, $to, (string) $payload['data']['command']);

        $queue->pushRaw((string) json_encode($payload));
    }

    /**
     * A failed job must not leave the run looking alive.
     *
     * Otherwise the job dies, the run still says `running`, and every later
     * update is refused because something looks busy. Recording the failure means the admin
     * screen can show it and offer a rollback.
     *
     * The container is asked here because nothing else can supply these:
     * Laravel calls failed() with the exception alone (no method injection,
     * unlike handle()), and the constructor runs at dispatch time, so anything
     * injected there would be serialized into the queue payload.
     */
    public function failed(\Throwable $e): void
    {
        $store = resolve(RunStore::class);
        $run = $store->load($this->runId);

        if ($run !== null && ! $run->isFinished()) {
            $translator = resolve(TranslatorInterface::class);
            $error = $translator->trans('ernestdefoe-millwright.api.run.worker_stopped', ['error' => $e->getMessage()]);
            $step = $translator->trans('ernestdefoe-millwright.api.run.queue_worker');

            $store->save($run->failed($error, $step, time(), resolve(StepRunner::class)->failedNote($step, $error)));
        }
    }
}
