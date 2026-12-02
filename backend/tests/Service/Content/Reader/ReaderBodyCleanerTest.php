<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\Reader;

use App\Service\Content\Reader\AuthorBio\AuthorProfileLink;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\AudioPlayerNormalizer;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\AuthorBioSeparator;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\BodyCleaningStepInterface;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\DuplicateBlockCollapser;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\EdgeBoilerplateTrimmer;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\FeedDimensionStamper;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\ImageVersionUrlResolver;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\InBodyEmbedRewriter;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\LeadingTitleRemover;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\LegalLinkListRemover;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\MediaOnlyLede;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\NavigationChromeTrimmer;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\PageMediaPlacement;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\PastedTextBreakRestorer;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\PlayerChromeCleaner;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\RecipeFactsCleaner;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\SlideshowInserter;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\SubstackPosterLink;
use App\Service\Content\Reader\BodyCleaning\BodyCleaningStep\TeaserPlayerInserter;
use App\Service\Content\Reader\BoilerplateVerdict;
use App\Service\Content\Reader\EmptiedWrapperRemover;
use App\Service\Content\Reader\LinkListDetector;
use App\Service\Content\Reader\Media\AudioPlayerMarkup;
use App\Service\Content\Reader\Media\EmbedProvider\SpotifyEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProvider\YouTubeEmbedProvider;
use App\Service\Content\Reader\Media\EmbedProviders;
use App\Service\Content\Reader\Media\MediaMarkup;
use App\Service\Content\Reader\Media\Model\ArticleMediaModel;
use App\Service\Content\Reader\Media\Model\MediaCandidateModel;
use App\Service\Content\Reader\Media\Model\MediaKind;
use App\Service\Content\Reader\Media\NarrationSignals;
use App\Service\Content\Reader\Media\PageMediaInserter;
use App\Service\Content\Reader\Media\Teaser\Model\TeaserPlayerModel;
use App\Service\Content\Reader\Media\Teaser\TeaserPlayerMarkup;
use App\Service\Content\Reader\Model\LeadImageCandidateModel;
use App\Service\Content\Reader\ReaderBodyCleaner;
use App\Service\Content\Reader\ReaderLeadImage;
use App\Service\Content\Reader\RecipeFacts\RecipeFactsMarkup;
use App\Service\Content\Reader\RecipeFacts\RecipeFactsRecognizer;
use App\Service\Content\Reader\Slideshow\SlideshowMarkup;
use App\Service\Content\Reader\SubstantialProseDetector;
use App\Service\Foundation\Html\DesktopViewport;
use App\Service\Foundation\Html\ImageVersions;
use App\Tests\Support\BodyCleaningInputs;
use App\Tests\Support\LeadingEngagementCleaners;
use App\Tests\Support\ProseParagraphs;
use PHPUnit\Framework\TestCase;

final class ReaderBodyCleanerTest extends TestCase
{
    private ReaderBodyCleaner $cleaner;

    protected function setUp(): void
    {
        $this->cleaner = new ReaderBodyCleaner(
            self::steps(new EmbedProviders([new YouTubeEmbedProvider(), new SpotifyEmbedProvider()])),
        );
    }

    /** @return list<BodyCleaningStepInterface> the steps in the order services.yaml wires them */
    public static function steps(EmbedProviders $embedProviders): array
    {
        $markup = new MediaMarkup();
        $audioMarkup = new AudioPlayerMarkup();

        return [
            new InBodyEmbedRewriter($embedProviders, $markup),
            new SubstackPosterLink(),
            new PlayerChromeCleaner(new NarrationSignals(), new EmptiedWrapperRemover()),
            new NavigationChromeTrimmer(),
            LeadingEngagementCleaners::cleaner(),
            new LeadingTitleRemover(),
            new EdgeBoilerplateTrimmer(
                new BoilerplateVerdict(new LinkListDetector()),
                new SubstantialProseDetector(new LinkListDetector()),
            ),
            new LegalLinkListRemover(new LinkListDetector()),
            new SlideshowInserter(new SlideshowMarkup()),
            new RecipeFactsCleaner(new RecipeFactsRecognizer(), new RecipeFactsMarkup()),
            new DuplicateBlockCollapser($embedProviders, new EmptiedWrapperRemover()),
            new PageMediaPlacement(new PageMediaInserter($markup, $audioMarkup), new ReaderLeadImage()),
            new TeaserPlayerInserter(new TeaserPlayerMarkup($audioMarkup)),
            new AudioPlayerNormalizer($audioMarkup),
            new MediaOnlyLede(),
            new AuthorBioSeparator(new AuthorProfileLink(), new SubstantialProseDetector(new LinkListDetector())),
            new FeedDimensionStamper(),
            new PastedTextBreakRestorer(),
            new ImageVersionUrlResolver(new ImageVersions(new DesktopViewport())),
        ];
    }

