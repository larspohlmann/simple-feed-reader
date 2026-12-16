<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard;

use App\Entity\SharedLink;
use App\Entity\User;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use App\Service\Content\LinkCard\Support\StorableLinkCard;
use App\Service\Content\OpenedPage\OpenedPages;
use App\Service\Content\Reader\ArticleExtractor\ArticleExtractorInterface;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Model\ExtractionFailure;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Foundation\Text\Support\ParagraphedText;
use App\Service\Ingestion\Language\PreviewLanguage;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Opens the page of a signed URL and stores what it read. A shared link is refreshed only when its address is exactly
 * the opened one; any other address may be private to the user, so it goes to their own opened page. Only an ok
 * extraction writes, so a consent wall or a bot challenge, which fail, never replace a good preview.
 * A video page opens as its provider's player, with the stored card's text, and stores nothing.
 */
final readonly class LinkArticleReader
{
    public function __construct(
        private ArticleExtractorInterface $extractor,
        private SharedLinkWriter $linkWriter,
        private OpenedPages $openedPages,
        private SiteIconInterface $siteIcon,
        private PreviewLanguage $previewLanguage,
        private EntityManagerInterface $entityManager,
        private EmbedProviders $embeds,
        private MediaMarkup $markup,
        private EntrySanitizer $sanitizer,
    ) {
    }

    public function extract(User $user, string $url): ExtractionResultModel
    {
        $result = $this->extractor->extract($url);
        if ($result->reason === ExtractionFailure::PlayerPage) {
            return $this->buildPlayerArticle($url, $result);
        }
        if (!$result->ok || $result->preview === null) {
            return $result;
        }
        $link = $this->linkWriter->findByExactUrl($url);
        if ($link !== null) {
            $this->refresh($link, $result->preview);
            $this->rememberIcon($result->preview);
        }
        if ($link === null || $this->openedPages->hasPage($user, $url)) {
            $this->openedPages->recordOpening($user, $url, $result->preview);
        }

        return $result;
    }

    private function buildPlayerArticle(string $url, ExtractionResultModel $failed): ExtractionResultModel
    {
        $target = $this->embeds->resolve($url);
        if ($target === null) {
            return $failed;
        }
        $card = $this->linkWriter->existing($url)?->preview();
        $title = trim($card->title ?? '');
        $description = trim($card->description ?? '');
        if ($description === '') {
            $description = null;
        }

        return ExtractionResultModel::ok(
            url: $url,
            title: $title !== '' ? $title : $target->label,
            byline: null,
            siteName: $card?->siteName,
            contentHtml: (string) $this->sanitizer->sanitize($this->markup->embedLinkHtml($target)
                . ($description === null ? '' : ParagraphedText::asHtml($description, HtmlEscape::text(...)))),
            excerpt: $description,
        );
    }

    private function rememberIcon(PagePreviewModel $preview): void
    {
        if ($preview->iconUrl !== null) {
            $this->siteIcon->rememberIcon($preview->url, $preview->iconUrl);
        }
    }

    private function refresh(SharedLink $link, PagePreviewModel $preview): void
    {
        $card = StorableLinkCard::fromCard($preview->card());
        if ($card === null) {
            return;
        }
        $link->refresh($card);
        $language = $this->previewLanguage->resolveLanguage($card, $preview->language);
        if ($language !== null) {
            $link->settleLanguage($language);
        }
        $this->entityManager->flush();
    }
}
