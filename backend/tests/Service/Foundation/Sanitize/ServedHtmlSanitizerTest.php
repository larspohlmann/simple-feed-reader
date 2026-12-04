<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\Sanitize;

use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use PHPUnit\Framework\TestCase;

final class ServedHtmlSanitizerTest extends TestCase
{
    public function testStripsScriptsEventHandlersAndClobberingAttributes(): void
    {
        $served = new ServedHtmlSanitizer()
            ->sanitize('<p id="a" name="b" onclick="x()">Hi</p><script>alert(1)</script>');

        $this->assertStringContainsString('<p>Hi</p>', $served);
        $this->assertStringNotContainsString('script', $served);
        $this->assertStringNotContainsString('onclick', $served);
        $this->assertStringNotContainsString('id=', $served);
        $this->assertStringNotContainsString('name=', $served);
    }

    public function testServesTheValidTextOfABodyWithAnInvalidByte(): void
    {
        $served = new ServedHtmlSanitizer()->sanitize("<p>ok \xB1 end</p>");

        $this->assertStringContainsString('ok ', $served);
        $this->assertStringContainsString(' end', $served);
        $this->assertTrue(mb_check_encoding($served, 'UTF-8'));
    }

    public function testKeepsWhatTheWriteTimeAllowListKeeps(): void
    {
        $html = '<figure class="figure"><img src="https://i.example/a.jpg" data-srcset="https://i.example/a.jpg 640w"'
            . ' loading="lazy"></figure><audio class="audio" src="https://a.example/a.mp3"></audio>';

        $served = new ServedHtmlSanitizer()->sanitize($html);

        $this->assertSame((string) new EntrySanitizer(new TrailingBlankRemover())->sanitize($html), $served);
        $this->assertStringContainsString('class="figure"', $served);
        $this->assertStringContainsString('data-srcset=', $served);
        $this->assertStringContainsString('class="audio"', $served);
    }

    public function testStripsJavascriptUrls(): void
    {
        $served = new ServedHtmlSanitizer()->sanitize('<a href="javascript:alert(1)">x</a>');

        $this->assertStringNotContainsString('javascript:', $served);
    }

    public function testServesABodyLongerThanTheWriteCapWhole(): void
    {
        $html = '<p>' . str_repeat('a', 200_000) . '</p>';

        $this->assertSame($html, new ServedHtmlSanitizer()->sanitize($html));
    }

    public function testForcesSafeLinkAttributes(): void
    {
        $served = new ServedHtmlSanitizer()->sanitize('<a href="https://x.example/">x</a>');

        $this->assertStringContainsString('rel="noopener noreferrer"', $served);
        $this->assertStringContainsString('target="_blank"', $served);
    }
}
