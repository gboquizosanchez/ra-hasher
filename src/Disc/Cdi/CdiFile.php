<?php

declare(strict_types=1);

namespace Boquizo\RaHasher\Disc\Cdi;

use RuntimeException;
use SplFileInfo;
use SplFileObject;

/**
 * A DiscJuggler (.cdi) image. The sectors of every track (pregap included)
 * lie one after the other from the start of the file, and the descriptor of
 * the sessions and tracks is at its end: the last 8 bytes hold the version
 * and where the descriptor starts, an absolute offset before version 3.5 and
 * the bytes from the end of the file since. The descriptor is read like
 * cdirip does.
 */
final readonly class CdiFile
{
    private const int VERSION_2 = 0x80000004;

    private const int VERSION_3 = 0x80000005;

    private const int VERSION_3_5 = 0x80000006;

    private const int TRAILER_BYTES = 8;

    /** Far more than the descriptor of 99 tracks takes. */
    private const int MAX_DESCRIPTOR_BYTES = 1024 * 1024;

    private const int MAX_TRACKS = 99;

    /** Opens (and closes) the descriptor of every track, twice. */
    private const string TRACK_START_MARK = "\x00\x00\x01\x00\x00\x00\xFF\xFF\xFF\xFF";

    /** The sector sizes by the value the descriptor stores. */
    private const array SECTOR_BYTES = [0 => 2048, 1 => 2336, 2 => 2352, 4 => 2448];

    /** The sectors of pregap before the first track of the disc, MSF 00:02:00 being sector 0. */
    private const int LEAD_IN_SECTORS = 150;

    /**
     * @param  list<array{number: int, session: int, mode: int, sectorBytes: int, pregap: int, length: int, firstSector: int, offset: int}>  $tracks
     */
    private function __construct(
        private SplFileObject $file,
        private array $tracks,
    ) {}

    public static function open(SplFileInfo|string $path): self
    {
        $file = $path instanceof SplFileInfo ? $path->openFile('rb') : new SplFileObject($path, 'rb');
        $fileSize = (int) $file->getSize();

        if ($fileSize < self::TRAILER_BYTES) {
            throw new RuntimeException('The file is too short to be a DiscJuggler image.');
        }

        $file->fseek($fileSize - self::TRAILER_BYTES);
        /** @var array{version: int, offset: int} $trailer */
        $trailer = unpack('Vversion/Voffset', (string) $file->fread(self::TRAILER_BYTES));

        if (! in_array($trailer['version'], [self::VERSION_2, self::VERSION_3, self::VERSION_3_5], true)) {
            throw new RuntimeException('The file is not a DiscJuggler image.');
        }

        $descriptorStart = $trailer['version'] === self::VERSION_3_5 ? $fileSize - $trailer['offset'] : $trailer['offset'];
        $descriptorBytes = $fileSize - self::TRAILER_BYTES - $descriptorStart;

        if ($trailer['offset'] === 0 || $descriptorStart < 0 || $descriptorBytes <= 0 || $descriptorBytes > self::MAX_DESCRIPTOR_BYTES) {
            throw new RuntimeException('The DiscJuggler descriptor is out of the file.');
        }

        $file->fseek($descriptorStart);
        $descriptor = new CdiDescriptor((string) $file->fread($descriptorBytes));

        return new self($file, self::readTracks($descriptor, $trailer['version'], $descriptorStart));
    }

    /**
     * @return list<array{number: int, session: int, mode: int, sectorBytes: int, pregap: int, length: int, firstSector: int, offset: int}>
     */
    public function tracks(): array
    {
        return $this->tracks;
    }

    /**
     * Up to the bytes at the offset of the file, fewer when it ends first.
     *
     * @param  positive-int  $bytes
     */
    public function read(int $offset, int $bytes): string
    {
        $this->file->fseek($offset);

        return (string) $this->file->fread($bytes);
    }

    /**
     * Every track of every session, numbered from 1 across the sessions. The
     * first sector of a track is the one after its pregap, as a logical block
     * address; its offset is where that sector starts in the file.
     *
     * @return list<array{number: int, session: int, mode: int, sectorBytes: int, pregap: int, length: int, firstSector: int, offset: int}>
     */
    private static function readTracks(CdiDescriptor $descriptor, int $version, int $dataBytes): array
    {
        $sessions = $descriptor->uint16();
        $tracks = [];
        $position = 0;

        for ($session = 1; $session <= $sessions; $session++) {
            $trackCount = $descriptor->uint16();

            for ($index = 0; $index < $trackCount; $index++) {
                if (count($tracks) === self::MAX_TRACKS) {
                    throw new RuntimeException('The DiscJuggler image has more than ' . self::MAX_TRACKS . ' tracks.');
                }

                $track = self::readTrack($descriptor, $version);
                $trackBytes = $track['total'] * $track['sectorBytes'];

                if ($track['total'] < $track['pregap'] + $track['length'] || $position + $trackBytes > $dataBytes) {
                    throw new RuntimeException('The DiscJuggler track ' . (count($tracks) + 1) . ' is truncated.');
                }

                $tracks[] = [
                    'number' => count($tracks) + 1,
                    'session' => $session,
                    'mode' => $track['mode'],
                    'sectorBytes' => $track['sectorBytes'],
                    'pregap' => $track['pregap'],
                    'length' => $track['length'],
                    'firstSector' => $track['lba'] + $track['pregap'] - self::LEAD_IN_SECTORS,
                    'offset' => $position + $track['pregap'] * $track['sectorBytes'],
                ];
                $position += $trackBytes;
            }

            $descriptor->skip($version === self::VERSION_2 ? 12 : 13);
        }

        return $tracks;
    }

    /**
     * The fields of a track descriptor that place its sectors (CDI_read_track
     * of cdirip), skipping the extra blocks newer DiscJuggler versions add.
     *
     * @return array{mode: int, sectorBytes: int, pregap: int, length: int, lba: int, total: int}
     */
    private static function readTrack(CdiDescriptor $descriptor, int $version): array
    {
        if ($descriptor->uint32() !== 0) {
            $descriptor->skip(8);
        }

        if ($descriptor->bytes(10) !== self::TRACK_START_MARK || $descriptor->bytes(10) !== self::TRACK_START_MARK) {
            throw new RuntimeException('The DiscJuggler track descriptor has no start mark.');
        }

        $descriptor->skip(4);
        $descriptor->skip($descriptor->uint8() + 19);

        if ($descriptor->uint32() === 0x80000000) {
            $descriptor->skip(8);
        }

        $descriptor->skip(2);
        $pregap = $descriptor->uint32();
        $length = $descriptor->uint32();
        $descriptor->skip(6);
        $mode = $descriptor->uint32();

        if ($mode > 2) {
            throw new RuntimeException('The DiscJuggler track has an unknown mode.');
        }
        $descriptor->skip(12);
        $lba = $descriptor->uint32();
        $total = $descriptor->uint32();
        $descriptor->skip(16);
        $sectorBytes = self::SECTOR_BYTES[$descriptor->uint32()] ?? throw new RuntimeException('The DiscJuggler track has an unknown sector size.');
        $descriptor->skip(29);

        if ($version !== self::VERSION_2) {
            $descriptor->skip(5);

            if ($descriptor->uint32() === 0xFFFFFFFF) {
                $descriptor->skip(78);
            }
        }

        return ['mode' => $mode, 'sectorBytes' => $sectorBytes, 'pregap' => $pregap, 'length' => $length, 'lba' => $lba, 'total' => $total];
    }
}
