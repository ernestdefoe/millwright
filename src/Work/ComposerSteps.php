<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Apply\Applier;
use ErnestDefoe\Millwright\Apply\Rollback;
use ErnestDefoe\Millwright\Apply\SwapFinisher;
use ErnestDefoe\Millwright\Apply\Swapper;
use ErnestDefoe\Millwright\Apply\Swapping;
use ErnestDefoe\Millwright\Host\Opcache;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Run\Reverted;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\Steps;
use GuzzleHttp\ClientInterface;
use RuntimeException;
use Throwable;

/**
 * A real update, broken into pieces small enough that no single one needs a long
 * request.
 *
 * This is where the four phases stop being an idea and become Composer, HTTP and
 * renames. This class only says what the units are and in what order, and does
 * the two that are one call each (download a package, swap a package). The
 * work of the others is in Planner, SiteCheck and Finaliser; the difficulty of
 * making each unit small, repeatable and honest is in LockDiff, Fetcher and
 * Applier.
 *
 * Every doItem() has to be safe to run twice. The driver saves progress AFTER
 * the work, so a process killed in between asks for the same item again on
 * resume. Fetch checks whether the package is already staged; apply's stash is a
 * no-op when the source is already gone; the finalise commands are all
 * idempotent by nature. That is a property to preserve, not an accident.
 */
class ComposerSteps implements Steps
{
    public const SWAP = 'put the new files in place';

    public function __construct(
        protected RunContext $run,
        protected Planner $planner,
        protected Fetcher $fetcher,
        protected Applier $applier,
        protected SiteCheck $site,
        protected Finaliser $finaliser,
    ) {
    }

    /** One run's steps, with its phases wired to each other. */
    public static function for(RunContext $run, Fetcher $fetcher, Applier $applier, ClientInterface $http): self
    {
        $planner = new Planner($run);
        $site = new SiteCheck($run, $http);

        return new self($run, $planner, $fetcher, $applier, $site, new Finaliser($run, $planner, $site, $http));
    }

    public function itemsFor(string $phase, Run $run): array
    {
        return match ($phase) {
            'plan' => ['check the site', 'work out what changes', 'check file permissions'],
            'fetch' => array_map(fn (Change $c) => $c->package, $this->run->downloadable()),
            // One item: see Swapper for why the swaps are not spread over steps.
            'apply' => $this->run->plan() === [] ? [] : [self::SWAP],
            /*
             * 'tidy the trash' is LAST, after the site has been checked: an
             * update that is about to be undone automatically must not have its
             * housekeeping run first. Its copies would be kept anyway (this
             * run is the newest) but there is no reason to find out.
             *
             * Nothing, when the plan moved nothing. Migrating, publishing
             * assets and clearing every cache on a site that did not change is
             * all cost and no update, and it is what let a run that moved
             * nothing look exactly like one that did (live box, 2026-10-13).
             */
            'finalise' => $this->run->hasPlan() && $this->run->plan() === []
                ? []
                : ['register', 'migrations', 'assets', 'caches', 'code cache', 'check the site again', 'tidy the trash'],
            default => [],
        };
    }

    public function doItem(string $phase, string $item, Run $run): ?string
    {
        return match ($phase) {
            'plan' => match ($item) {
                'check the site' => $this->site->baseline(),
                'check file permissions' => $this->planner->checkPermissions(),
                default => $this->planner->resolve(),
            },
            'fetch' => $this->fetchOne($item),
            'apply' => $this->swap(),
            'finalise' => $this->finaliser->finalise($item, $run),
            default => null,
        };
    }

    protected function fetchOne(string $package): string
    {
        $plan = $this->run->planFile();
        $source = $plan['sources'][$package] ?? null;

        if ($source === null) {
            throw new RuntimeException(
                $this->run->translator->trans('ernestdefoe-millwright.api.composer.no_archive', ['package' => $package])
            );
        }

        $this->fetcher->fetch($package, $source);

        return $this->run->translator->trans('ernestdefoe-millwright.api.composer.downloaded', ['package' => $package]);
    }

    /**
     * Every package swapped, and Composer's record and autoloader rebuilt for
     * them, in ONE step: the site is never left between the two by a step that
     * ended. Requests that arrive meanwhile are answered by Run\Unfinished
     * ("updating, back in a moment") instead of booting half-swapped code.
     *
     * Where Composer runs in this same process, it cannot register here: this
     * process loaded code before the swap. The marker stays, and the next web
     * request registers before Flarum boots (Run\Unfinished), which is fresh by
     * construction. The 'register' item then finds it done.
     *
     * Anything that goes wrong puts every swapped package back before the
     * error is reported, so a failed swap leaves the site as it was.
     */
    protected function swap(): string
    {
        $run = $this->run;
        $plan = $run->plan();
        $finisher = $this->finisher();

        $this->planner->editRequirements();

        if ($run->storagePath !== '') {
            Swapping::begin($run->translator, $run->storagePath, $run->runId());
            // The next request drops compiled code of the files about to change, before anything loads them.
            Opcache::requestWebReset($run->storagePath);
        }

        try {
            $result = $finisher->finish($plan, $run->composer->canSpawn());
        } catch (Throwable $e) {
            throw new Reverted($e->getMessage(), $finisher->putBack());
        }

        $notes = [$run->translator->trans('ernestdefoe-millwright.api.composer.swapped', ['count' => count($plan)])];

        if ($result['prunedFiles']) {
            $notes[] = $run->translator->trans('ernestdefoe-millwright.api.composer.autoload_files_pruned');
        }

        if ($this->movesCore($plan)) {
            try {
                $notes[] = $this->finaliser->bridgeCore();
            } catch (Reverted $e) {
                // Its undo put the old files and autoloader back: nothing is being swapped any more.
                Swapping::end($run->storagePath);

                throw $e;
            }
        }

        if ($result['registered']) {
            $notes[] = $run->translator->trans('ernestdefoe-millwright.api.composer.registered');
        } else {
            $notes[] = $run->translator->trans('ernestdefoe-millwright.api.composer.register_next_request');
        }

        return implode('. ', $notes);
    }

    protected function finisher(): SwapFinisher
    {
        $run = $this->run;
        $vendor = $run->vendorPath !== '' ? $run->vendorPath : $run->installPath.'/vendor';

        return new SwapFinisher(
            new Swapper($run->translator, $this->applier, $run->journal, $vendor),
            $run->registrar(),
            new Rollback($run->translator, $vendor, StorageDir::of($run->storagePath).'/trash', $run->journal, $run->installPath, $run->workDir),
            $run->storagePath,
            fn () => $this->site->dropStaleCode(),
        );
    }

    /** @param list<Change> $plan */
    protected function movesCore(array $plan): bool
    {
        foreach ($plan as $change) {
            if ($change->package === 'flarum/core' && $change->op === Change::REPLACE) {
                return true;
            }
        }

        return false;
    }
}
