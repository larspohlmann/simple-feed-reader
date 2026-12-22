<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Fetch\Pass;

use App\Service\Outbound\Fetch\Pass\StreamedBody;
use App\Tests\Support\TemporaryUpload;
use PHPUnit\Framework\TestCase;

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
}
