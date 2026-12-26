<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\DigestTextRenderer;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * Runs against the shipped `emails` translation files, not a stub translator, so a missing or misspelled catalog key
 * fails instead of echoing the key.
 */
final class DigestTextRendererTest extends TestCase
{
    private DigestTextRenderer $renderer;

    protected function setUp(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translationsDirectory = \dirname(__DIR__, 5) . '/translations';
        foreach (['en', 'de', 'fr', 'es'] as $locale) {
            $translator->addResource('yaml', "{$translationsDirectory}/emails.{$locale}.yaml", $locale, 'emails');
        }

        $this->renderer = new DigestTextRenderer($translator);
    }

    public function testTwoGroupModelRendersSubjectAndBodyInEnglish(): void
    {
        $model = $this->twoGroupModel();

        $rendered = $this->renderer->render($model, 'en');

        self::assertStringContainsString('7', $rendered->subject);

        self::assertStringStartsWith(
            'These are the new entries from your saved searches, followed stories and rules.',
            $rendered->body,
        );

        self::assertStringContainsString('rust (5)', $rendered->body);
        self::assertStringContainsString('golang (2)', $rendered->body);

        self::assertStringContainsString(
            "Rust 1.80 released — Rust Blog\n  A short summary.\n  https://example.com/1",
            $rendered->body,
        );
        self::assertStringContainsString("Second post — Rust Blog\n  https://example.com/2", $rendered->body);

        self::assertStringContainsString('+ more', $rendered->body);
        self::assertStringContainsString('https://reader.example/digest?q=rust', $rendered->body);

        self::assertStringContainsString('Settings', $rendered->body);
    }

    public function testGermanLocaleTranslatesFixedStrings(): void
    {
        $model = $this->twoGroupModel();

        $rendered = $this->renderer->render($model, 'de');

        self::assertStringStartsWith('Das sind die neuen Einträge', $rendered->body);
        self::assertStringContainsString('Einstellungen', $rendered->body);
    }

    #[DataProvider('provideFixedTexts')]
    public function testNamesTheSourcesAndTheDigestPageInEveryLanguage(
        string $locale,
        string $intro,
        string $footer,
    ): void {
        $body = $this->renderer->render($this->twoGroupModel(), $locale)->body;

        self::assertStringStartsWith($intro . "\n\n", $body);
        self::assertStringEndsWith("\n\n" . $footer, $body);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideFixedTexts(): iterable
    {
        yield 'English' => [
            'en',
            'These are the new entries from your saved searches, followed stories and rules.',
            'Manage your digest in Settings → Email digest.',
        ];
        yield 'German' => [
            'de',
            'Das sind die neuen Einträge aus deinen gespeicherten Suchen, gefolgten Stories und Regeln.',
            'Verwalte deinen Digest unter Einstellungen → E-Mail-Digest.',
        ];
        yield 'French' => [
            'fr',
            'Voici les nouveaux articles de vos recherches enregistrées, de vos sujets suivis et de vos règles.',
            'Gérez votre récapitulatif dans Paramètres → Récapitulatif par e-mail.',
        ];
        yield 'Spanish' => [
            'es',
            'Estas son las entradas nuevas de tus búsquedas guardadas, noticias seguidas y reglas.',
            'Gestiona tu resumen en Configuración → Resumen por correo.',
        ];
    }

    public function testBodyContainsNoLiteralBackslashN(): void
    {
        $rendered = $this->renderer->render($this->twoGroupModel(), 'en');

        self::assertStringNotContainsString('\\n', $rendered->body);
    }

    public function testUntitledEntryIsListedByItsFeedName(): void
    {
        $entry = new DigestEntryModel('', 'Rust Blog', '', 'https://example.com/1', null, null, null);
        $group = new DigestGroupModel('rust', 1, [$entry], '');

        $rendered = $this->renderer->render(new DigestModel([self::part($group)], 1, ''), 'en');

        self::assertStringContainsString("• Rust Blog\n", $rendered->body);
        self::assertStringNotContainsString('—', $rendered->body);
    }

    public function testAGroupWithoutAPlaceIsItsHeadingAndItsLink(): void
    {
        $group = new DigestGroupModel('rust', 3, [], 'https://reader.example/digest?q=rust');

        $body = $this->renderer->render(new DigestModel([self::part($group)], 3, ''), 'en')->body;

        self::assertStringContainsString("rust (3)\n+ more → https://reader.example/digest?q=rust\n\n", $body);
    }

    /** @param list<string> $headings */
    #[DataProvider('providePartHeadings')]
    public function testNamesEachPartInEveryLanguage(string $locale, array $headings): void
    {
        $group = new DigestGroupModel('rust', 5, [], 'https://reader.example/digest?q=rust');
        $parts = array_map(
            static fn (string $key): DigestPartModel => new DigestPartModel($key, [$group]),
            ['digest.part_saved_searches', 'digest.part_followed_stories', 'digest.part_rules'],
        );

        $body = $this->renderer->render(new DigestModel($parts, 5, ''), $locale)->body;

        foreach ($headings as $heading) {
            self::assertStringContainsString("\n\n" . $heading . "\n\n" . 'rust (5)', $body);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function providePartHeadings(): iterable
    {
        yield 'English' => ['en', ['SAVED SEARCHES', 'FOLLOWED STORIES', 'RULES']];
        yield 'German' => ['de', ['GESPEICHERTE SUCHEN', 'GEFOLGTE STORIES', 'REGELN']];
        yield 'French' => ['fr', ['RECHERCHES ENREGISTRÉES', 'SUJETS SUIVIS', 'RÈGLES']];
        yield 'Spanish' => ['es', ['BÚSQUEDAS GUARDADAS', 'NOTICIAS SEGUIDAS', 'REGLAS']];
    }

    private static function part(DigestGroupModel $first, DigestGroupModel ...$others): DigestPartModel
    {
        return new DigestPartModel('digest.part_saved_searches', [$first, ...array_values($others)]);
    }

    private function twoGroupModel(): DigestModel
    {
        $rustEntries = [
            new DigestEntryModel(
                'Rust 1.80 released',
                'Rust Blog',
                'A short summary.',
                'https://example.com/1',
                null,
                null,
                null,
            ),
            new DigestEntryModel('Second post', 'Rust Blog', '', 'https://example.com/2', null, null, null),
        ];
        $rust = new DigestGroupModel('rust', 5, $rustEntries, 'https://reader.example/digest?q=rust');

        $golangEntries = [
            new DigestEntryModel('Golang release', 'Go Blog', '', 'https://example.com/3', null, null, null),
            new DigestEntryModel('Golang patch', 'Go Blog', '', 'https://example.com/4', null, null, null),
        ];
        $golang = new DigestGroupModel('golang', 2, $golangEntries, '');

        return new DigestModel([self::part($rust, $golang)], 7, '');
    }
}
