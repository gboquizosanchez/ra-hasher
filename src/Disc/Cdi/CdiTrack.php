<?php

declare(strict_types=1);

namespace Boquizo\RaHasher\Disc\Cdi;

use Boquizo\RaHasher\Disc\Chd\SectorLayout;
use Boquizo\RaHasher\Disc\DiscTrack;
use Boquizo\RaHasher\Disc\SpecialTrack;
use RuntimeException;
use SplFileInfo;

/**
 * A track of a DiscJuggler image. Its sectors are read from the first one
 * of its pregap to its last one, like the track of a cue sheet whose every
 * track has its own file: a read stops at the end of the track.
 */
final readonly class CdiTrack implements DiscTrack
{
    private const int AUDIO = 0;

    private const int MODE_1 = 1;

    private const int MODE_2 = 2;

    private function __construct(
        private CdiFile $cdi,
        private int $firstSector,
        private int $pregap,
        private int $length,
        private int $offset,
        private int $sectorBytes,
        private SectorLayout $layout,
    ) {}

    /**
     * Opens the numbered track or the first track of the second session; the
     * other special tracks are not looked for.
     */
    public static function open(SplFileInfo|string|CdiFile $source, int|SpecialTrack $track): self
    {
        $cdi = $source instanceof CdiFile ? $source : CdiFile::open($source);

        foreach ($cdi->tracks() as $candidate) {
            if ($track === SpecialTrack::FirstOfSecondSession ? $candidate['session'] === 2 : $candidate['number'] === $track) {
                return new self(
                    $cdi,
                    $candidate['firstSector'],
                    $candidate['pregap'],
                    $candidate['length'],
                    $candidate['offset'],
                    $candidate['sectorBytes'],
                    self::layout($candidate['mode'], $candidate['sectorBytes']),
                );
            }
        }

        throw new RuntimeException('The DiscJuggler image has no ' . ($track instanceof SpecialTrack ? $track->name . ' track' : 'track ' . $track) . '.');
    }

    /**
     * @param  int<0, max>  $bytes
     */
    public function readSector(int $sector, int $bytes): string
    {
        $index = $sector - $this->firstSector;

        if ($index < -$this->pregap || $index >= $this->length) {
            return '';
        }

        $data = '';

        while ($bytes > 0 && $index < $this->length) {
            $data .= $this->cdi->read($this->offset + $index * $this->sectorBytes + $this->layout->headerBytes, min($bytes, $this->layout->dataBytes));
            $bytes -= $this->layout->dataBytes;
            $index++;
        }

        return $data;
    }

    public function firstSector(): int
    {
        return $this->firstSector;
    }

    /**
     * The whole sector of an audio track, the user data of a data track: the
     * mode 1 data after its header, the mode 2 form 1 data after its header
     * and subheader. Sectors of 2448 bytes carry 96 bytes of subcode after
     * the 2352 of a raw sector.
     */
    private static function layout(int $mode, int $sectorBytes): SectorLayout
    {
        return match (true) {
            $mode === self::AUDIO && $sectorBytes >= 2352 => SectorLayout::raw(),
            ($mode === self::MODE_1 || $mode === self::MODE_2) && $sectorBytes === 2048 => new SectorLayout(0, 2048),
            $mode === self::MODE_1 && $sectorBytes >= 2352 => new SectorLayout(16, 2048),
            $mode === self::MODE_2 && $sectorBytes === 2336 => new SectorLayout(8, 2048),
            $mode === self::MODE_2 && $sectorBytes >= 2352 => new SectorLayout(24, 2048),
            default => throw new RuntimeException('DiscJuggler tracks of mode ' . $mode . ' with ' . $sectorBytes . '-byte sectors are not supported.'),
        };
    }
}
