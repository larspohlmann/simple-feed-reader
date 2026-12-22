<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Service\Social\Media\Exception\VideoUnreadableException;
use App\Service\Social\Media\VideoLocationBlanking;
use App\Tests\Support\Mp4Files;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoLocationBlankingTest extends TestCase
{
    private const string LOCATION = '+52.5200+013.4050/';
    private const string ISO_KEY = 'com.apple.quicktime.location.ISO6709';

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->paths);
        $this->paths = [];
    }

    #[DataProvider('realFiles')]
    public function testTheLocationIsGoneAndNothingElseMoved(string $fixture, string $mimeType): void
    {
        $before = (string) file_get_contents(__DIR__ . '/../../../Fixtures/social/' . $fixture);
        self::assertStringContainsString(self::LOCATION, $before);

        $after = $this->blank($before, $mimeType);

        self::assertStringNotContainsString(self::LOCATION, $after);
        self::assertSame(\strlen($before), \strlen($after));
        self::assertNotSame('', self::contentOf($before, 'mdat'));
        self::assertSame(
            hash('sha256', self::contentOf($before, 'mdat')),
            hash('sha256', self::contentOf($after, 'mdat')),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function realFiles(): iterable
    {
        yield 'mp4 with a ©xyz box' => ['video-with-location.mp4', 'video/mp4'];
        yield 'mov with Apple keys and a 3GPP box' => ['video-with-location.mov', 'video/quicktime'];
    }

    public function testThe3gppCoordinatesAreBlanked(): void
    {
        $coordinates = pack('NN', (int) (13.405 * 65536), (int) (52.52 * 65536));
        $location = Mp4Files::box('loci', "\0\0\0\0", pack('n', 0x55C4), "\0\0", $coordinates, "earth\0\0");

        $after = $this->blank(Mp4Files::movie(Mp4Files::box('udta', $location)));

        self::assertSame(
            Mp4Files::movie(Mp4Files::box('udta', Mp4Files::box('loci', "\0\0\0\0", str_repeat(' ', 19)))),
            $after,
        );
    }

    /** @param \Closure(string ...): string $movie */
    #[DataProvider('appleLayouts')]
    public function testAppleKeysAreBlankedAndOtherKeysStay(\Closure $movie): void
    {
        $keys = Mp4Files::keys(
            self::ISO_KEY,
            'com.apple.quicktime.location.accuracy.horizontal',
            'com.apple.quicktime.make',
            'location',
            'location-eng',
        );
        $before = Mp4Files::items(self::LOCATION, '4.7', 'Apple', self::LOCATION, self::LOCATION);
        $blanked = str_repeat(' ', \strlen(self::LOCATION));
        $after = Mp4Files::items($blanked, '   ', 'Apple', $blanked, $blanked);

        self::assertSame($movie($keys, $after), $this->blank($movie($keys, $before)));
    }

    /** @return iterable<string, array{\Closure}> */
    public static function appleLayouts(): iterable
    {
        yield 'plain meta in the movie' => [static fn (string ...$boxes): string => Mp4Files::movie(
            Mp4Files::plainMetadata(...$boxes),
        )];
        yield 'full meta in the movie' => [static fn (string ...$boxes): string => Mp4Files::movie(
            Mp4Files::fullMetadata(...$boxes),
        )];
        yield 'meta in a track' => [static fn (string ...$boxes): string => Mp4Files::movie(
            Mp4Files::box('trak', Mp4Files::plainMetadata(...$boxes)),
        )];
        yield 'meta in the user data' => [static fn (string ...$boxes): string => Mp4Files::movie(
            Mp4Files::box('udta', Mp4Files::fullMetadata(...$boxes)),
        )];
    }

    public function testEveryLocationTextIsBlanked(): void
    {
        $userData = static fn (string $text): string => Mp4Files::box(
            'udta',
            Mp4Files::locationText($text),
            "\0\0\0\0",
        );
        $blanked = str_repeat(' ', \strlen(self::LOCATION));

        $after = $this->blank(Mp4Files::movie(
            $userData(self::LOCATION),
            Mp4Files::box('trak', $userData(self::LOCATION)),
        ));

        self::assertSame(
            Mp4Files::movie($userData($blanked), Mp4Files::box('trak', $userData($blanked))),
            $after,
        );
    }

    public function testAnItunesLocationItemIsBlanked(): void
    {
        $movie = static fn (string $value): string => Mp4Files::movie(Mp4Files::box('udta', Mp4Files::fullMetadata(
            Mp4Files::box('ilst', Mp4Files::box("\xA9xyz", Mp4Files::data($value))),
        )));

        self::assertSame($movie('   '), $this->blank($movie('+52')));
    }

    public function testMetadataAfterA64BitMediaBoxIsFound(): void
    {
        $head = Mp4Files::box('ftyp', 'isom') . Mp4Files::wideBox('mdat', 'media');
        $movie = Mp4Files::box('moov', Mp4Files::box('udta', Mp4Files::locationText(self::LOCATION)));

        self::assertStringNotContainsString(self::LOCATION, $this->blank($head . $movie));
    }

    public function testALastBoxOfSizeZeroRunsToTheEnd(): void
    {
        $movie = pack('N', 0) . 'moov' . Mp4Files::box('udta', Mp4Files::locationText(self::LOCATION));

        self::assertStringNotContainsString(
            self::LOCATION,
            $this->blank(Mp4Files::box('ftyp', 'isom') . $movie),
        );
    }

    public function testAFileWithoutLocationIsLeftByteForByte(): void
    {
        $before = Mp4Files::movie(
            Mp4Files::box('udta', Mp4Files::box("\xA9nam", 'a title')),
            Mp4Files::fullMetadata(Mp4Files::keys('com.apple.quicktime.make'), Mp4Files::items('Apple')),
        );

        self::assertSame($before, $this->blank($before));
    }

    public function testAWebmFileIsNotTouched(): void
    {
        self::assertSame("\x1A\x45\xDF\xA3 anything", $this->blank("\x1A\x45\xDF\xA3 anything", 'video/webm'));
    }

    #[DataProvider('unreadableFiles')]
    public function testAFileThatCannotBeFollowedIsUnreadable(string $bytes): void
    {
        $this->expectException(VideoUnreadableException::class);

        $this->blank($bytes);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableFiles(): iterable
    {
        $metadata = static fn (string ...$boxes): string => Mp4Files::movie(Mp4Files::plainMetadata(...$boxes));
        $userData = static fn (string ...$boxes): string => Mp4Files::movie(Mp4Files::box('udta', ...$boxes));
        $iso = Mp4Files::box('mdta', self::ISO_KEY);

        yield 'a box that ends past its parent' => [$userData(pack('N', 500) . "\xA9xyz")];
        yield 'a box smaller than its header' => [$userData(pack('N', 4) . 'free')];
        yield 'a 64-bit size smaller than its header' => [$userData(pack('N', 1) . 'free' . pack('J', 8))];
        yield 'a negative 64-bit size' => [$userData(pack('N', 1) . 'free' . pack('J', -1))];
        yield 'a 64-bit size cut off' => [$userData(pack('N', 1) . 'free')];
        yield 'bytes too few for a box' => [$userData('junk')];
        yield 'no movie box' => [Mp4Files::box('ftyp', 'isom') . Mp4Files::box('mdat', 'media')];
        yield 'an empty file' => [''];
        yield 'a compressed movie box' => [Mp4Files::movie(Mp4Files::box('cmov', 'packed'))];
        yield 'a location text longer than its box' => [$userData(Mp4Files::locationText(self::LOCATION, 200))];
        yield 'a location text without its length' => [$userData(Mp4Files::box("\xA9xyz", "\0"))];
        yield 'a 3GPP box without its header' => [$userData(Mp4Files::box('loci', "\0"))];
        yield 'a meta box too short' => [Mp4Files::movie(Mp4Files::box('meta', "\0"))];
        yield 'keys without a count' => [$metadata(Mp4Files::box('keys', "\0\0\0\0"))];
        yield 'more keys counted than held' => [
            $metadata(Mp4Files::box('keys', "\0\0\0\0", pack('N', 2), $iso)),
        ];
        yield 'fewer keys counted than held' => [
            $metadata(Mp4Files::box('keys', "\0\0\0\0", pack('N', 0), $iso)),
        ];
        yield 'a location value without its type' => [$metadata(
            Mp4Files::keys(self::ISO_KEY),
            Mp4Files::box('ilst', Mp4Files::box(pack('N', 1), Mp4Files::box('data', "\0\0"))),
        )];
        yield 'too many boxes' => [$userData(str_repeat(Mp4Files::box('free'), 100_001))];
    }

    public function testAMissingFileIsUnreadable(): void
    {
        $this->expectException(VideoUnreadableException::class);

        (new VideoLocationBlanking())->blankLocation(sys_get_temp_dir() . '/no-such-video', 'video/mp4');
    }

    public function testMediaDataIsNeverRead(): void
    {
        $mediaLength = 200 * 1024 * 1024;
        $path = $this->writeFile(Mp4Files::box('ftyp', 'isom') . pack('N', 8 + $mediaLength) . 'mdat');
        $file = fopen($path, 'r+b');
        self::assertIsResource($file);
        fseek($file, $mediaLength, \SEEK_END);
        fwrite($file, Mp4Files::box('moov', Mp4Files::box('udta', Mp4Files::locationText(self::LOCATION))));
        fclose($file);

        memory_reset_peak_usage();
        $peakBefore = memory_get_peak_usage();
        (new VideoLocationBlanking())->blankLocation($path, 'video/mp4');

        self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $peakBefore);
    }

    private static function contentOf(string $bytes, string $type): string
    {
        $offset = 0;
        while ($offset + 8 <= \strlen($bytes)) {
            $header = 8;
            $size = (int) hexdec(bin2hex(substr($bytes, $offset, 4)));
            if ($size === 1) {
                $header = 16;
                $size = (int) hexdec(bin2hex(substr($bytes, $offset + 8, 8)));
            }
            if (substr($bytes, $offset + 4, 4) === $type) {
                return substr($bytes, $offset + $header, $size - $header);
            }
            $offset += max($size, $header);
        }

        return '';
    }

    private function blank(string $bytes, string $mimeType = 'video/mp4'): string
    {
        $path = $this->writeFile($bytes);
        (new VideoLocationBlanking())->blankLocation($path, $mimeType);

        return (string) file_get_contents($path);
    }

    private function writeFile(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'video');
        $this->paths[] = $path;
        file_put_contents($path, $bytes);

        return $path;
    }
}
