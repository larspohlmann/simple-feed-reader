<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

use App\Enum\FeedLanguage;
use App\Service\Foundation\Json\Model\JsonNodeModel;

/** One article prepared for a book; its html is sanitised. */
final readonly class EpubChapterModel
{
    /** ATOM with a signed year, as PHP does not read back an ATOM date before year 0 or after 9999. */
    private const string DATE_FORMAT = 'X-m-d\TH:i:sP';

    public function __construct(
        public string $title,
        public string $feedTitle,
        public ?string $author,
        public \DateTimeImmutable $publishedAt,
        public ?string $url,
        public ?EpubNote $note,
        public string $html,
        public ?FeedLanguage $language,
    ) {
    }

    /** Null when the entry is not one this class wrote. */
    public static function parseStoreEntry(string $entry): ?self
    {
        $fields = JsonNodeModel::fromValue(json_decode($entry, true));
        $title = $fields->text('title');
        $feedTitle = $fields->text('feedTitle');
        $html = $fields->text('html');
        $publishedAt = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $fields->text('publishedAt') ?? '');
        if ($title === null || $feedTitle === null || $html === null || $publishedAt === false) {
            return null;
        }

        return new self(
            $title,
            $feedTitle,
            $fields->text('author'),
            $publishedAt,
            $fields->text('url'),
            EpubNote::tryFrom($fields->text('note') ?? ''),
            $html,
            FeedLanguage::tryFrom($fields->text('language') ?? ''),
        );
    }

    public function toStoreEntry(): string
    {
        return json_encode([
            'title' => $this->title,
            'feedTitle' => $this->feedTitle,
            'author' => $this->author,
            'publishedAt' => $this->publishedAt->format(self::DATE_FORMAT),
            'url' => $this->url,
            'note' => $this->note?->value,
            'html' => $this->html,
            'language' => $this->language?->value,
        ], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
