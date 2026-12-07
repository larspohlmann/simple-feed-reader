<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache\Support;

use App\Service\Library\ListCache\Model\ReadStateModel;
use App\Service\Library\ListCache\Support\ListPagePatch;
use PHPUnit\Framework\TestCase;

final class ListPagePatchTest extends TestCase
{
    public function testSetsFlagsOnRowsAndNestedCopies(): void
    {
        $page = $this->encodePage([
            $this->row(1, duplicates: [$this->row(9)]),
            $this->row(2),
        ]);

        $patched = ListPagePatch::withReadStates($page, [
            2 => new ReadStateModel(true, null),
            9 => new ReadStateModel(true, null),
        ], false);

        self::assertNotNull($patched);
        $decoded = $this->decode($patched);
        self::assertTrue($decoded['entries'][1]['isHidden']);
        self::assertTrue($decoded['entries'][0]['duplicates'][0]['isHidden']);
        self::assertFalse($decoded['entries'][0]['isHidden']);
        self::assertFalse($decoded['entries'][1]['isViewed']);
        self::assertFalse($decoded['entries'][0]['duplicates'][0]['isViewed']);
    }

    public function testSetsTheViewedFlagAndLeavesHiddenAlone(): void
    {
        $page = $this->encodePage([$this->row(1, foldedShares: [$this->row(4)])]);

        $patched = ListPagePatch::withReadStates($page, [4 => new ReadStateModel(null, true)], false);

        self::assertNotNull($patched);
        $share = $this->decode($patched)['entries'][0]['foldedShares'][0];
        self::assertTrue($share['isViewed']);
        self::assertFalse($share['isHidden']);
    }

    public function testUnreadViewDropsRowsThatBecameHidden(): void
    {
        $page = $this->encodePage([$this->row(1), $this->row(2), $this->row(3)], 'cursor-token');

        $patched = ListPagePatch::withReadStates($page, [2 => new ReadStateModel(true, null)], true);

        self::assertNotNull($patched);
        $decoded = $this->decode($patched);
        self::assertSame([1, 3], array_column($decoded['entries'], 'id'));
        self::assertStringStartsWith('{"entries":[{', $patched);
        self::assertSame('cursor-token', $decoded['nextCursor']);
    }

    public function testUnreadViewKeepsRowsWithoutAHiddenFlag(): void
    {
        $page = '{"entries":[{"id":1,"isViewed":false},{"id":2,"isHidden":false,"isViewed":false}],"nextCursor":null}';

        $patched = ListPagePatch::withReadStates($page, [2 => new ReadStateModel(null, true)], true);

        self::assertNotNull($patched);
        self::assertSame([1, 2], array_column($this->decode($patched)['entries'], 'id'));
    }

    public function testPatchesAPageWhereOnlyADuplicateChanges(): void
    {
        $page = $this->encodePage([$this->row(1, duplicates: [$this->row(9)])]);

        $patched = ListPagePatch::withReadStates($page, [9 => new ReadStateModel(true, null)], false);

        self::assertNotNull($patched);
        self::assertTrue($this->decode($patched)['entries'][0]['duplicates'][0]['isHidden']);
    }

    public function testUnreadViewEvictsOnMarkUnread(): void
    {
        $page = $this->encodePage([$this->row(1)]);

        self::assertNull(ListPagePatch::withReadStates($page, [77 => new ReadStateModel(false, null)], true));
    }

    public function testAnAllViewKeepsRowsThatBecameHiddenAndAcceptsMarkUnread(): void
    {
        $page = $this->encodePage([$this->row(1, hidden: true)]);

        $patched = ListPagePatch::withReadStates($page, [1 => new ReadStateModel(false, null)], false);

        self::assertNotNull($patched);
        self::assertFalse($this->decode($patched)['entries'][0]['isHidden']);
    }

    public function testLeavesEmptyObjectsAsObjects(): void
    {
        $page = '{"entries":[{"id":1,"isHidden":false,"isViewed":false,"duplicates":[],"foldedShares":[],'
            . '"community":{},"poster":{"extra":{}}}],"nextCursor":null}';

        $patched = ListPagePatch::withReadStates($page, [1 => new ReadStateModel(true, null)], false);

        self::assertNotNull($patched);
        self::assertStringContainsString('"community":{}', $patched);
        self::assertStringContainsString('"extra":{}', $patched);
        self::assertStringContainsString('"duplicates":[]', $patched);
    }

    public function testUntouchedPageComesBackUnchanged(): void
    {
        $page = $this->encodePage([$this->row(1)]);

        self::assertSame($page, ListPagePatch::withReadStates($page, [500 => new ReadStateModel(true, true)], false));
        self::assertSame($page, ListPagePatch::withReadStates($page, [500 => new ReadStateModel(true, true)], true));
    }

    public function testAPageWhoseRowsAlreadyMatchComesBackInItsOwnEncoding(): void
    {
        $page = '{"entries": [{"id": 1, "isHidden": true, "isViewed": true, "title": "<b>",'
            . ' "duplicates": [{"id": 2, "isHidden": true, "isViewed": true}], "foldedShares": []}],'
            . ' "nextCursor": null}';

        self::assertSame($page, ListPagePatch::withReadStates($page, [1 => new ReadStateModel(true, true)], false));
        self::assertSame($page, ListPagePatch::withReadStates($page, [2 => new ReadStateModel(true, true)], true));
        self::assertSame($page, ListPagePatch::withReadStates($page, [7 => new ReadStateModel(true, true)], true));
    }

    public function testEncodesWithJsonResponsesDefaultFlags(): void
    {
        $page = '{"entries":[{"id":1,"isHidden":false,"isViewed":false,'
            . '"title":"<a href=\"https://example.test/\">&\'","duplicates":[],'
            . '"foldedShares":[]}],"nextCursor":null}';

        $patched = ListPagePatch::withReadStates($page, [1 => new ReadStateModel(true, null)], false);

        self::assertNotNull($patched);
        self::assertStringContainsString(
            '\\u003Ca href=\\u0022https:\\/\\/example.test\\/\\u0022\\u003E\\u0026\\u0027',
            $patched,
        );
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function encodePage(array $entries, ?string $nextCursor = null): string
    {
        return json_encode(['entries' => $entries, 'nextCursor' => $nextCursor], JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $duplicates
     * @param list<array<string, mixed>> $foldedShares
     *
     * @return array<string, mixed>
     */
    private function row(int $id, bool $hidden = false, array $duplicates = [], array $foldedShares = []): array
    {
        return [
            'id' => $id,
            'isHidden' => $hidden,
            'isViewed' => $hidden,
            'duplicates' => $duplicates,
            'foldedShares' => $foldedShares,
        ];
    }

    /**
     * @return array{
     *     entries: list<array{
     *         id: int,
     *         isHidden: bool,
     *         isViewed: bool,
     *         duplicates: list<array{isHidden: bool, isViewed: bool}>,
     *         foldedShares: list<array{isHidden: bool, isViewed: bool}>
     *     }>,
     *     nextCursor: string|null
     * }
     */
    private function decode(string $json): array
    {
        /** @var array{entries: list<array{    id: int,    isHidden: bool,    isViewed: bool,    duplicates: list<array{isHidden: bool, isViewed: bool}>,    foldedShares: list<array{isHidden: bool, isViewed: bool}>}>,nextCursor: string|null} $page */
        $page = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $page;
    }
}
