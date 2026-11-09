<?php

declare(strict_types=1);

use Boquizo\RaHasher\Disc\Cdi\CdiFile;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cdi-file-' . uniqid();
    mkdir($this->directory);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
    rmdir($this->directory);
});

/** A track of the mode and sector size whose sectors are filled with their letter. */
function cdiTrack(int $mode, int $sectorBytes, int $pregap, string $letters, array $extra = []): array
{
    $data = implode('', array_map(fn (string $letter): string => str_repeat($letter, $sectorBytes), mb_str_split($letters, 1, '8bit')));

    return ['mode' => $mode, 'sectorBytes' => $sectorBytes, 'pregap' => $pregap, 'data' => $data, ...$extra];
}

it('reads the tracks of every session, numbered across the sessions, with their logical first sector and offset', function (int $version, bool $extras): void {
    $path = cdiOnDisk($this->directory, cdiImage([
        [cdiTrack(0, 2352, 150, 'ab'), cdiTrack(1, 2048, 0, 'c')],
        [cdiTrack(0, 2352, 150, 'de')],
    ], $version, $extras));

    expect(CdiFile::open(new SplFileInfo($path))->tracks())->toBe([
        ['number' => 1, 'session' => 1, 'mode' => 0, 'sectorBytes' => 2352, 'pregap' => 150, 'length' => 2, 'firstSector' => 0, 'offset' => 150 * 2352],
        ['number' => 2, 'session' => 1, 'mode' => 1, 'sectorBytes' => 2048, 'pregap' => 0, 'length' => 1, 'firstSector' => 2, 'offset' => 152 * 2352],
        ['number' => 3, 'session' => 2, 'mode' => 0, 'sectorBytes' => 2352, 'pregap' => 150, 'length' => 2, 'firstSector' => 153, 'offset' => 152 * 2352 + 2048 + 150 * 2352],
    ]);
})->with([
    'version 2' => [CDI_VERSION_2, false],
    'version 3' => [CDI_VERSION_3, false],
    'version 3.5' => [CDI_VERSION_3_5, false],
    'version 3.5 with the extra blocks' => [CDI_VERSION_3_5, true],
]);

it('reads the bytes at an offset of the image, fewer when it ends first', function (): void {
    $image = cdiImage([[cdiTrack(1, 2048, 0, 'ab')]]);
    $cdi = CdiFile::open(cdiOnDisk($this->directory, $image));

    expect($cdi->read(2047, 2))->toBe('ab')
        ->and($cdi->read(mb_strlen($image, '8bit') - 4, 10))->toBe(mb_substr($image, -4, null, '8bit'));
});

it('rejects a file that is not a sound DiscJuggler image', function (string $image, string $message): void {
    $path = cdiOnDisk($this->directory, $image);

    expect(fn (): CdiFile => CdiFile::open($path))->toThrow(RuntimeException::class, $message);
})->with([
    'too short' => ['1234567', 'too short'],
    'unknown version' => [str_repeat("\0", 16) . pack('VV', 0x80000007, 8), 'not a DiscJuggler image'],
    'no descriptor offset' => [str_repeat("\0", 16) . pack('VV', CDI_VERSION_3, 0), 'out of the file'],
    'descriptor before the file' => [str_repeat("\0", 16) . pack('VV', CDI_VERSION_3_5, 100), 'out of the file'],
    'descriptor after the trailer' => [str_repeat("\0", 16) . pack('VV', CDI_VERSION_3, 16), 'out of the file'],
    'descriptor too big' => [str_repeat("\0", 1024 * 1024 + 2) . pack('VV', CDI_VERSION_3, 1), 'out of the file'],
    'truncated descriptor' => [mb_substr(cdiImage([[cdiTrack(1, 2048, 0, 'a')]], CDI_VERSION_3), 0, -60, '8bit') . pack('VV', CDI_VERSION_3, 2048), 'truncated'],
    'no start mark' => [str_replace("\xFF\xFF\xFF\xFF", "\xFF\xFF\xFF\xFE", cdiImage([[cdiTrack(1, 2048, 0, 'a')]])), 'no start mark'],
    'unknown mode' => [cdiImage([[cdiTrack(1, 2048, 0, 'a'), cdiTrack(7, 2352, 0, 'b')]]), 'unknown mode'],
    'unknown sector size' => [cdiImage([[cdiTrack(1, 2048, 0, 'a', ['sectorSizeValue' => 3])]]), 'unknown sector size'],
    'pregap and data longer than the track' => [cdiImage([[cdiTrack(1, 2048, 1, 'a', ['total' => 1])]]), 'truncated'],
    'track past the data' => [cdiImage([[cdiTrack(1, 2048, 0, 'a', ['total' => 2])]]), 'truncated'],
    'more than 99 tracks' => [cdiImage([array_fill(0, 100, cdiTrack(0, 2352, 0, ''))]), 'more than 99 tracks'],
]);
