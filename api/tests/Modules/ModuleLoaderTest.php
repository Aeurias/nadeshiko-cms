<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace App\Tests\Modules;

use App\Modules\ModuleInterface;
use App\Modules\ModuleLoader;
use App\Modules\ModuleRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ModuleLoaderTest extends TestCase
{
    private string $directory;
    private string $errorLog;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/cms-modules-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->previousErrorLog = ini_get('error_log');
        $this->errorLog = tempnam(sys_get_temp_dir(), 'cms-modules-error-log-');
        ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        unlink($this->errorLog);
        foreach ($this->paths($this->directory . '/*/*') as $file) {
            unlink($file);
        }
        foreach ($this->paths($this->directory . '/*') as $dir) {
            rmdir($dir);
        }
        rmdir($this->directory);
    }

    public function testLoadsModulesInNameOrderAndRegistersTheirHooks(): void
    {
        $this->writeModule('b-second', "<?php return new \\App\\Tests\\Modules\\LoaderTestModule('b-second');");
        $this->writeModule('a-first', "<?php return new \\App\\Tests\\Modules\\LoaderTestModule('a-first');");
        $registry = new ModuleRegistry();
        $registry->on('value', static fn (mixed $value): mixed => $value . '+core');

        $loaded = (new ModuleLoader())->load($this->directory, $registry);

        self::assertSame(['a-first', 'b-second'], $loaded);
        self::assertSame('x+core+a-first+b-second', $registry->filter('value', 'x'));
    }

    public function testSkipsABrokenModuleAndKeepsTheRest(): void
    {
        $this->writeModule('a-broken', "<?php throw new RuntimeException('boom');");
        $this->writeModule('b-wrong-type', "<?php return 'not a module';");
        $this->writeModule('c-good', "<?php return new \\App\\Tests\\Modules\\LoaderTestModule('c-good');");
        $registry = new ModuleRegistry();

        $loaded = (new ModuleLoader())->load($this->directory, $registry);

        self::assertSame(['c-good'], $loaded);
        self::assertSame('x+c-good', $registry->filter('value', 'x'));
        self::assertStringContainsString(
            'nadeshiko-cms: module a-broken failed (RuntimeException); skipped',
            $this->logged(),
        );
        self::assertStringContainsString(
            'nadeshiko-cms: module b-wrong-type did not return a ModuleInterface; skipped',
            $this->logged(),
        );
    }

    public function testFailedRegistrationRollsBackItsHooks(): void
    {
        $this->writeModule('a-failing', "<?php return new \\App\\Tests\\Modules\\FailingLoaderTestModule();");
        $this->writeModule('b-good', "<?php return new \\App\\Tests\\Modules\\LoaderTestModule('b-good');");
        $registry = new ModuleRegistry();
        $registry->on('value', static fn (mixed $value): mixed => $value . '+core');
        FailingLoaderTestModule::$actionCalls = 0;

        $loaded = (new ModuleLoader())->load($this->directory, $registry);

        self::assertSame(['b-good'], $loaded);
        self::assertSame('x+core+b-good', $registry->filter('value', 'x'));
        $registry->dispatch('event');
        self::assertSame(0, FailingLoaderTestModule::$actionCalls);
        self::assertStringContainsString(
            'nadeshiko-cms: module a-failing failed (RuntimeException); skipped',
            $this->logged(),
        );
    }

    public function testLoadsNothingFromAnEmptyOrMissingDirectory(): void
    {
        $registry = new ModuleRegistry();

        self::assertSame([], (new ModuleLoader())->load('', $registry));
        self::assertSame([], (new ModuleLoader())->load($this->directory . '/missing', $registry));
        self::assertSame([], (new ModuleLoader())->load($this->directory, $registry));
    }

    private function writeModule(string $name, string $body): void
    {
        mkdir($this->directory . '/' . $name);
        file_put_contents($this->directory . '/' . $name . '/module.php', $body);
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->errorLog);
    }

    /**
     * @return list<string>
     */
    private function paths(string $pattern): array
    {
        $matches = glob($pattern);

        return $matches === false ? [] : $matches;
    }
}

final class LoaderTestModule implements ModuleInterface
{
    public function __construct(private readonly string $moduleName)
    {
    }

    public function name(): string
    {
        return $this->moduleName;
    }

    public function register(ModuleRegistry $registry): void
    {
        $registry->on('value', fn (mixed $value): mixed => $value . '+' . $this->moduleName);
    }
}

final class FailingLoaderTestModule implements ModuleInterface
{
    public static int $actionCalls = 0;

    public function name(): string
    {
        return 'a-failing';
    }

    public function register(ModuleRegistry $registry): void
    {
        $registry->on('value', static fn (mixed $value): mixed => $value . '+a-failing');
        $registry->action('event', static function (array $payload): void {
            self::$actionCalls++;
        });

        throw new RuntimeException('registration failed');
    }
}
