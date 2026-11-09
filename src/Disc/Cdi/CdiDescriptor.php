<?php

declare(strict_types=1);

namespace Boquizo\RaHasher\Disc\Cdi;

use RuntimeException;

/**
 * The descriptor of a DiscJuggler image, read field by field from the
 * start. Its numbers are little endian.
 */
final class CdiDescriptor
{
    private int $position = 0;

    public function __construct(
        private readonly string $data,
    ) {}

    /**
     * @param  int<0, max>  $bytes
     */
    public function bytes(int $bytes): string
    {
        $this->skip($bytes);

        return mb_substr($this->data, $this->position - $bytes, $bytes, '8bit');
    }

    public function uint8(): int
    {
        return ord($this->bytes(1));
    }

    public function uint16(): int
    {
        /** @var array{1: int} $value */
        $value = unpack('v', $this->bytes(2));

        return $value[1];
    }

    public function uint32(): int
    {
        /** @var array{1: int} $value */
        $value = unpack('V', $this->bytes(4));

        return $value[1];
    }

    /**
     * @param  int<0, max>  $bytes
     */
    public function skip(int $bytes): void
    {
        if ($this->position + $bytes > mb_strlen($this->data, '8bit')) {
            throw new RuntimeException('The DiscJuggler descriptor is truncated.');
        }

        $this->position += $bytes;
    }
}
