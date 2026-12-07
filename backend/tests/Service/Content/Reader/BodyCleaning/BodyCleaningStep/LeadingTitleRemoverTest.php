<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader\BodyCleaning\BodyCleaningStep;

use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\LeadingTitleRemover;
use App\Service\Content\Reader\BodyCleaning\Pass\BodyCleaningPass;
use App\Tests\Support\BodyCleaningInputs;
use App\Tests\Support\ParsesHtml;
use PHPUnit\Framework\TestCase;

final class LeadingTitleRemoverTest extends TestCase
{
    use ParsesHtml;

    private LeadingTitleRemover $remover;

    protected function setUp(): void
    {
        $this->remover = new LeadingTitleRemover();
    }

    public function testRemovesFirstHeadingMatchingPageTitle(): void
    {
        $content = '<div><h2>My Article</h2><p>Body text.</p></div>';

        $result = $this->removeFrom($content, ['My Article', null]);

        self::assertStringNotContainsString('<h2>', $result);
        self::assertStringContainsString('Body text.', $result);
    }

    public function testRemovesFirstHeadingMatchingEntryTitle(): void
    {
        // The page <title> is an SEO variant; the feed entry title matches.
        $content = '<div><h2>My Article</h2><p>Body text.</p></div>';

        $result = $this->removeFrom($content, ['SEO Variant Title', 'My Article']);

        self::assertStringNotContainsString('<h2>', $result);
    }

    public function testNormalizesWhitespaceAndCase(): void
    {
        $content = "<div><h1>  my   ARTICLE\n</h1><p>Body.</p></div>";

        $result = $this->removeFrom($content, ['My Article']);

        self::assertStringNotContainsString('<h1>', $result);
    }

    public function testNormalizesMultibyteCase(): void
    {
        // strtolower leaves non-ASCII bytes untouched; only mb_strtolower
        // folds "Ü" to "ü" so the umlaut headline matches its candidate.
        $content = '<div><h1>ÜBERSCHRIFT</h1><p>Body.</p></div>';

        $result = $this->removeFrom($content, ['überschrift']);

        self::assertStringNotContainsString('<h1>', $result);
    }

    public function testKeepsHeadingThatDoesNotMatch(): void
    {
        $content = '<div><h2>A Real Section</h2><p>Body.</p></div>';

        $result = $this->removeFrom($content, ['My Article']);

        self::assertStringContainsString('A Real Section', $result);
    }

    public function testOnlyTheFirstHeadingIsConsidered(): void
    {
        // A later heading that happens to equal the title is content, not a
        // duplicated headline — it stays.
        $content = '<div><h2>Intro</h2><p>Body.</p><h2>My Article</h2></div>';

        $result = $this->removeFrom($content, ['My Article']);

        self::assertStringContainsString('Intro', $result);
        self::assertStringContainsString('My Article', $result);
    }

    public function testNoCandidatesLeavesTheHeadingInPlace(): void
    {
        $content = '<div><h2>My Article</h2><p>Body.</p></div>';

        $result = $this->removeFrom($content, [null, '', '  ']);

        self::assertStringContainsString('<h2>My Article</h2>', $result);
    }

    public function testContentWithoutHeadingsIsLeftIntact(): void
    {
        $content = '<div><p>Only paragraphs here.</p></div>';

        self::assertStringContainsString('Only paragraphs here.', $this->removeFrom($content, ['My Article']));
    }

    public function testRemovesALeadingParagraphThatRepeatsTheTitle(): void
    {
        $content = '<div><p><span>Chill Space Top Tracks July 2026</span></p>'
            . '<p>Welcome to our July tribute to ambient music.</p></div>';

        $result = $this->removeFrom($content, ['Chill Space Top Tracks July 2026']);

        self::assertStringNotContainsString('Chill Space Top Tracks', $result);
        self::assertStringContainsString('Welcome to our July tribute', $result);
    }

    public function testKeepsALeadingParagraphThatOnlyMentionsTheTitle(): void
    {
        $content = '<div><p>In Chill Space Top Tracks July 2026 we cover ambient music.</p></div>';

        $result = $this->removeFrom($content, ['Chill Space Top Tracks July 2026']);

        self::assertStringContainsString('we cover ambient music', $result);
    }

    public function testKeepsAMatchingParagraphThatIsNotTheFirstBlock(): void
    {
        $content = '<div><p>Intro sentence that stands first.</p>'
            . '<p>Chill Space Top Tracks July 2026</p></div>';

        $result = $this->removeFrom($content, ['Chill Space Top Tracks July 2026']);

        self::assertStringContainsString('Chill Space Top Tracks July 2026', $result);
    }

    public function testSkipsAnEmptyLeadingParagraphAndRemovesTheRealTitleParagraph(): void
    {
        $content = '<div><p>   </p><p>Chill Space Top Tracks July 2026</p>'
            . '<p>Welcome to our July tribute to ambient music.</p></div>';

        $result = $this->removeFrom($content, ['Chill Space Top Tracks July 2026']);

        self::assertStringNotContainsString('Chill Space Top Tracks', $result);
        self::assertStringContainsString('Welcome to our July tribute', $result);
    }

    public function testKeepsTheImageThatSharesTheTitleParagraph(): void
    {
        $image = '<a href="https://example.com/comic.jpg"><img src="https://example.com/thumb.jpg"';
        $content = '<div><p>' . $image . ' alt=""></a><br><b>My Article</b></p><p>Body.</p></div>';

        $result = $this->removeFrom($content, ['My Article']);

        self::assertStringContainsString($image, $result);
        self::assertStringNotContainsString('My Article', $result);
        self::assertStringContainsString('Body.', $result);
    }

    public function testKeepsABareImageInTheTitleParagraph(): void
    {
        $content = '<div><p><img src="https://example.com/lead.jpg" alt=""> My Article</p><p>Body.</p></div>';

        $result = $this->removeFrom($content, ['My Article']);

        self::assertStringContainsString('<img src="https://example.com/lead.jpg"', $result);
        self::assertStringNotContainsString('My Article', $result);
    }

    /**
     * Parses the fragment, runs the in-place removal, and serialises the shared
     * document — mirroring the parse-once/serialise-once window ReaderBodyCleaner
     * owns in the pipeline.
     *
     * @param list<string|null> $titleCandidates
     */
    private function removeFrom(string $contentHtml, array $titleCandidates): string
    {
        $document = $this->document($contentHtml);

        $this->remover->cleanIn(new BodyCleaningPass($document, BodyCleaningInputs::withTitles($titleCandidates)));

        return $document->saveHtml();
    }
}
