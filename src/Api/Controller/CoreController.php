<?php

namespace ErnestDefoe\Millwright\Api\Controller;

use ErnestDefoe\Millwright\Exception\RefusedException;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Plan\CoreOverrides;
use ErnestDefoe\Millwright\Plan\CoreUpgrade;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Foundation\Application;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Flarum itself: what version is here, what version exists, and what upgrading
 * would mean for the extensions installed.
 *
 * A read that changes nothing, asked before anything is pressed. Updating
 * core is the one operation where the blast radius is the whole forum, and
 * "try it and read the constraint error" names packages, not extensions, at the
 * end of a long wait.
 */
class CoreController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected Application $app,
        protected UpdateCheck $updates,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $current = ltrim($this->app->version(), 'v');
        $target = trim((string) ($request->getQueryParams()['target'] ?? ''));

        $lock = StateFile::read($this->paths->base.'/composer.lock');
        $packages = array_values((array) ($lock['packages'] ?? []));

        if ($packages === []) {
            throw new RefusedException($this->translator->trans('ernestdefoe-millwright.api.core.no_lock'), 'missing_lock_file', 500);
        }

        if ($target === '') {
            /*
             * No target means no pre-flight. Answering "would my extensions
             * survive?" against a version nobody has named would be answering a
             * question nobody asked, at the cost of a Packagist call per
             * extension that fails the cheap test.
             */
            return new JsonResponse([
                'current' => $current,
                'newest' => $newest = $this->newestCore(),
                'held' => $this->heldCore($current, $newest),
                'preflight' => null,
            ]);
        }

        /*
         * The cheap pass only. Rows the lock cannot clear come back in
         * `pending`, and the screen asks about those through /discover/compat in
         * capped batches — the endpoint that already caches, already validates
         * package names, and already limits how many outbound calls one request
         * can cause.
         *
         * Doing it here took 28 seconds against this dev forum's 58 extensions.
         */
        $newest = $this->newestCore();
        $conflict = ltrim((string) ($newest['to'] ?? ''), 'vV') === ltrim($target, 'vV') ? (array) ($newest['conflict'] ?? []) : [];
        $preflight = (new CoreUpgrade())->preflight($packages, $target, $conflict);

        // From 2.1, Flarum's Extension Manager takes over from Millwright, in this same update (see Plan\HandOver).
        $preflight['handOver'] = HandOver::due($packages, $target);

        // Extensions that replace part of Flarum: their `require` can say yes and still be wrong.
        $preflight['overrides'] = (new CoreOverrides())->find($packages, $this->paths->vendor);

        return new JsonResponse([
            'current' => $current,
            'newest' => $newest,
            'preflight' => $preflight,
        ]);
    }

    /**
     * The newest core the cheap nightly check knows about.
     *
     * Read from that check's cache rather than asked fresh. This endpoint is
     * opened by somebody browsing a settings page, and making it reach Packagist
     * on every page view would put an outbound call on a page load — the kind of
     * thing that is invisible until the day Packagist is slow and every admin
     * page hangs with it.
     */
    protected function newestCore(): ?array
    {
        /*
         * Measured against what is installed, as the extension cards are.
         * The raw saved check still listed rc.8 → 2.0.0 after core had moved,
         * so the panel read "This forum runs Flarum 2.0.0" above "Update
         * Flarum to v2.0.0" until the next check (ClaudiusH, 2026-10-09).
         */
        $updates = $this->updates
            ->current($this->paths->base.'/composer.lock')['updates'] ?? [];

        return $updates['flarum/core'] ?? null;
    }

    /**
     * A newer Flarum pre-release the forum is not offered because it prefers
     * stable releases (UpdateCheck::heldBack), while it is still newer than
     * what runs here and than the update on offer.
     */
    protected function heldCore(string $current, ?array $newest): ?string
    {
        $held = $this->updates->cached()['coreHeld'] ?? null;

        if (! is_string($held)) {
            return null;
        }

        foreach ([$current, (string) ($newest['to'] ?? '')] as $above) {
            if ($above !== '' && version_compare(ltrim($held, 'vV'), ltrim($above, 'vV'), '<=')) {
                return null;
            }
        }

        return $held;
    }
}
