<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\DigestHtmlRenderer;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use App\Service\Outbound\Mail\Digest\Pass\DigestDealing;
use App\Tests\Support\BuildsDigestParts;
use App\Tests\Support\DigestTwigEnvironment;
use App\Tests\Support\FixedPublicBaseUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class DigestHtmlRendererTest extends TestCase
{
    use BuildsDigestParts;

    private function renderer(): DigestHtmlRenderer
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translationsDirectory = \dirname(__DIR__, 5) . '/translations';
        foreach (['en', 'de', 'fr', 'es'] as $locale) {
            $translator->addResource('yaml', "{$translationsDirectory}/emails.{$locale}.yaml", $locale, 'emails');
        }

        $links = new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example'));

        return new DigestHtmlRenderer(
            DigestTwigEnvironment::withTranslator($translator),
            $links,
            new MockClock('2026-08-30T12:00:00Z'),
        );
    }

    private function card(string $title, ?string $imageUrl): DigestEntryModel
    {
        return new DigestEntryModel(
            $title,
            'ZDFheute',
            'A short summary.',
            'https://reader.example/?entry=1',
            new \DateTimeImmutable('2026-08-30T09:48:00Z'),
            $imageUrl,
            'https://site/favicon.ico',
        );
    }

    public function testNamesEachPartAboveItsSections(): void
    {
        $searches = new DigestPartModel(
            'digest.part_saved_searches',
            [new DigestGroupModel('Thailand', 10, [], 'https://reader.example/?q=Thailand')],
        );
        $rules = new DigestPartModel(
            'digest.part_rules',
            [new DigestGroupModel('Work', 2, [], 'https://reader.example/?view=labeled&label=1')],
        );

        $html = $this->renderer()->render(
            new DigestModel([$searches, $rules], 12, 'https://reader.example/'),
            new DigestImageSetModel([], []),
            'en',
        );

        $savedSearchesPosition = self::findPartHeadingPosition($html, 'Saved searches');
        $rulesPosition = self::findPartHeadingPosition($html, 'Rules');
        self::assertNotNull($savedSearchesPosition);
        self::assertNotNull($rulesPosition);
        self::assertLessThan(strpos($html, 'Thailand (10)'), $savedSearchesPosition);
        self::assertGreaterThan(strpos($html, 'Thailand (10)'), $rulesPosition);
        self::assertLessThan(strpos($html, 'Work (2)'), $rulesPosition);
    }

    public function testAPartWithoutSectionsIsNotNamed(): void
    {
        $rules = new DigestPartModel('digest.part_rules', [new DigestGroupModel('Work', 2, [], '')]);

        $html = $this->renderer()->render(new DigestModel([$rules], 2, ''), new DigestImageSetModel([], []), 'en');

        self::assertNotNull(self::findPartHeadingPosition($html, 'Rules'));
        self::assertNull(self::findPartHeadingPosition($html, 'Saved searches'));
        self::assertNull(self::findPartHeadingPosition($html, 'Followed stories'));
    }

    /** @param \Closure(string): string $sourceFor */
    #[DataProvider('imageSources')]
    public function testAFullMailStaysBelowGmailsClip(\Closure $sourceFor, string $sourcePrefix): void
    {
        $sourceByUrl = [];
        $entries = [];
        for ($entryId = 1234567; \count($entries) < DigestDealing::PER_MAIL; ++$entryId) {
            $imageUrl = "https://cdn.example.com/images/{$entryId}.jpg";
            $faviconUrl = "https://news{$entryId}.example.com/favicon.ico";
            $sourceByUrl[$imageUrl] = $sourceFor($imageUrl);
            $sourceByUrl[$faviconUrl] = $sourceFor($faviconUrl);
            $entries[] = new DigestEntryModel(
                str_pad('Council agrees on the new budget after a long night', 90, ' of talks'),
                'The Example Morning Post',
                str_pad('The vote came after weeks of argument', 200, ' about schools and roads'),
                'https://reader.example/?entry=' . $entryId,
                new \DateTimeImmutable('2026-08-30T09:48:00Z'),
                $imageUrl,
                $faviconUrl,
            );
        }
        $groups = [];
        foreach (array_chunk($entries, 4) as $section => $sectionEntries) {
            $groups[] = new DigestGroupModel(
                "Climate policy {$section}",
                31,
                $sectionEntries,
                'https://reader.example/?q=climate%20policy%20' . $section,
            );
        }
        $partNames = ['saved_searches', 'followed_stories', 'rules'];
        $parts = array_map(
            static fn (string $partName, array $partGroups): DigestPartModel
                => new DigestPartModel('digest.part_' . $partName, $partGroups),
            $partNames,
            array_chunk($groups, 5),
        );

        $html = $this->renderer()->render(
            new DigestModel($parts, 465, 'https://reader.example/?view=saved-searches'),
            new DigestImageSetModel([], $sourceByUrl),
            'en',
        );

        self::assertSame(DigestDealing::PER_MAIL, substr_count($html, 'class="card-title"'));
        self::assertSame(2 * DigestDealing::PER_MAIL, substr_count($html, 'src="' . $sourcePrefix));
        self::assertLessThan(100 * 1024, \strlen($html));
    }

    /** @return iterable<string, array{\Closure(string): string, string}> */
    public static function imageSources(): iterable
    {
        yield 'embedded' => [
            static fn (string $url): string => 'cid:img' . substr(hash('xxh128', $url), 0, 16),
            'cid:img',
        ];
        yield 'linked' => [
            static fn (string $url): string
                => 'https://reader.example/api/digest-images/' . substr(hash('sha256', $url), 0, 22),
            'https://reader.example/api/digest-images/',
        ];
    }

    public function testRendersCardWithImageAndTheEntryLink(): void
    {
        $group = new DigestGroupModel(
            'Thailand',
            10,
            array_fill(0, 3, $this->card('Thailand-Urlaub', 'https://cdn/1.jpg')),
            'https://reader.example/?q=Thailand',
        );
        $model = new DigestModel([self::buildPart($group)], 10, 'https://reader.example/');
        $images = new DigestImageSetModel(
            [],
            ['https://cdn/1.jpg' => 'cid:imgABC', 'https://site/favicon.ico' => 'cid:imgFAV'],
        );

        $html = $this->renderer()->render($model, $images, 'en');

        self::assertStringContainsString('Thailand-Urlaub', $html);
        self::assertStringContainsString('https://reader.example/?entry=1', $html);
        self::assertStringContainsString('cid:imgABC', $html);
        self::assertStringContainsString('cid:imgFAV', $html);
        self::assertStringContainsString('+7 more in "Thailand"', $html);
        self::assertStringContainsString('cid:digestlogo', $html);
        self::assertStringContainsString('simple feed reader', $html);
    }

    public function testTextOnlyCardHasNoImgTag(): void
    {
        $group = new DigestGroupModel(
            'Thailand',
            1,
            [$this->card('No image here', null)],
            'https://reader.example/?q=Thailand',
        );
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');
        $images = new DigestImageSetModel([], ['https://site/favicon.ico' => 'cid:imgFAV']);

        $html = $this->renderer()->render($model, $images, 'en');

        self::assertStringContainsString('No image here', $html);
        self::assertStringNotContainsString('cid:imgABC', $html);
    }

    public function testOverflowGroupRendersHeadingAndMoreLinkOnly(): void
    {
        $group = new DigestGroupModel('Bundesliga', 12, [], 'https://reader.example/?q=Bundesliga');
        $model = new DigestModel([self::buildPart($group)], 12, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringContainsString('Bundesliga (12)', $html);
        self::assertStringContainsString('+12 more in "Bundesliga"', $html);
    }

    public function testZeroRemainingRendersNoMoreLink(): void
    {
        $entries = [$this->card('All shown', null)];
        $group = new DigestGroupModel('Thailand', 1, $entries, 'https://reader.example/?q=Thailand');
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringNotContainsString('more in', $html);
    }

    public function testHeaderShowsTheTotalEntryCount(): void
    {
        $model = new DigestModel([], 22, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringContainsString('22 new entries', $html);
    }

    public function testTheHeaderIsDatedByTheInjectedClock(): void
    {
        $model = new DigestModel([], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        $clockDay = (new \IntlDateFormatter('en', \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, 'UTC'))
            ->format(new \DateTimeImmutable('2026-08-30T12:00:00Z'));
        self::assertIsString($clockDay);
        self::assertStringContainsString($clockDay, $html);
    }

    public function testGroupHeadingShowsTermAndItsCount(): void
    {
        $group = new DigestGroupModel('Thailand', 10, [], 'https://reader.example/?q=Thailand');

        $model = new DigestModel([self::buildPart($group)], 10, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringContainsString('Thailand (10)', $html);
    }

    #[DataProvider('provideSettingsLinkLabels')]
    public function testFooterCarriesTheSettingsLink(string $locale, string $label): void
    {
        $model = new DigestModel([], 0, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), $locale);

        self::assertMatchesRegularExpression(
            '~<a href="https://reader\.example/settings/email-digest"[^>]*>' . preg_quote($label, '~') . '</a>~',
            $html,
        );
    }

    private static function findPartHeadingPosition(string $html, string $heading): ?int
    {
        $pattern = '~class="part-heading"[^>]*>\s*' . preg_quote($heading, '~') . '\s*<~';

        return 1 === preg_match($pattern, $html, $matches, PREG_OFFSET_CAPTURE) ? $matches[0][1] : null;
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideSettingsLinkLabels(): iterable
    {
        yield 'English' => ['en', 'Settings → Email digest'];
        yield 'German' => ['de', 'Einstellungen → E-Mail-Digest'];
        yield 'French' => ['fr', 'Paramètres → Récapitulatif par e-mail'];
        yield 'Spanish' => ['es', 'Configuración → Resumen por correo'];
    }

    public function testRenderedPageCarriesAllFourBodySectionsInOrder(): void
    {
        $group = new DigestGroupModel(
            'Thailand',
            10,
            array_fill(0, 3, $this->card('Thailand-Urlaub', 'https://cdn/1.jpg')),
            'https://reader.example/?q=Thailand',
        );
        $model = new DigestModel([self::buildPart($group)], 10, 'https://reader.example/');
        $images = new DigestImageSetModel(
            [],
            ['https://cdn/1.jpg' => 'cid:imgABC', 'https://site/favicon.ico' => 'cid:imgFAV'],
        );

        $html = $this->renderer()->render($model, $images, 'en');

        $headerPosition = strpos($html, 'simple feed reader');
        $introPosition = strpos($html, 'saved searches');
        $groupPosition = strpos($html, 'Thailand-Urlaub');
        $footerPosition = strpos($html, 'https://reader.example/settings/email-digest');

        self::assertNotFalse($headerPosition, 'header section is missing');
        self::assertNotFalse($introPosition, 'intro section is missing');
        self::assertNotFalse($groupPosition, 'group section is missing');
        self::assertNotFalse($footerPosition, 'footer section is missing');
        self::assertGreaterThan($headerPosition, $introPosition);
        self::assertGreaterThan($introPosition, $groupPosition);
        self::assertGreaterThan($groupPosition, $footerPosition);
    }

    public function testDocumentIsMobileReadyWithViewportAndOutlookGhostTable(): void
    {
        $model = new DigestModel([], 0, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringContainsString('<meta name="viewport" content="width=device-width,initial-scale=1">', $html);
        self::assertStringContainsString('text-size-adjust: 100%', $html);
        self::assertStringContainsString(
            '<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0"><tr><td><![endif]-->',
            $html,
        );
        self::assertStringContainsString('<!--[if mso]></td></tr></table><![endif]-->', $html);
    }

    public function testSheetIsFluidWithMaxWidthAndTightOuterFrame(): void
    {
        $model = new DigestModel([], 0, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        // width:100% must sit beside max-width so Apple Mail fills the screen
        // instead of shrinking the sheet to its content width (#886).
        self::assertStringContainsString('width: 100%; max-width: 600px', $html);
        self::assertStringContainsString('padding: 12px 8px', $html);
    }

    public function testBodyDeclaresZeroPaddingSoIphoneMailDropsItsReadingInset(): void
    {
        $model = new DigestModel([], 0, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertMatchesRegularExpression('/<body[^>]+style="[^"]*\bpadding: 0;/', $html);
    }

    public function testStylesAreInlinedOntoElements(): void
    {
        $group = new DigestGroupModel(
            'Thailand',
            1,
            [$this->card('Thailand-Urlaub', null)],
            'https://reader.example/?q=Thailand',
        );
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertMatchesRegularExpression(
            '/<a[^>]+style="[^"]*font-size: 16px[^"]*"[^>]*>Thailand-Urlaub<\/a>/',
            $html,
        );
    }

    public function testTitleTextIsHtmlEscaped(): void
    {
        $group = new DigestGroupModel(
            'Thailand',
            1,
            [$this->card('<script>alert(1)</script>', null)],
            'https://reader.example/?q=Thailand',
        );
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testEscapedTextSubstitutesInvalidUtf8Bytes(): void
    {
        $card = new DigestEntryModel(
            "Broken \xFF title",
            'Feed',
            '',
            'https://reader.example/?entry=1',
            null,
            null,
            null,
        );
        $group = new DigestGroupModel('Thailand', 1, [$card], 'https://reader.example/?q=Thailand');
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringContainsString("Broken \u{FFFD} title", $html);
    }

    public function testAStoryTitleIsShownAsText(): void
    {
        $group = new DigestGroupModel('Q&A <b>"live"</b>', 1, [], 'https://reader.example/trending/stories/1');
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertStringContainsString('Q&amp;A &lt;b&gt;', $html);
        self::assertStringNotContainsString('<b>', $html);
    }

    public function testTheOpenReaderLinkIsThePages(): void
    {
        $model = new DigestModel([], 0, 'https://reader.example/start');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertMatchesRegularExpression('#<a href="https://reader\.example/start" class="open-reader"#', $html);
    }

    public function testUntitledEntryLinksWithTheFeedName(): void
    {
        $cards = [$this->card('', null)];
        $group = new DigestGroupModel('Thailand', 1, $cards, 'https://reader.example/?q=Thailand');
        $model = new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');

        $html = $this->renderer()->render($model, new DigestImageSetModel([], []), 'en');

        self::assertMatchesRegularExpression('/class="card-title"[^>]*>ZDFheute<\/a>/', $html);
    }
}
