<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\Profile;

use App\Service\Curation\Recommendation\Profile\ProfileHtmlRenderer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ProfileHtmlRendererTest extends KernelTestCase
{
    public function testHeadingsBoldAndListsBecomeHtml(): void
    {
        self::assertSame(
            "<h2>Interests</h2>\n<ul>\n<li><strong>Maps</strong> and <em>cycling</em></li>\n<li>Jazz</li>\n</ul>",
            $this->renderer()->buildHtml("## Interests\n\n- **Maps** and *cycling*\n- Jazz"),
        );
    }

    public function testASingleLineBreakStaysALineBreak(): void
    {
        self::assertSame(
            "<p>Likes maps.<br />\nAvoids sport.</p>",
            $this->renderer()->buildHtml("Likes maps.\nAvoids sport."),
        );
    }

    public function testRawHtmlAndScriptLinksAreNeutralised(): void
    {
        $html = $this->renderer()->buildHtml('<b>x</b> [y](javascript:alert(1))');

        self::assertSame('<p>&lt;b&gt;x&lt;/b&gt; <a rel="noopener noreferrer" target="_blank">y</a></p>', $html);
    }

    public function testNoProfileHasNoHtml(): void
    {
        self::assertNull($this->renderer()->buildHtml(null));
    }

    private function renderer(): ProfileHtmlRenderer
    {
        /** @var ProfileHtmlRenderer $renderer */
        $renderer = self::getContainer()->get(ProfileHtmlRenderer::class);

        return $renderer;
    }
}
