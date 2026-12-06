<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Config\StabilityRule;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use PHPUnit\Framework\TestCase;

/**
 * Ernest's test of 1.26.0 on dev (2026-12-06): a run that moved nothing said
 * it had finished updating, and a forum that prefers stable releases showed no
 * sign that Flarum 2.1.0-beta.3 was out.
 */
class DevFeedback1260Test extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-1260-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/r1', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /** The panel reads "Nothing was updated" from this, not "Update finished". */
    public function test_a_finished_run_says_how_many_packages_it_changed(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->dir);
        $run = Run::start('r1', 1000)->finished(1001, 'Finished');

        StateFile::write($this->dir.'/r1/plan.json', ['changes' => [], 'sources' => []]);
        $this->assertSame(0, $store->present($run)['changed']);

        StateFile::write($this->dir.'/r1/plan.json', ['changes' => [['package' => 'a/b'], ['package' => 'c/d']], 'sources' => []]);
        $this->assertSame(2, $store->present($run)['changed']);

        // Still running: not known yet, and the plan is not read on every poll.
        $this->assertNull($store->present(Run::start('r1', 1000))['changed']);
    }

    /** prefer-stable keeps a beta off the button; the check remembers it so the panel can say why. */
    public function test_a_flarum_beta_held_back_by_prefer_stable_is_remembered(): void
    {
        $versions = ['v2.0.1', 'v2.0.2', 'v2.1.0-beta.2', 'v2.1.0-beta.3', '2.x-dev'];
        $rule = StabilityRule::fromArray(['minimum-stability' => 'beta', 'prefer-stable' => true]);

        $result = (new UpdateCheck($this->dir.'/updates.json'))->forRoot($rule)->refresh(['flarum/core' => 'v2.0.2'], fn () => $versions);

        $this->assertArrayNotHasKey('flarum/core', $result['updates']);
        $this->assertSame('v2.1.0-beta.3', $result['coreHeld']);
    }

    public function test_nothing_is_held_back_without_prefer_stable(): void
    {
        $versions = ['v2.0.2', 'v2.1.0-beta.3'];
        $rule = StabilityRule::fromArray(['minimum-stability' => 'beta', 'prefer-stable' => false]);

        $result = (new UpdateCheck($this->dir.'/updates.json'))->forRoot($rule)->refresh(['flarum/core' => 'v2.0.2'], fn () => $versions);

        $this->assertSame('v2.1.0-beta.3', $result['updates']['flarum/core']['to']);
        $this->assertArrayNotHasKey('coreHeld', $result);
    }

    /** A forum on stable-only minimum stability is not told about a beta it could never install. */
    public function test_a_beta_the_minimum_stability_forbids_is_not_named(): void
    {
        $rule = StabilityRule::fromArray(['minimum-stability' => 'stable', 'prefer-stable' => true]);

        $result = (new UpdateCheck($this->dir.'/updates.json'))->forRoot($rule)->refresh(['flarum/core' => 'v2.0.2'], fn () => ['v2.0.2', 'v2.1.0-beta.3']);

        $this->assertArrayNotHasKey('coreHeld', $result);
    }
}