    /** The dek repeats once per breakpoint; the reader collapses it and leaves the lead image untouched. */
    public function testCollapsesTheResponsiveDuplicateDek(): void
    {
        $dek = 'Apple might recycle the name from Microsoft dual-screen device for its first folding iPhone.';
        $content = "<div><p>$dek</p></div><div><p>$dek</p></div>"
            . '<p><img src="https://x.test/stk071-apple-b.jpg?w=2400" alt="Apple event"></p>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertSame(1, substr_count($result, 'recycle the name from Microsoft'));
    }

    /** The trailing "about the author" furniture is set apart in its own figure. */
    public function testSetsTheTrailingAuthorBioApartFromTheBody(): void
    {
        $content = '<div>'
            . '<div><p>' . ProseParagraphs::SUBSTANTIAL . ' Erster.</p><p>' . ProseParagraphs::SUBSTANTIAL
            . ' Zweiter.</p></div>'
            . '<div><p>' . ProseParagraphs::SUBSTANTIAL . ' Zur Autorin.</p>'
            . '<p><a href="https://news.test/author/jane-doe/">View Bio</a></p></div>'
            . '</div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringContainsString('<figure class="reader-author-bio">', $result);
    }

    public function testRebuildsAnOrphanTeaserThumbnailAsAnInlinePlayer(): void
    {
        $content = '<p>' . ProseParagraphs::SUBSTANTIAL . '</p><p><img src="https://x.test/still.jpg"></p>';
        $teaser = new TeaserPlayerModel(
            MediaKind::Video,
            'https://x.test/clip.mp4',
            'https://x.test/still.jpg',
            'The headline',
            'https://x.test/related.html',
        );

        $input = BodyCleaningInputs::withTeasers([$teaser], ArticleMediaModel::none());
        $result = $this->cleaner->clean($content, $input);

        self::assertStringContainsString('<figure class="reader-teaser">', $result);
        self::assertStringContainsString('<video', $result);
        self::assertStringContainsString('https://x.test/related.html', $result);
    }

    public function testDoesNotRebuildATeaserThePipelineAlreadyPlaced(): void
    {
        $content = '<p>' . ProseParagraphs::SUBSTANTIAL . '</p><p><img src="https://x.test/still.jpg"></p>';
        $teaser = new TeaserPlayerModel(
            MediaKind::Video,
            'https://x.test/clip.mp4',
            'https://x.test/still.jpg',
            null,
            null,
        );
        $media = new ArticleMediaModel([
            new MediaCandidateModel(MediaKind::Video, 'https://x.test/clip.mp4', 'https://x.test/still.jpg'),
        ]);

        $result = $this->cleaner->clean($content, BodyCleaningInputs::withTeasers([$teaser], $media));

        self::assertStringNotContainsString('reader-teaser', $result);
    }

    public function testRelaysARecipeFactBlockToTheReaderFigure(): void
    {
        $facts = '<div class="details-items">'
            . '<div class="detail-item"><span class="detail-item-icon"></span>'
            . '<span class="detail-item-label">Portionen</span>'
            . '<p class="detail-item-value">1</p>'
            . '<span class="detail-item-unit">Portionen</span></div></div>';
        $content = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p>' . $facts . '</div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringContainsString('<figure class="reader-recipe-facts">', $result);
        self::assertStringContainsString('<dt>Portionen</dt><dd>1 Portionen</dd>', $result);
        self::assertStringNotContainsString('detail-item', $result);
    }

