<?php

declare(strict_types=1);

namespace OctaVideo\Tests;

use OctaVideo\Exception\InvalidArgumentException;
use OctaVideo\Internal\TransportFailure;
use OctaVideo\OctaVideo;
use OctaVideo\Tests\Support\ClientTestCase;
use OctaVideo\Tests\Support\FakeTransport;
use OctaVideo\Tests\Support\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/** The key goes in the Authorization header, and nowhere else the SDK controls. */
final class KeySecrecyTest extends ClientTestCase
{
    private const KEY = 'ovk_test-key-that-must-never-leak';

    public function testAKeyWithACharacterAKeyNeverHasIsRefusedWithoutTheKeyInTheMessage(): void
    {
        foreach (["ovk_abc\ndef", 'ovk_abc def', "ovk_abc\u{00e9}", "\"ovk_abc\x7f\"", "ovk_ab\0c", "ovk_abc\tx"] as $key) {
            $e = self::thrown(InvalidArgumentException::class, fn () => new OctaVideo('lib', $key));
            self::assertStringNotContainsString('ovk_ab', $e->getMessage());
            self::assertStringContainsString('apiKey has a character', $e->getMessage());
        }
    }

    public function testTrimsTheSpacesAroundAKeyAsAnEnvFileCanLeaveThem(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::otp('created')));
        $this->client($transport, ['apiKey' => "  {$this->key()}\n"])->createOtp('v');
        self::assertSame('Bearer ' . self::KEY, $transport->last()->header('authorization'));
    }

    public function testIsNotInVarDumpPrintRVarExportAnArrayCastOrJson(): void
    {
        $octa = $this->client(new FakeTransport());
        ob_start();
        var_dump($octa);
        $dumped = (string) ob_get_clean();
        self::assertStringContainsString(Fixtures::LIBRARY_ID, $dumped, 'var_dump shows the settings');

        $views = [
            'var_dump' => $dumped,
            'print_r' => print_r($octa, true),
            'var_export' => var_export($octa, true),
            '(array)' => print_r((array) $octa, true),
            'json_encode' => (string) json_encode($octa),
            'debug_zval_refcount' => print_r(get_object_vars($octa), true),
        ];
        foreach ($views as $how => $text) {
            self::assertStringNotContainsString(self::KEY, $text, $how);
            self::assertStringNotContainsString('test-key', $text, $how);
        }
    }

    public function testCantBeSerializedTheKeyWouldGoWithIt(): void
    {
        $octa = $this->client(new FakeTransport());
        try {
            serialize($octa);
            self::fail('serialize() went through');
        } catch (\LogicException $e) {
            self::assertStringContainsString("can't be serialized", $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testAClonedClientKeepsItsKey(): void
    {
        $transport = new FakeTransport(Fixtures::answer(Fixtures::otp('created')));
        $copy = clone $this->client($transport);
        $copy->createOtp('v');
        self::assertSame('Bearer ' . self::KEY, $transport->last()->header('authorization'));
    }

    public function testIsNotInTheExceptionsOfAFailedCallTheirMessagesOrTraces(): void
    {
        $down = new TransportFailure(false, 'cURL error 7: Failed to connect');
        $refused = Fixtures::answer(Fixtures::otp('invalid-api-key'));
        foreach ([[$down, $down, $down], [$refused]] as $answers) {
            $octa = $this->client(new FakeTransport(...$answers));
            try {
                $octa->createOtp('v');
                self::fail('no exception');
            } catch (\Throwable $e) {
                for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                    self::assertStringNotContainsString(self::KEY, $x->getMessage());
                    self::assertStringNotContainsString(self::KEY, $x->getTraceAsString());
                    self::assertStringNotContainsString(self::KEY, print_r($x->getTrace(), true));
                }
            }
        }
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function constructorFailures(): iterable
    {
        yield 'no library ID' => [static fn () => new OctaVideo(' ', self::KEY)];
        yield 'a timeout out of range' => [static fn () => new OctaVideo('lib', self::KEY, timeout: -1.0)];
        yield 'a plain-http API URL' => [static fn () => new OctaVideo('lib', self::KEY, apiUrl: 'http://api.example.com')];
        yield 'a key with a space' => [static fn () => new OctaVideo('lib', self::KEY . ' x')];
    }

    /**
     * Not in the trace of an exception thrown while the client is made, whatever the PHP version: the constructor
     * takes the key out of its argument before anything can throw (PHP 8.1 ignores #[\SensitiveParameter]).
     */
    #[DataProvider('constructorFailures')]
    public function testIsNotInTheTraceOfAnExceptionFromTheConstructor(\Closure $make): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $e = self::thrown(InvalidArgumentException::class, $make);
            self::assertStringNotContainsString('ovk_test', $e->getMessage());
            self::assertStringNotContainsString('ovk_test', $e->getTraceAsString());
            self::assertStringNotContainsString('ovk_test', print_r($e->getTrace(), true));
            if (PHP_VERSION_ID >= 80200) {
                self::assertStringContainsString('SensitiveParameterValue', print_r($e->getTrace(), true));
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
        }
    }

    private function key(): string
    {
        return self::KEY;
    }
}
