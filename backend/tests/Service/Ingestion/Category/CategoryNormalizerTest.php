<?php

declare(strict_types=1);

namespace App\Tests\Service\Ingestion\Category;

use App\Service\Ingestion\Category\CategoryNormalizer;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use PHPUnit\Framework\TestCase;

final class CategoryNormalizerTest extends TestCase
{
    private CategoryNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new CategoryNormalizer();
    }

    public function testTrimsAndDropsEmpty(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel('  Politics  '),
            new ParsedCategoryModel('   '),
            new ParsedCategoryModel(''),
        ]);

        self::assertCount(1, $out);
        self::assertSame('Politics', $out[0]->displayLabel);
        self::assertSame('politics', $out[0]->canonicalKey);
        self::assertSame('', $out[0]->scheme);
    }

    public function testCanonicalKeyLowercasesAndCollapsesWhitespace(): void
    {
        $out = $this->normalizer->normalize([new ParsedCategoryModel("Middle   East\tNews")]);

        self::assertSame('middle east news', $out[0]->canonicalKey);
        self::assertSame("Middle   East\tNews", $out[0]->displayLabel);
    }

    public function testDeduplicatesCaseInsensitivelyKeepingFirstLabel(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel('Politics'),
            new ParsedCategoryModel('POLITICS'),
        ]);

        self::assertCount(1, $out);
        self::assertSame('Politics', $out[0]->displayLabel);
    }

    public function testSameLabelDifferentSchemeStaySeparate(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel('Politics', 'https://a.test'),
            new ParsedCategoryModel('Politics', 'https://b.test'),
        ]);

        self::assertCount(2, $out);
    }

    public function testCapsCountAtThirty(): void
    {
        $raw = [];
        for ($index = 0; $index < 40; $index++) {
            $raw[] = new ParsedCategoryModel('cat' . $index);
        }

        self::assertCount(30, $this->normalizer->normalize($raw));
    }

    public function testTruncatesLongValues(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel(str_repeat('a', 200), str_repeat('s', 400)),
        ]);

        self::assertSame(128, mb_strlen($out[0]->displayLabel));
        self::assertSame(128, mb_strlen($out[0]->canonicalKey));
        self::assertSame(255, mb_strlen($out[0]->scheme));
    }

    public function testInvalidCategoryInTheMiddleDoesNotStopProcessingLaterOnes(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel('Politics'),
            new ParsedCategoryModel('   '),
            new ParsedCategoryModel('World'),
        ]);

        self::assertCount(2, $out);
        self::assertSame('Politics', $out[0]->displayLabel);
        self::assertSame('World', $out[1]->displayLabel);
    }

    public function testInvalidUtf8LabelNormalizesToEmptyCanonicalKeyWithoutThrowing(): void
    {
        $out = $this->normalizer->normalize([new ParsedCategoryModel("abc\x80\x81def")]);

        self::assertCount(1, $out);
        self::assertSame('', $out[0]->canonicalKey);
    }

    public function testCanonicalKeyLowercasesMultibyteCharacters(): void
    {
        $out = $this->normalizer->normalize([new ParsedCategoryModel('MÜNCHEN')]);

        self::assertSame('münchen', $out[0]->canonicalKey);
    }

    public function testTruncatesMultibyteLabelsByCharacterCountNotBytes(): void
    {
        $label = str_repeat('ü', 200);

        $out = $this->normalizer->normalize([new ParsedCategoryModel($label)]);

        self::assertSame(str_repeat('ü', 128), $out[0]->displayLabel);
        self::assertSame(str_repeat('ü', 128), $out[0]->canonicalKey);
    }

    public function testSchemeIsTrimmedAndTruncatedByCharacterCount(): void
    {
        $scheme = '  X' . str_repeat('ü', 300) . '  ';

        $out = $this->normalizer->normalize([new ParsedCategoryModel('Politics', $scheme)]);

        self::assertSame('X' . str_repeat('ü', 254), $out[0]->scheme);
    }

    public function testNoBreakSpacesAroundALabelAreTrimmed(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel("\u{a0}Katholische Kirche\u{a0}"),
            new ParsedCategoryModel("\u{a0}"),
        ]);

        self::assertCount(1, $out);
        self::assertSame('Katholische Kirche', $out[0]->displayLabel);
        self::assertSame('katholische kirche', $out[0]->canonicalKey);
    }

    public function testNoBreakSpacesAroundASchemeAreTrimmed(): void
    {
        $out = $this->normalizer->normalize([new ParsedCategoryModel('Politics', "\u{a0}https://a.test\u{a0}")]);

        self::assertSame('https://a.test', $out[0]->scheme);
    }

    public function testTruncationLeavesNoTrailingSpace(): void
    {
        $out = $this->normalizer->normalize([
            new ParsedCategoryModel(str_repeat('a', 127) . ' tail', str_repeat('s', 254) . ' tail'),
        ]);

        self::assertSame(str_repeat('a', 127), $out[0]->displayLabel);
        self::assertSame(str_repeat('a', 127), $out[0]->canonicalKey);
        self::assertSame(str_repeat('s', 254), $out[0]->scheme);
    }
}