    public function testStripsALeadingNavigationChromeRegionInTheSamePass(): void
    {
        $header = '<div class="site-header"><nav><a href="/a">Editorial</a>'
            . '<a href="/b">Blog</a><a href="/c">Debate</a><a href="/d">About</a></nav></div>';
        $content = '<div>' . $header . '<main><p>' . ProseParagraphs::SUBSTANTIAL . '</p></main></div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringNotContainsString('site-header', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testDropsTheLeadingDuplicateHeadingInOnePass(): void
    {
        $content = '<div><h2>My Article</h2><p>' . ProseParagraphs::SUBSTANTIAL . '</p></div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::withTitles(['My Article']));

        self::assertStringNotContainsString('<h2>', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testDropsADuplicateTitleThatSatBehindAKicker(): void
    {
        $title = 'Schwedens Wohlfahrtsstaat nach 30 Jahren neoliberalem Experiment';
        $content = '<div><p>Kapitalismus</p><h2>' . $title . '</h2><p>' . ProseParagraphs::SUBSTANTIAL . '</p></div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::withTitles([$title]));

        self::assertStringNotContainsString('Kapitalismus', $result);
        self::assertStringNotContainsString($title, $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testRemovesLeadingEngagementChromeInTheSamePass(): void
    {
        $content = '<div><p>1.251 Klicks</p><p>❤️️</p><p>' . ProseParagraphs::SUBSTANTIAL . '</p></div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringNotContainsString('Klicks', $result);
        self::assertStringNotContainsString('❤️', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testTrimsTrailingEdgeBoilerplateInTheSamePass(): void
    {
        $grid = '<div class="jp-relatedposts"><a href="/a">A</a><a href="/b">B</a>'
            . '<a href="/c">C</a><a href="/d">D</a></div>';
        $content = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p><p>' . ProseParagraphs::SUBSTANTIAL . '</p><p>'
            . ProseParagraphs::SUBSTANTIAL . '</p>'
            . $grid . '</div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringNotContainsString('jp-relatedposts', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testRemovesTheDuplicateHeadingAndTheTrailingBoilerplateTogether(): void
    {
        $grid = '<div class="jp-relatedposts"><a href="/a">A</a><a href="/b">B</a>'
            . '<a href="/c">C</a><a href="/d">D</a></div>';
        $content = '<div><h2>My Article</h2><p>' . ProseParagraphs::SUBSTANTIAL . '</p><p>'
            . ProseParagraphs::SUBSTANTIAL . '</p>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>' . $grid . '</div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::withTitles(['My Article']));

        self::assertStringNotContainsString('<h2>', $result);
        self::assertStringNotContainsString('jp-relatedposts', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testReturnsBlankInputUnchangedWithoutParsing(): void
    {
        // Readability output is always non-empty in the pipeline, but a body that
        // cannot be parsed must fall through untouched rather than crash the pass.
        self::assertSame('   ', $this->cleaner->clean('   ', BodyCleaningInputs::withTitles(['My Article'])));
    }

    public function testRestoresTheLeadIntoATextOnlyBodyInTheSharedWindow(): void
    {
        $content = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p></div>';
        $candidate = new LeadImageCandidateModel('https://cdn.test/hero.jpg', BodyCleaningInputs::pageDrawingNothing());

        $result = $this->cleaner->clean($content, BodyCleaningInputs::withLeadImage($candidate));

        self::assertStringContainsString('<img src="https://cdn.test/hero.jpg"', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }

    public function testRewritesAnInBodyEmbedAndKeepsItsPosition(): void
    {
        $html = '<h3>One</h3><div><iframe src="https://www.youtube.com/embed/aaaaaaaaaaa"></iframe></div>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>';

        $out = $this->cleaner->clean($html, BodyCleaningInputs::nothingKnown());

        self::assertStringContainsString('youtube-nocookie.com/embed/aaaaaaaaaaa', $out);
        self::assertStringNotContainsString('<iframe', $out);
    }

    /** One video per section recovers a poster per embed, all `hqdefault.jpg`; every embed stays. */
    public function testKeepsEveryInBodyEmbedWhenTheirPostersShareAStem(): void
    {
        $html = '<h4>One</h4><div><iframe src="https://www.youtube.com/embed/aaaaaaaaaaa"></iframe></div>'
            . '<h4>Two</h4><div><iframe src="https://www.youtube.com/embed/bbbbbbbbbbb"></iframe></div>'
            . '<h4>Three</h4><div><iframe src="https://www.youtube.com/embed/ccccccccccc"></iframe></div>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>';

        $out = $this->cleaner->clean($html, BodyCleaningInputs::nothingKnown());

        self::assertStringContainsString('embed/aaaaaaaaaaa', $out);
        self::assertStringContainsString('embed/bbbbbbbbbbb', $out);
        self::assertStringContainsString('embed/ccccccccccc', $out);
    }

    /** A Spotify player embedded in the body survives as an embed link the client upgrades. */
    public function testRewritesAnInBodySpotifyEmbed(): void
    {
        $html = '<p>' . ProseParagraphs::SUBSTANTIAL . '</p><h3>Playlist</h3>'
            . '<div><iframe src="https://open.spotify.com/embed/playlist/27uRYdAHvcKADidfnR8BN4"></iframe></div>';

        $out = $this->cleaner->clean($html, BodyCleaningInputs::nothingKnown());

        self::assertStringContainsString('open.spotify.com/embed/playlist/27uRYdAHvcKADidfnR8BN4', $out);
        self::assertStringNotContainsString('<iframe', $out);
    }

    /** A discovered embed is dropped when the body recovered its own, so the same video never appears twice. */
    public function testSuppressesDiscoveredEmbedsWhenTheBodyHadItsOwn(): void
    {
        $html = '<div><iframe src="https://www.youtube.com/embed/aaaaaaaaaaa"></iframe></div>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>';
        $discovered = new ArticleMediaModel([
            new MediaCandidateModel(
                MediaKind::Embed,
                'https://www.youtube-nocookie.com/embed/bbbbbbbbbbb',
                null,
                'Watch',
            ),
        ]);

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withMedia($discovered));

        self::assertStringContainsString('aaaaaaaaaaa', $out);
        self::assertStringNotContainsString('bbbbbbbbbbb', $out);
    }

    /** Audio is not an embed, so the suppression must not reach it. */
    public function testKeepsDiscoveredAudioEvenWhenTheBodyHadAnEmbed(): void
    {
        $html = '<div><iframe src="https://www.youtube.com/embed/aaaaaaaaaaa"></iframe></div>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>';
        $discovered = new ArticleMediaModel([new MediaCandidateModel(MediaKind::Audio, 'https://x.test/a.mp3')]);

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withMedia($discovered));

        self::assertStringContainsString('a.mp3', $out);
    }

    /**
     * The video reconciles into the body img that shares its poster's path UUID, in place and once; an audio
     * candidate with no matching img is top-placed.
     */
    public function testReconcilesARecoveredVideoIntoItsMatchingBodyImage(): void
    {
        $poster = 'https://media.tagesschau.de/image/7ad74081-1234-5678-9abc-def012345678/A/16x9-1920/p.jpg';
        $bodyImg = 'https://media.tagesschau.de/image/7ad74081-1234-5678-9abc-def012345678/B/16x9-big/t.jpg';
        $html = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p><figure><img src="' . $bodyImg
            . '" alt=""></figure></div>';
        $discovered = new ArticleMediaModel([
            new MediaCandidateModel(MediaKind::Video, 'https://x.test/v.mp4', $poster),
            new MediaCandidateModel(MediaKind::Audio, 'https://x.test/a.mp3'),
        ]);

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withMedia($discovered));

        self::assertSame(1, substr_count($out, '<video'));
        self::assertStringNotContainsString('<img', $out);
        self::assertLessThan(strpos($out, '<video'), strpos($out, '<audio'), 'audio has no match, so it leads');
        self::assertGreaterThan(
            strpos($out, 'Fliesstext'),
            strpos($out, '<video'),
            'the video stays in place, not at top',
        );
    }

    /**
     * The embed poster and the hero are one picture on two CDNs, so identity cannot match them; the embed is
     * top-placed and the hero is suppressed rather than stacked above it.
     */
    public function testSuppressesTheHeroWhenARecoveredEmbedIsTopPlaced(): void
    {
        $html = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p></div>';
        $lead = new LeadImageCandidateModel(
            'https://heise.cloudimg.example/thumb.jpg',
            BodyCleaningInputs::pageDrawingNothing(),
        );
        $discovered = new ArticleMediaModel([
            new MediaCandidateModel(
                MediaKind::Embed,
                'https://www.youtube-nocookie.com/embed/ccccccccccc',
                'https://i.ytimg.example/hqdefault.jpg',
                'Watch',
            ),
        ]);

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withLeadImageAndMedia($lead, $discovered));

        self::assertStringNotContainsString('heise.cloudimg.example', $out);
        self::assertStringContainsString('i.ytimg.example/hqdefault.jpg', $out);
    }

    /**
     * The first video reconciles into its matching body img, the second has no match and is top-placed, and an
     * unrelated map img is left untouched.
     */
    public function testMixesReconciledAndTopPlacedVideosInTheSamePass(): void
    {
        $video1Poster = 'https://media.tagesschau.de/image/80085f9c-1234-5678-9abc-def012345678/A/16x9-1920/p.jpg';
        $video1Body = 'https://media.tagesschau.de/image/80085f9c-1234-5678-9abc-def012345678/B/16x9-big/t.jpg';
        $video2Poster = 'https://media.tagesschau.de/image/58e272fd-1234-5678-9abc-def012345678/A/16x9-1920/p.jpg';
        $mapImg = 'https://media.tagesschau.de/image/deadbeef-0000-0000-0000-000000000000/A/map.jpg';
        $html = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p>'
            . '<figure><img src="' . $video1Body . '" alt=""></figure>'
            . '<figure><img src="' . $mapImg . '" alt=""></figure></div>';
        $discovered = new ArticleMediaModel([
            new MediaCandidateModel(MediaKind::Video, 'https://x.test/v1.mp4', $video1Poster),
            new MediaCandidateModel(MediaKind::Video, 'https://x.test/v2.mp4', $video2Poster),
        ]);

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withMedia($discovered));

        self::assertSame(2, substr_count($out, '<video'));
        self::assertSame(1, substr_count($out, '<img'));
        self::assertStringContainsString($mapImg, $out);
        self::assertLessThan(strpos($out, 'v1.mp4'), strpos($out, 'v2.mp4'), 'the unmatched video leads');
    }

    /** The <a> guard: a body img inside an anchor is not reconciled even when its asset matches. */
    public function testDoesNotReconcileABodyImageInsideAnAnchor(): void
    {
        $poster = 'https://media.tagesschau.de/image/7ad74081-1234-5678-9abc-def012345678/A/16x9-1920/p.jpg';
        $bodyImg = 'https://media.tagesschau.de/image/7ad74081-1234-5678-9abc-def012345678/B/16x9-big/t.jpg';
        $html = '<div><p>' . ProseParagraphs::SUBSTANTIAL . '</p>'
            . '<a href="https://x.test/story"><img src="' . $bodyImg . '" alt=""></a></div>';
        $discovered = new ArticleMediaModel([
            new MediaCandidateModel(MediaKind::Video, 'https://x.test/v.mp4', $poster),
        ]);

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withMedia($discovered));

        self::assertStringContainsString('<img', $out);
        self::assertStringContainsString('<video', $out);
    }

    /**
     * A paid video post: a byline card ("Paid"), then the gated-video poster link, then the teaser. The poster link is
     * the reader's play-overlay hook and must survive.
     */
    public function testKeepsTheGatedVideoPosterBelowASubstackBylineCard(): void
    {
        $poster = 'https://substackcdn.com/image/fetch/w_1200/https%3A%2F%2Fsubstack-video.s3.amazonaws.com%2Fp.png';
        $html = '<div><div><p>Sheldrake—Vernon Dialogue 103</p></div>'
            . '<div><p><time datetime="2026-08-25T10:44:42Z">Aug 25, 2026</time></p><p>∙ Paid</p></div>'
            . '<div><p><a href="https://x.substack.com/p/plants"><img src="' . $poster . '"'
            . ' alt="Video — open the original article to watch" width="1280" height="720"></a></p>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p></div></div>';
        $lead = new LeadImageCandidateModel($poster, BodyCleaningInputs::pageDrawingNothing());

        $out = $this->cleaner->clean($html, BodyCleaningInputs::withLeadImage($lead));

        self::assertStringContainsString('alt="Video — open the original article to watch"', $out);
        self::assertSame(1, substr_count($out, '<img'), 'the poster is the only picture, no restored hero');
    }

    public function testLinksABareSubstackPoster(): void
    {
        $content = '<p><img src="https://substackcdn.com/image/youtube/w_728/aaaaaaaaaaa"></p>'
            . '<p>' . ProseParagraphs::SUBSTANTIAL . '</p>';

        $out = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringContainsString('href="https://www.youtube-nocookie.com/embed/aaaaaaaaaaa"', $out);
    }

    /**
     * A masthead menu long enough that its text exceeds LeadingEngagementCleaner's own
     * navigation-label threshold: only NavigationChromeTrimmer's landmark-based rule removes it.
     */
    public function testStripsALeadingNavLandmarkTooLongForTheEngagementCleanerToCatch(): void
    {
        $nav = '<nav><a href="/a">The Editorial Desk And Opinion Section</a>'
            . '<a href="/b">Long Form Investigative Reporting Hub</a>'
            . '<a href="/c">Culture Arts And Entertainment Coverage</a>'
            . '<a href="/d">World News And Global Affairs Section</a></nav>';
        $content = '<div id="wrap">' . $nav . '<main><p>' . ProseParagraphs::SUBSTANTIAL . '</p></main></div>';

        $result = $this->cleaner->clean($content, BodyCleaningInputs::nothingKnown());

        self::assertStringNotContainsString('<nav', $result);
        self::assertStringContainsString('Fliesstext', $result);
    }
}
