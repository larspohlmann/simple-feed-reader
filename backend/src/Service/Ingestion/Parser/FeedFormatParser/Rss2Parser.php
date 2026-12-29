<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Parser\FeedFormatParser;

use App\Entity\Discussion;
use App\Enum\CommentsLoad;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Ingestion\Parser\Exception\FeedParseException;
use App\Service\Ingestion\Parser\FeedItemImageSelector;
use App\Service\Ingestion\Parser\ItemMediaExtractor;
use App\Service\Ingestion\Parser\Model\FeedNamespace;
use App\Service\Ingestion\Parser\Model\FeedSyntax;
use App\Service\Ingestion\Parser\Model\ParsedEntryMediaModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;
use App\Service\Ingestion\Parser\Pass\CoreElement;
use App\Service\Ingestion\Parser\Support\DateParser;
use App\Service\Ingestion\Parser\Support\EntryTitle;
use App\Service\Ingestion\Parser\Support\FeedBodyHtml;
use App\Service\Ingestion\Parser\Support\FeedImageExtractor;
use App\Service\Ingestion\Parser\Support\GuidFallback;
use App\Service\Ingestion\Parser\Support\ItemCategoryExtractor;
use App\Service\Ingestion\Parser\Support\MediaDescription;
use App\Service\Ingestion\Parser\Support\PodcastArtwork;
use App\Service\Ingestion\Parser\Support\XmlHelper;

final readonly class Rss2Parser implements FeedFormatParserInterface
{
    public function __construct(
        private FeedItemImageSelector $imageSelector,
        private ItemMediaExtractor $mediaExtractor,
    ) {
    }

    public function supports(\DOMElement $root): bool
    {
        return $root->localName === 'rss';
    }

    public function isEntry(\DOMElement $element, \DOMNode $parent): bool
    {
        $root = $parent->parentNode;

        return $root instanceof \DOMElement
            && XmlHelper::isRoot($root)
            && self::core($root)->isCore($element, 'item')
            && self::findChannel($root)?->isSameNode($parent) === true;
    }

    public function parseFeed(\DOMDocument $skeleton, array $entries): ParsedFeedModel
    {
        $root = $skeleton->documentElement;
        $channelElement = $root === null ? null : self::findChannel($root);
        if ($channelElement === null) {
            throw new FeedParseException('RSS document without <channel>');
        }
        $channel = self::core($channelElement);

        return new ParsedFeedModel(
            PlainText::from($channel->text('title')),
            $channel->text('link'),
            $channel->text('description'),
            FeedImageExtractor::fromRss2Channel($channel),
            $entries,
            $channel->text('generator'),
            syntax: FeedSyntax::Rss,
            declaredLanguage: $channel->text('language'),
            ttlMinutes: self::parseTtlMinutes($channel),
        )->withShowArtwork(PodcastArtwork::findArtwork($channelElement));
    }

    public function parseEntry(\DOMElement $entry): ?ParsedEntryModel
    {
        $item = self::core($entry);
        $title = $item->text('title');
        $link = $item->text('link');
        if ($title === null && $link === null) {
            return null;
        }

        $description = self::coreOrDublinCore($item, 'description', 'description');
        $contentEncoded = $item->in(FeedNamespace::Content)->text('encoded');

        $image = $this->imageSelector->fromRss2OrAtom($item, [$contentEncoded ?? $description]);
        $mediaBundle = $this->mediaExtractor->extract($item);

        $contentHtml = FeedBodyHtml::fromBody($contentEncoded ?? $description) ?? MediaDescription::html($entry);

        return new ParsedEntryModel(
            guid: GuidFallback::for($item->text('guid'), $link, $title),
            url: $link,
            headline: EntryTitle::buildHeadline($title, $contentHtml),
            author: self::coreOrDublinCore($item, 'author', 'creator'),
            summary: $contentEncoded !== null ? $description : null,
            contentHtml: $contentHtml,
            publishedAt: DateParser::parse(self::coreOrDublinCore($item, 'pubDate', 'date')),
            media: new ParsedEntryMediaModel($image, $mediaBundle),
            categories: ItemCategoryExtractor::extract($item),
            discussion: self::discussion($item),
        );
    }

    private static function core(\DOMElement $element): CoreElement
    {
        return CoreElement::inOwnNamespace($element);
    }

    private static function findChannel(\DOMElement $root): ?\DOMElement
    {
        return self::core($root)->child('channel');
    }

    private static function parseTtlMinutes(CoreElement $channel): ?int
    {
        $ttl = $channel->text('ttl') ?? '';

        return ctype_digit($ttl) ? (int) $ttl : null;
    }

    private static function coreOrDublinCore(CoreElement $item, string $coreName, string $dublinCoreName): ?string
    {
        return $item->text($coreName) ?? $item->in(FeedNamespace::DublinCore)->text($dublinCoreName);
    }

    private static function discussion(CoreElement $item): Discussion
    {
        return Discussion::fromPageAndFeed(
            $item->httpUrl('comments'),
            $item->in(FeedNamespace::WellFormedWeb)->httpUrl('commentRss'),
            CommentsLoad::Manual,
        );
    }
}
