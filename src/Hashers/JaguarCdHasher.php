<?php

declare(strict_types=1);

namespace Boquizo\RaHasher\Hashers;

use Boquizo\RaHasher\Disc\Cdi\CdiFile;
use Boquizo\RaHasher\Disc\Cdi\CdiTrack;
use Boquizo\RaHasher\Disc\DiscTrack;
use Boquizo\RaHasher\Disc\SpecialTrack;
use Boquizo\RaHasher\GameHasher;
use Closure;
use Override;
use SplFileInfo;

/**
 * MD5 of the boot executable of an Atari Jaguar CD disc, found after the
 * ATARI APPROVED DATA HEADER of the first sector of the second session; on
 * a homebrew disc that boots the shared loader, of the program after the
 * KART data of track 2 instead (rc_hash_jaguar_cd). Only DiscJuggler (.cdi)
 * images are read, the other formats are left to RAHasher.
 *
 * Unlike rcheevos, which gives up, an image whose first sector of the second
 * session is empty is read from the next one: some dumps carry one empty
 * sector ahead of the data and hash as the same disc without it.
 */
final readonly class JaguarCdHasher implements GameHasher
{
    /** Jaguar CD data lies in audio tracks, read as whole raw sectors. */
    private const int SECTOR_BYTES = 2352;

    /** The header the boot executable follows, as stored and with its 16-bit words swapped. */
    private const string HEADER = 'ATARI APPROVED DATA HEADER ATRI ';

    private const string SWAPPED_HEADER = 'TARA IPARPVODED TA AEHDAREA RT I';

    /** The header follows 64 bytes of ATRI or TAIR repeated. */
    private const int FIRST_HEADER_OFFSET = 64;

    /** The boot executable every homebrew disc starts with (byteswapped), whose game is in track 2. */
    private const string HOMEBREW_LOADER_HASH = '254487b59ab21bc005338e85cbf9fd2f';

    private const int HOMEBREW_TRACK = 2;

    private const int KART_OFFSET = 0x5E;

    private const string SWAPPED_KART = 'RT!IRTKA';

    private const int HOMEBREW_SIZE_OFFSET = 0xA6;

    /**
     * @param  string  $homebrewLoaderHash  the hash that stands for the shared homebrew loader instead of the fixed one; it only applies to a byteswapped disc
     */
    public function __construct(
        private string $homebrewLoaderHash = self::HOMEBREW_LOADER_HASH,
    ) {}

    #[Override]
    public function hash(SplFileInfo $file): ?string
    {
        if (mb_strtolower($file->getExtension()) !== 'cdi') {
            return null;
        }

        $cdi = CdiFile::open($file);

        return $this->hashDisc(fn (int|SpecialTrack $track): DiscTrack => CdiTrack::open($cdi, $track));
    }

    /**
     * Null when rcheevos would not manage to hash the disc.
     *
     * @param  Closure(int|SpecialTrack): DiscTrack  $openTrack  opens a track of the disc, throwing a RuntimeException when it has none
     */
    public function hashDisc(Closure $openTrack): ?string
    {
        $track = $openTrack(SpecialTrack::FirstOfSecondSession);
        $sector = $track->firstSector();
        $buffer = $this->readBuffer($track, $sector);

        if ($buffer === null) {
            return null;
        }

        $boot = $this->findBoot($buffer);

        if ($boot === null && mb_ltrim($buffer, "\0", '8bit') === '') {
            $buffer = $this->readBuffer($track, ++$sector);
            $boot = $buffer === null ? null : $this->findBoot($buffer);
        }

        if ($buffer === null || $boot === null) {
            return null;
        }

        ['offset' => $offset, 'size' => $size, 'byteswapped' => $byteswapped] = $boot;
        $hash = $this->hashExecutable($track, $sector, $buffer, $offset + 4, $size, $byteswapped);

        if ($hash !== $this->homebrewLoaderHash || ! $byteswapped) {
            return $hash;
        }

        $track = $openTrack(self::HOMEBREW_TRACK);
        $sector = $track->firstSector();
        $buffer = $this->readBuffer($track, $sector);

        if ($buffer === null || mb_substr($buffer, self::KART_OFFSET, 8, '8bit') !== self::SWAPPED_KART) {
            return null;
        }

        return $this->hashExecutable($track, $sector, $buffer, self::HOMEBREW_SIZE_OFFSET + 4, $this->swappedSize($buffer, self::HOMEBREW_SIZE_OFFSET), true);
    }

    /** A raw sector, null when the read does not return it whole. */
    private function readBuffer(DiscTrack $track, int $sector): ?string
    {
        $buffer = $track->readSector($sector, self::SECTOR_BYTES);

        return mb_strlen($buffer, '8bit') === self::SECTOR_BYTES ? $buffer : null;
    }

    /**
     * Where the size of the boot executable is, the size and whether the
     * sector is byteswapped, null without a header or with a size of zero.
     *
     * @return array{offset: int, size: int, byteswapped: bool}|null
     */
    private function findBoot(string $buffer): ?array
    {
        $headerBytes = mb_strlen(self::HEADER, '8bit');

        for ($index = self::FIRST_HEADER_OFFSET; $index < self::SECTOR_BYTES - $headerBytes - 12; $index++) {
            $candidate = mb_substr($buffer, $index, $headerBytes, '8bit');
            $offset = $index + $headerBytes + 4;

            if ($candidate === self::SWAPPED_HEADER) {
                $size = $this->swappedSize($buffer, $offset);

                return $size === 0 ? null : ['offset' => $offset, 'size' => $size, 'byteswapped' => true];
            }

            if ($candidate === self::HEADER) {
                /** @var array{1: int} $size */
                $size = unpack('N', $buffer, $offset);

                return $size[1] === 0 ? null : ['offset' => $offset, 'size' => $size[1], 'byteswapped' => false];
            }
        }

        return null;
    }

    /** A big endian 32-bit value stored with its 16-bit words byteswapped. */
    private function swappedSize(string $buffer, int $offset): int
    {
        /** @var array{1: int, 2: int} $words */
        $words = unpack('v2', $buffer, $offset);

        return ($words[1] << 16) | $words[2];
    }

    /**
     * Hashes the size bytes from the offset of the sector on, swapping the
     * 16-bit words of every sector first when the disc is byteswapped. Null
     * when the track ends first.
     */
    private function hashExecutable(DiscTrack $track, int $sector, string $buffer, int $offset, int $size, bool $byteswapped): ?string
    {
        $context = hash_init('md5');
        $size = min($size, self::MAX_BUFFER_SIZE);

        while (true) {
            if ($byteswapped) {
                $buffer = pack('n*', ...unpack('v*', $buffer));
            }

            $remaining = self::SECTOR_BYTES - $offset;

            if ($remaining >= $size) {
                hash_update($context, mb_substr($buffer, $offset, $size, '8bit'));

                return hash_final($context);
            }

            hash_update($context, mb_substr($buffer, $offset, null, '8bit'));
            $size -= $remaining;
            $offset = 0;
            $buffer = $track->readSector(++$sector, self::SECTOR_BYTES);

            if (mb_strlen($buffer, '8bit') !== self::SECTOR_BYTES) {
                return null;
            }
        }
    }
}
