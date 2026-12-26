<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\Factory;

use App\Entity\DigestSettings;
use App\Enum\DigestFormat;
use App\Enum\DigestImageDelivery;
use App\Service\Outbound\Image\GuardedImageDownloader\GuardedImageDownloaderInterface;
use App\Service\Outbound\Image\ImageResizer\ImageResizerInterface;
use App\Service\Outbound\Image\Model\DownloadedImageModel;
use App\Service\Outbound\Mail\Digest\DigestBrandLogo;
use App\Service\Outbound\Mail\Digest\DigestHtmlRenderer;
use App\Service\Outbound\Mail\Digest\DigestImagePreparer\DigestImagePreparer;
use App\Service\Outbound\Mail\Digest\DigestImagePreparer\DigestImagePreparerInterface;
use App\Service\Outbound\Mail\Digest\DigestImageStore;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\DigestTextRenderer;
use App\Service\Outbound\Mail\Digest\EmbeddedDigestImages;
use App\Service\Outbound\Mail\Digest\Factory\DigestMailFactory;
use App\Service\Outbound\Mail\Digest\LinkedDigestImages;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use App\Service\Outbound\Mail\Digest\Model\EmbeddedImageModel;
use App\Service\Outbound\Mail\MailSendingSettings\MailSendingSettingsInterface;
use App\Service\Outbound\Mail\Settings\Model\MailIdentityModel;
use App\Tests\Support\BuildsDigestParts;
use App\Tests\Support\DigestTwigEnvironment;
use App\Tests\Support\FixedPublicBaseUrl;
use App\Tests\Support\UnsavedUserSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class DigestMailFactoryTest extends TestCase
{
    use BuildsDigestParts;

    private function factory(DigestImageSetModel $set): DigestMailFactory
    {
        $preparer = $this->createStub(DigestImagePreparerInterface::class);
        $preparer->method('prepareImages')->willReturn($set);

        return $this->factoryPreparingWith($preparer);
    }

    private function factoryPreparingWith(DigestImagePreparerInterface $preparer): DigestMailFactory
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translationsDirectory = \dirname(__DIR__, 6) . '/translations';
        $translator->addResource('yaml', "{$translationsDirectory}/emails.en.yaml", 'en', 'emails');
        $translator->addResource('yaml', "{$translationsDirectory}/emails.de.yaml", 'de', 'emails');
        $links = new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example'));

        return new DigestMailFactory(
            $preparer,
            new DigestTextRenderer($translator),
            new DigestHtmlRenderer(
                DigestTwigEnvironment::withTranslator($translator),
                $links,
                new MockClock('2026-08-30T12:00:00Z'),
            ),
            $links,
            new DigestBrandLogo(\dirname(__DIR__, 6)),
            $this->mailIdentity('noreply@feeds.example.com', 'Simple Feed Reader'),
        );
    }

    private function model(): DigestModel
    {
        $entry = new DigestEntryModel(
            'Rust 1.80',
            'Rust Blog',
            'Summary.',
            'https://reader.example/?entry=1',
            null,
            null,
            null,
        );

        $group = new DigestGroupModel('rust', 1, [$entry], 'https://reader.example/?q=rust');

        return new DigestModel([self::buildPart($group)], 1, 'https://reader.example/');
    }

    public function testBothFormatsShowTheSameArticles(): void
    {
        $urls = array_map(static fn (int $index): string => 'https://reader.example/?entry=' . $index, range(101, 112));
        $entries = array_map(
            static fn (string $url): DigestEntryModel
                => new DigestEntryModel('Post', 'Feed', '', $url, null, null, null),
            $urls,
        );
        $model = new DigestModel(
            [self::buildPart(
                new DigestGroupModel('rust', 12, $entries, ''),
                new DigestGroupModel('golang', 4, [], 'https://reader.example/?q=golang'),
            )],
            16,
            '',
        );

        $email = $this->factory(new DigestImageSetModel([], []))
            ->build($this->settings(DigestFormat::Html), $model);

        foreach ($urls as $url) {
            self::assertStringContainsString($url, (string) $email->getHtmlBody());
            self::assertStringContainsString($url, (string) $email->getTextBody());
        }
        self::assertStringContainsString('golang (4)', (string) $email->getHtmlBody());
        self::assertStringContainsString('golang (4)', (string) $email->getTextBody());
    }

    private function settings(DigestFormat $format): DigestSettings
    {
        $settings = UnsavedUserSettings::digest();
        $settings->setFormat($format);

        return $settings;
    }

    public function testHtmlFormatBuildsAlternativeWithHtmlTextAndInlineImage(): void
    {
        $set = new DigestImageSetModel([new EmbeddedImageModel('imgFAV', 'PNGBYTES', 'image/png')], []);

        $email = $this->factory($set)->build($this->settings(DigestFormat::Html), $this->model());

        self::assertNotNull($email->getHtmlBody());
        self::assertNotNull($email->getTextBody());
        $attachments = $email->getAttachments();
        self::assertCount(2, $attachments, 'The brand logo and the one embedded image are inline parts.');
        $filenames = array_map(static fn ($part) => $part->getFilename(), $attachments);
        self::assertContains(DigestHtmlRenderer::LOGO_CID, $filenames, 'The brand logo is embedded by its CID name.');
        $header = $email->getHeaders()->get('List-Unsubscribe');
        self::assertNotNull($header);
        self::assertSame('<https://reader.example/settings/email-digest>', $header->getBodyAsString());
    }

    public function testTextFormatBuildsPlainTextOnly(): void
    {
        $email = $this->factory(new DigestImageSetModel([], []))
            ->build($this->settings(DigestFormat::Text), $this->model());

        self::assertNull($email->getHtmlBody());
        self::assertNotNull($email->getTextBody());
        self::assertCount(0, $email->getAttachments());
    }

    public function testALinkedMailCarriesOnlyTheLogo(): void
    {
        $downloader = $this->createStub(GuardedImageDownloaderInterface::class);
        $downloader->method('download')->willReturn(new DownloadedImageModel('u', 'RAW', 'image/jpeg'));
        $resizer = $this->createStub(ImageResizerInterface::class);
        $resizer->method('coverJpeg')->willReturn('JPG');
        $store = new DigestImageStore(new ArrayAdapter());
        $links = new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example'));
        $preparer = new DigestImagePreparer(
            $downloader,
            $resizer,
            new NullLogger(),
            new EmbeddedDigestImages(),
            new LinkedDigestImages($store, $links, new NullLogger()),
        );
        $settings = $this->settings(DigestFormat::Html);
        $settings->setImageDelivery(DigestImageDelivery::Linked);
        $entry = new DigestEntryModel('Post', 'Feed', '', 'https://e/1', null, 'https://cdn/1.jpg', null);
        $model = new DigestModel([self::buildPart(new DigestGroupModel('rust', 1, [$entry], ''))], 1, '');

        $email = $this->factoryPreparingWith($preparer)->build($settings, $model);

        $filenames = array_map(static fn ($part) => $part->getFilename(), $email->getAttachments());
        self::assertSame([DigestHtmlRenderer::LOGO_CID], $filenames);
        $name = $store->saveImage(new DigestImageModel('JPG', 'image/jpeg'));
        self::assertStringContainsString(
            'src="https://reader.example/api/digest-images/' . $name . '"',
            (string) $email->getHtmlBody(),
        );
    }

    public function testAPlainTextDigestNeverPreparesImages(): void
    {
        $preparer = $this->createMock(DigestImagePreparerInterface::class);
        $preparer->expects($this->never())->method('prepareImages');
        $settings = $this->settings(DigestFormat::Text);
        $settings->setImageDelivery(DigestImageDelivery::Linked);

        $this->factoryPreparingWith($preparer)->build($settings, $this->model());
    }

    private function mailIdentity(string $address, string $name): MailSendingSettingsInterface
    {
        $settings = $this->createStub(MailSendingSettingsInterface::class);
        $settings->method('identity')->willReturn(new MailIdentityModel($address, $name));

        return $settings;
    }
}
