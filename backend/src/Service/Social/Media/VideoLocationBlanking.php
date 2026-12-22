<?php

declare(strict_types=1);

namespace App\Service\Social\Media;

use App\Service\Social\Media\Exception\VideoUnreadableException;
use App\Service\Social\Media\Model\Mp4BoxModel;
use App\Service\Social\Media\Support\Mp4Boxes;

/** Overwrites where a video was taken with spaces; a video it cannot follow is refused, never left as it is. */
final readonly class VideoLocationBlanking
{
    private const int CHUNK_LENGTH = 65536;

    /** `location` and `location-…` are what ffmpeg names the key it remuxes. */
    private const string LOCATION_KEY = '/^(?:com\.apple\.quicktime\.location\.|location(?:-|$))/';

    public function blankLocation(string $path, string $mimeType): void
    {
        if ($mimeType === 'video/webm') {
            return;
        }
        $file = is_file($path) ? fopen($path, 'r+b') : false;
        if ($file === false) {
            throw new VideoUnreadableException('The video cannot be opened.');
        }
        try {
            // Not filesize(): its cache can be older than the chunks just written.
            $this->blankMovies($file, fstat($file)['size'] ?? 0);
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private function blankMovies(mixed $file, int $length): void
    {
        $movies = array_filter(
            Mp4Boxes::readBoxes($file, 0, $length),
            static fn (Mp4BoxModel $box): bool => $box->type === 'moov',
        );
        if ($movies === []) {
            throw new VideoUnreadableException('The video has no movie box.');
        }
        foreach ($movies as $movie) {
            $this->blankMovie($file, $movie);
        }
    }

    /** @param resource $file */
    private function blankMovie(mixed $file, Mp4BoxModel $movie): void
    {
        foreach ($this->readChildren($file, $movie) as $box) {
            match ($box->type) {
                'cmov' => throw new VideoUnreadableException('The video has a compressed movie box.'),
                'trak' => $this->blankTrack($file, $box),
                default => $this->blankHolderChild($file, $box),
            };
        }
    }

    /** @param resource $file */
    private function blankTrack(mixed $file, Mp4BoxModel $track): void
    {
        foreach ($this->readChildren($file, $track) as $box) {
            $this->blankHolderChild($file, $box);
        }
    }

    /**
     * What a movie and a track both may hold.
     *
     * @param resource $file
     */
    private function blankHolderChild(mixed $file, Mp4BoxModel $box): void
    {
        match ($box->type) {
            'udta' => $this->blankUserData($file, $box),
            'meta' => $this->blankMetadata($file, $box),
            default => null,
        };
    }

    /** @param resource $file */
    private function blankUserData(mixed $file, Mp4BoxModel $userData): void
    {
        foreach ($this->readChildren($file, $userData) as $box) {
            match ($box->type) {
                "\xA9xyz" => $this->blankLocationText($file, $box),
                // 3GPP: version and flags, then language, place name and coordinates.
                'loci' => $this->blankAfter($file, $box, 4),
                'meta' => $this->blankMetadata($file, $box),
                default => null,
            };
        }
    }

    /** @param resource $file */
    private function blankLocationText(mixed $file, Mp4BoxModel $box): void
    {
        $this->requireContent($box, 4);
        if (Mp4Boxes::readNumber($file, $box->contentOffset, 2) > $box->contentLength - 4) {
            throw new VideoUnreadableException('A location text is longer than its box.');
        }
        $this->blankAfter($file, $box, 4);
    }

    /** @param resource $file */
    private function blankMetadata(mixed $file, Mp4BoxModel $metadata): void
    {
        $this->requireContent($metadata, 8);
        // An mp4 puts version and flags before the first child, QuickTime does not.
        $skipped = Mp4Boxes::readBytes($file, $metadata->contentOffset + 4, 4) === 'hdlr' ? 0 : 4;
        $boxes = Mp4Boxes::readBoxes(
            $file,
            $metadata->contentOffset + $skipped,
            $metadata->contentLength - $skipped,
        );

        $locationTypes = ["\xA9xyz"];
        foreach ($boxes as $box) {
            if ($box->type === 'keys') {
                $locationTypes = [...$locationTypes, ...$this->readLocationTypes($file, $box)];
            }
        }
        foreach ($boxes as $box) {
            if ($box->type === 'ilst') {
                $this->blankItems($file, $box, array_flip($locationTypes));
            }
        }
    }

    /**
     * An `ilst` entry carries the position of its key, counted from 1, where a box has its type.
     *
     * @param resource $file
     *
     * @return list<string>
     */
    private function readLocationTypes(mixed $file, Mp4BoxModel $keys): array
    {
        $this->requireContent($keys, 8);
        $count = Mp4Boxes::readNumber($file, $keys->contentOffset + 4, 4);
        // Past version, flags and count each key is laid out as a box: size, namespace, name.
        $entries = Mp4Boxes::readBoxes($file, $keys->contentOffset + 8, $keys->contentLength - 8);
        if (\count($entries) !== $count) {
            throw new VideoUnreadableException('The video counts its metadata keys wrong.');
        }

        $types = [];
        foreach ($entries as $position => $entry) {
            $name = Mp4Boxes::readBytes($file, $entry->contentOffset, min($entry->contentLength, 64));
            if (preg_match(self::LOCATION_KEY, $name) === 1) {
                $types[] = pack('N', $position + 1);
            }
        }

        return $types;
    }

    /**
     * @param resource                $file
     * @param array<string, int>     $locationTypes
     */
    private function blankItems(mixed $file, Mp4BoxModel $items, array $locationTypes): void
    {
        foreach ($this->readChildren($file, $items) as $item) {
            if (!isset($locationTypes[$item->type])) {
                continue;
            }
            foreach ($this->readChildren($file, $item) as $value) {
                if ($value->type === 'data') {
                    // Past the value's type and locale.
                    $this->blankAfter($file, $value, 8);
                }
            }
        }
    }

    /**
     * @param resource $file
     *
     * @return list<Mp4BoxModel>
     */
    private function readChildren(mixed $file, Mp4BoxModel $box): array
    {
        return Mp4Boxes::readBoxes($file, $box->contentOffset, $box->contentLength);
    }

    private function requireContent(Mp4BoxModel $box, int $length): void
    {
        if ($box->contentLength < $length) {
            throw new VideoUnreadableException('A metadata box of the video is too short.');
        }
    }

    /** @param resource $file */
    private function blankAfter(mixed $file, Mp4BoxModel $box, int $kept): void
    {
        $this->requireContent($box, $kept);
        $remaining = $box->contentLength - $kept;
        if (fseek($file, $box->contentOffset + $kept) !== 0) {
            throw new VideoUnreadableException('The location cannot be blanked.');
        }
        while ($remaining > 0) {
            $spaces = str_repeat(' ', min($remaining, self::CHUNK_LENGTH));
            if (fwrite($file, $spaces) !== \strlen($spaces)) {
                throw new VideoUnreadableException('The location cannot be blanked.');
            }
            $remaining -= \strlen($spaces);
        }
    }
}
