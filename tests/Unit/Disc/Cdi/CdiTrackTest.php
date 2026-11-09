<?php

declare(strict_types=1);

use Boquizo\RaHasher\Disc\Cdi\CdiFile;
use Boquizo\RaHasher\Disc\Cdi\CdiTrack;
use Boquizo\RaHasher\Disc\SpecialTrack;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cdi-track-' . uniqid();
    mkdir($this->directory);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
    rmdir($this->directory);
});

/** A disc of an audio track in each of two sessions, the second one with a pregap. */
function twoSessionCdi(string $directory): CdiFile
{
    return CdiFile::open(cdiOnDisk($directory, cdiImage([
        [cdiTrack(0, 2352, 150, 'ab')],
        [cdiTrack(0, 2352, 2, 'cde'), cdiTrack(0, 2352, 0, 'f')],
    ])));
}

it('opens a track by its number or the first track of the second session', function (int|SpecialTrack $track, int $firstSector, string $letter): void {
    $opened = CdiTrack::open(twoSessionCdi($this->directory), $track);

    expect($opened->firstSector())->toBe($firstSector)
        ->and($opened->readSector($firstSector, 1))->toBe($letter);
})->with([
    'track 1' => [1, 0, 'a'],
    'track 3' => [3, 7, 'f'],
    'first of the second session' => [SpecialTrack::FirstOfSecondSession, 4, 'c'],
]);

it('opens the image from its path, numbering the sectors of a track without pregap from 150 before the first data sector', function (): void {
    $path = cdiOnDisk($this->directory, cdiImage([[cdiTrack(0, 2352, 0, 'a')]]));

    expect(CdiTrack::open($path, 1)->readSector(-150, 3))->toBe('aaa')
        ->and(CdiTrack::open(new SplFileInfo($path), 1)->readSector(-150, 3))->toBe('aaa');
});

it('throws for a track the image does not have', function (int|SpecialTrack $track, string $message): void {
    $cdi = CdiFile::open(cdiOnDisk($this->directory, cdiImage([[cdiTrack(0, 2352, 0, 'a')]])));

    expect(fn (): CdiTrack => CdiTrack::open($cdi, $track))->toThrow(RuntimeException::class, $message);
})->with([
    'track 2' => [2, 'no track 2'],
    'second session' => [SpecialTrack::FirstOfSecondSession, 'no FirstOfSecondSession track'],
]);

it('reads whole raw sectors of audio tracks, carrying on into the next ones up to the end of the track', function (): void {
    $track = CdiTrack::open(twoSessionCdi($this->directory), SpecialTrack::FirstOfSecondSession);

    expect($track->readSector(4, 2352 + 2))->toBe(str_repeat('c', 2352) . 'dd')
        ->and($track->readSector(6, 5000))->toBe(str_repeat('e', 2352))
        ->and($track->readSector(2, 3))->toBe("\0\0\0")
        ->and($track->readSector(1, 3))->toBe('')
        ->and($track->readSector(7, 3))->toBe('');
});

it('reads the user data of data sectors', function (int $mode, int $sectorBytes, int $headerBytes): void {
    $sector = fn (string $letter): string => str_repeat('h', $headerBytes) . str_repeat($letter, 2048) . str_repeat('t', $sectorBytes - $headerBytes - 2048);
    $cdi = CdiFile::open(cdiOnDisk($this->directory, cdiImage([[['mode' => $mode, 'sectorBytes' => $sectorBytes, 'pregap' => 0, 'data' => $sector('a') . $sector('b')]]])));

    $track = CdiTrack::open($cdi, 1);

    expect($track->readSector($track->firstSector(), 2050))->toBe(str_repeat('a', 2048) . 'bb');
})->with([
    'mode 1 cooked' => [1, 2048, 0],
    'mode 1 raw' => [1, 2352, 16],
    'mode 1 raw with subcode' => [1, 2448, 16],
    'mode 2 cooked' => [2, 2048, 0],
    'mode 2 without sync' => [2, 2336, 8],
    'mode 2 raw' => [2, 2352, 24],
]);

it('reads raw audio sectors stored with their subcode', function (): void {
    $cdi = CdiFile::open(cdiOnDisk($this->directory, cdiImage([[['mode' => 0, 'sectorBytes' => 2448, 'pregap' => 0, 'data' => str_repeat('a', 2352) . str_repeat('s', 96) . str_repeat('b', 2448)]]])));

    $track = CdiTrack::open($cdi, 1);

    expect($track->readSector($track->firstSector(), 2353))->toBe(str_repeat('a', 2352) . 'b');
});

it('rejects tracks of unsupported modes or sector sizes', function (int $mode, int $sectorBytes): void {
    $cdi = CdiFile::open(cdiOnDisk($this->directory, cdiImage([[cdiTrack($mode, $sectorBytes, 0, 'a')]])));

    expect(fn (): CdiTrack => CdiTrack::open($cdi, 1))->toThrow(RuntimeException::class, 'not supported');
})->with([
    'cooked audio' => [0, 2048],
    'mode 1 without sync' => [1, 2336],
]);
