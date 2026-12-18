<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Api\Controller\StartController;
use ErnestDefoe\Millwright\Apply\Tree;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Plan\CorePrerelease;
use ErnestDefoe\Millwright\Plan\CoreUpgrade;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Foundation\Paths;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * "Update Flarum" to a new minor takes Flarum's own extensions along. The
 * 2.1.0-beta.5 rehearsal of ernestdefoe.online (2026-12-18) handed over with
 * flarum/core on 2.1 and all seventeen bundled extensions still on 2.0.x:
 * required as `*`, they are not core's dependencies, so naming core alone never
 * moves them, and FoF's 2.1 releases then refused to install.
 */
class CoreBundledTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-bundled-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/millwright', 0775, true);
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
    }

    /** @return list<array<string,mixed>> */
    private function lock(): array
    {
        return [
            ['name' => 'flarum/core', 'version' => 'v2.0.2', 'type' => 'library'],
            ['name' => 'flarum/tags', 'version' => 'v2.0.2', 'type' => 'flarum-extension'],
            ['name' => 'flarum/messages', 'version' => 'v2.0.2', 'type' => 'flarum-extension'],
            ['name' => 'flarum/lang-english', 'version' => 'v2.0.0', 'type' => 'flarum-locale'],
            ['name' => 'flarum/font-awesome', 'version' => '7.3.1', 'type' => 'library'],
            ['name' => 'flarum/json-api-server', 'version' => '0.1.5', 'type' => 'library'],
            ['name' => 'flarum/some-old-extension', 'version' => 'v1.8.0', 'type' => 'flarum-extension'],
            ['name' => 'fof/pwa', 'version' => '2.0.0-beta.4', 'type' => 'flarum-extension'],
            ['name' => HandOver::MILLWRIGHT, 'version' => 'v1.26.2', 'type' => 'flarum-extension'],
        ];
    }

    public function test_flarums_own_extensions_and_language_pack_on_cores_line_are_found(): void
    {
        $this->assertSame(['flarum/tags', 'flarum/messages', 'flarum/lang-english'], CoreUpgrade::bundled($this->lock()));

        // The hand-over moves the Extension Manager itself.
        $withManager = array_merge($this->lock(), [['name' => HandOver::EXTENSION_MANAGER, 'version' => 'v2.0.0', 'type' => 'flarum-extension']]);
        $this->assertSame(['flarum/tags', 'flarum/messages', 'flarum/lang-english'], CoreUpgrade::bundled($withManager));
    }

    public function test_the_minor_line_of_a_version(): void
    {
        $this->assertSame('2.0', CoreUpgrade::minorLine('v2.0.2'));
        $this->assertSame('2.1', CoreUpgrade::minorLine('2.1.0-beta.5'));
        $this->assertSame('', CoreUpgrade::minorLine('dev-main'));
    }

    public function test_a_pre_release_requires_them_at_the_target_like_core(): void
    {
        $json = ['require' => ['flarum/core' => '^2.0', 'flarum/tags' => '*', 'flarum/messages' => '*', 'flarum/lang-english' => '*', 'fof/pwa' => '^2.0.0-beta.4']];
        $packages = ['flarum/core', 'fof/pwa', 'flarum/tags', 'flarum/messages', 'flarum/lang-english'];

        $this->assertSame([
            'flarum/core' => '^2.1.0-beta.5',
            'fof/pwa' => '^2.0.0-beta.4@beta',
            'flarum/tags' => '^2.1.0-beta.5',
            'flarum/messages' => '^2.1.0-beta.5',
            'flarum/lang-english' => '^2.1.0-beta.5',
        ], CorePrerelease::requirements($json, 'v2.1.0-beta.5', $packages, CoreUpgrade::bundled($this->lock())));
    }

    public function test_update_flarum_takes_them_along_to_a_new_minor_stable_or_pre_release(): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => ['flarum/core' => '^2.0', 'flarum/tags' => '*', 'flarum/messages' => '*', 'flarum/lang-english' => '*', 'fof/pwa' => '^2.0', HandOver::MILLWRIGHT => '^1.26']]));
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => $this->lock()]));
        $this->updates(['flarum/core' => ['from' => 'v2.0.2', 'to' => 'v2.1.0', 'conflict' => ['fof/pwa' => '<2.1.0']]], ['from' => 'v2.0.2', 'to' => 'v2.1.0-beta.5', 'conflict' => ['fof/pwa' => '<2.1.0']]);

        $this->assertSame(
            [['flarum/core', 'fof/pwa', 'flarum/tags', 'flarum/messages', 'flarum/lang-english', HandOver::EXTENSION_MANAGER, HandOver::MILLWRIGHT], 'v2.1.0', null],
            $this->coreUpdate(['flarum/core'], ['handOver' => true])
        );

        [$packages, , $requirements] = $this->coreUpdate(['flarum/core'], ['prerelease' => true, 'handOver' => true]);
        $this->assertContains('flarum/messages', $packages);
        $this->assertSame('^2.1.0-beta.5', $requirements['flarum/messages']);
        $this->assertSame('^2.1.0-beta.5', $requirements['flarum/lang-english']);
    }

    public function test_a_patch_release_of_flarum_leaves_them_alone(): void
    {
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => $this->lock()]));
        $this->updates(['flarum/core' => ['from' => 'v2.0.2', 'to' => 'v2.0.3', 'conflict' => []]]);

        $this->assertSame([['flarum/core'], '', null], $this->coreUpdate(['flarum/core'], ['handOver' => true]));
    }

    private function updates(array $updates, ?array $prerelease = null): void
    {
        file_put_contents($this->dir.'/millwright/updates.json', json_encode(array_filter([
            'checkedAt' => time(), 'rules' => UpdateCheck::RULES, 'uncheckable' => [], 'tracking' => [], 'updates' => $updates, 'corePrerelease' => $prerelease,
        ], fn ($v) => $v !== null)));
    }

    /** @return array{0: list<string>, 1: string, 2: array<string,string>|null} */
    private function coreUpdate(array $packages, array $body): array
    {
        $reflection = new ReflectionClass(StartController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('paths')->setValue($controller, new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir, 'vendor' => $this->dir]));
        $reflection->getProperty('updates')->setValue($controller, new UpdateCheck(StorageDir::of($this->dir).'/updates.json'));
        $reflection->getProperty('translator')->setValue($controller, EnglishTranslator::make());

        return $reflection->getMethod('coreUpdate')->invoke($controller, $packages, $body);
    }
}
