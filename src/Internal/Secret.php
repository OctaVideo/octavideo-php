<?php

declare(strict_types=1);

namespace OctaVideo\Internal;

/**
 * Holds the API key out of sight. The key isn't one of this object's properties, so `var_dump`, `print_r`,
 * `var_export`, an `(array)` cast and `json_encode` never see it; `serialize` refuses.
 *
 * @internal
 */
final class Secret
{
    /** @var \WeakMap<Secret, string>|null */
    private static ?\WeakMap $values = null;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        self::$values ??= new \WeakMap();
        self::$values[$this] = $value;
    }

    public function value(): string
    {
        return self::$values[$this] ?? '';
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException(
            "An OctaVideo client can't be serialized: it holds the API key. Make a new one where you need it.",
        );
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException("An OctaVideo client can't be unserialized.");
    }

    private function __clone()
    {
    }
}
