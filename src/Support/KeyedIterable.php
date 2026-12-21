<?php

declare(strict_types=1);

namespace GouveaTech\Cache\Support;

use Iterator;

/** Preserves numeric-looking string keys that PHP arrays would coerce to integers. */
/** @implements Iterator<string, mixed> */
final class KeyedIterable implements Iterator
{
    /** @var list<array{string, mixed}> */
    private array $entries = [];

    private int $position = 0;

    /** @param iterable<array{string, mixed}> $entries */
    public function __construct(iterable $entries)
    {
        $positions = [];
        foreach ($entries as [$key, $value]) {
            $encodedKey = base64_encode($key);
            if (array_key_exists($encodedKey, $positions)) {
                $this->entries[$positions[$encodedKey]] = [$key, $value];
                continue;
            }
            $positions[$encodedKey] = count($this->entries);
            $this->entries[] = [$key, $value];
        }
    }

    public function current(): mixed
    {
        return $this->entries[$this->position][1] ?? null;
    }

    public function key(): string
    {
        return $this->entries[$this->position][0] ?? '';
    }

    public function next(): void
    {
        ++$this->position;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function valid(): bool
    {
        return array_key_exists($this->position, $this->entries);
    }
}
