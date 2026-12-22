<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Pass;

use App\Service\Outbound\Fetch\Exception\UploadUnreadableException;
use App\Service\Outbound\Fetch\Pass\StreamedBody;
use App\Tests\Support\TemporaryUpload;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;

final class StreamedBodyTest extends TestCase
{
    private const int MEGABYTE = 1024 * 1024;

    private TemporaryUpload $upload;

    protected function setUp(): void
    {
        $this->upload = TemporaryUpload::ofSize(3 * self::MEGABYTE);
    }

    protected function tearDown(): void
    {
        $this->upload->remove();
    }

    public function testAStreamedFormKnowsItsLength(): void
    {
        $body = StreamedBody::fromForm($this->upload->buildForm('A cat'));
        $sent = implode('', iterator_to_array($body->openBody(), false));

        self::assertSame(\strlen($sent), $body->contentLength());
        self::assertGreaterThan(3 * self::MEGABYTE, $body->contentLength());
        self::assertStringContainsString('A cat', $sent);
        self::assertStringContainsString($this->upload->contents(), $sent);
    }

    public function testEveryOpeningStartsFromTheBeginning(): void
    {
        $body = StreamedBody::fromForm($this->upload->buildForm('A cat'));
        foreach ($body->openBody() as $chunk) {
            break;
        }

        self::assertSame($body->contentLength(), \strlen(implode('', iterator_to_array($body->openBody(), false))));
    }

    public function testAVanishedFileIsAnUnreadableUpload(): void
    {
        $gone = TemporaryUpload::ofSize(1);
        $body = StreamedBody::fromForm($gone->buildForm('A cat'));
        $gone->remove();

        $this->expectException(UploadUnreadableException::class);
        iterator_to_array($body->openBody(), false);
    }

    public function testAReadThatFailsIsAnUnreadableUpload(): void
    {
        $failing = new class ('') extends DataPart {
            /** @return iterable<false> */
            public function bodyToIterable(): iterable
            {
                yield false;
            }
        };
        $body = StreamedBody::fromForm(new FormDataPart(['file' => $failing]));

        $this->expectException(UploadUnreadableException::class);
        iterator_to_array($body->openBody(), false);
    }
}
