<?php

declare(strict_types=1);

namespace OctaVideo\Tests\Support;

use OctaVideo\Internal\Runtime;
use OctaVideo\OctaVideo;
use PHPUnit\Framework\TestCase;

abstract class ClientTestCase extends TestCase
{
    protected FakeClock $clock;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
    }

    /**
     * A client on fakes: the transport's answers, this test's clock, and a putter.
     *
     * @param array<string, mixed> $options Other constructor arguments, by name.
     */
    protected function client(FakeTransport $transport, array $options = [], ?FakePutter $putter = null): OctaVideo
    {
        $putter ??= new FakePutter();
        $runtime = new Runtime($transport, $this->clock, static fn () => $putter);
        /** @phpstan-ignore argument.type (named arguments from the test) */
        return new OctaVideo(...['libraryId' => Fixtures::LIBRARY_ID, 'apiKey' => Fixtures::API_KEY, 'runtime' => $runtime, ...$options]);
    }

    /** Runs `$call` and returns what it threw, failing the test when it threw nothing or something else. */
    protected static function thrown(string $class, callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e, "Threw {$e->getMessage()}");
            return $e;
        }
        self::fail("Nothing thrown: expected a {$class}.");
    }
}
