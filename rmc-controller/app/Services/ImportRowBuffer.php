<?php

namespace App\Services;

/** Disk-backed source rows. Only byte offsets remain in memory. */
class ImportRowBuffer implements \ArrayAccess, \Countable, \IteratorAggregate
{
    private \SplTempFileObject $file;

    private array $offsets = [];

    public function __construct()
    {
        $this->file = new \SplTempFileObject(0);
    }

    public function count(): int
    {
        return count($this->offsets);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->offsets[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        if (! $this->offsetExists($offset)) {
            throw new \OutOfBoundsException('Missing buffered row.');
        }
        $this->file->fseek($this->offsets[$offset]);

        return json_decode($this->file->fgets(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $offset ??= count($this->offsets);
        if (! is_int($offset) || $offset < 0 || $offset > count($this->offsets)) {
            throw new \InvalidArgumentException('Invalid buffered row offset.');
        }
        $this->file->fseek(0, SEEK_END);
        $position = $this->file->ftell();
        $encoded = json_encode($value, JSON_THROW_ON_ERROR)."\n";
        if ($this->file->fwrite($encoded) !== strlen($encoded)) {
            throw new \RuntimeException('Ruang penyimpanan sementara import tidak cukup.');
        }
        $this->offsets[$offset] = $position;
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('Buffered rows cannot be removed.');
    }

    public function getIterator(): \Traversable
    {
        for ($i = 0; $i < count($this->offsets); $i++) {
            yield $i => $this[$i];
        }
    }

    public function column(string $path, ?callable $filter = null): array
    {
        $values = [];
        foreach ($this as $row) {
            if ($filter === null || $filter($row)) {
                $values[] = data_get($row, $path);
            }
        }

        return $values;
    }
}
