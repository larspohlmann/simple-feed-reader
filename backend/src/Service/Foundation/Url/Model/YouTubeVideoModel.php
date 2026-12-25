<?php

declare(strict_types=1);

namespace App\Service\Foundation\Url\Model;

final readonly class YouTubeVideoModel
{
    private const string PLAYER = 'https://www.youtube-nocookie.com/embed/';

    public const string SHORTS_FRAGMENT = '#shorts';

    private const string PAGE = 'https://www.youtube.com/watch?v=';

    private const string POSTER = 'https://i.ytimg.com/vi/%s/hqdefault.jpg';

    private function __construct(public string $id, public bool $isShort)
    {
    }

    public static function video(string $id): self
    {
        return new self($id, false);
    }

    public static function short(string $id): self
    {
        return new self($id, true);
    }

    public function playerUrl(): string
    {
        return self::PLAYER . $this->id . ($this->isShort ? self::SHORTS_FRAGMENT : '');
    }

    public function pageUrl(): string
    {
        return self::PAGE . $this->id;
    }

    public function posterUrl(): string
    {
        return sprintf(self::POSTER, $this->id);
    }
}
