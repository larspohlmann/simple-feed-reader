<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Service\Library\Label\RuleActionHandler\LabelActionHandler;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/** Every number of GET /api/labels against the rows of the folder it opens, over one library that has every case. */
final class LabelFolderCountsTest extends ApiTestCase
{
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private User $user;
    private Feed $feed;
    private Label $work;
    private Label $later;
    private Rule $rule;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = $this->entityManager();
        $this->user = $this->factory()->create('label-folders@example.com');
        $this->feed = $this->persistFeed('https://label-folders.example/feed.xml');
        $this->subscribe($this->user, $this->feed);
        $this->work = $this->labelNamed($this->user, 'Work');
        $this->later = $this->labelNamed($this->user, 'Later');
        $this->rule = $this->persistLabelingRule($this->work);
    }

    public function testEachCountIsTheNumberOfRowsItsFolderLists(): void
    {
        $this->labelCopies();
        $this->labelMutedPosts();
        $this->labelPostsNoFolderLists();
        $both = $this->persistEntry($this->feed, 'Both labels');
        $this->labelByRule($both);
        $this->attachLabel($this->later, $both);

        $tallies = $this->fetch('/api/labels');

        self::assertIsArray($tallies['labels']);
        $articleCounts = array_column($tallies['labels'], 'articleCount', 'id');
        self::assertSame(7, $articleCounts[$this->work->requireId()]);
        self::assertSame(2, $articleCounts[$this->later->requireId()]);
        self::assertSame(7, $tallies['labeledCount']);
        foreach ($articleCounts as $labelId => $articleCount) {
            self::assertSame(\count($this->listFolder('&label=' . $labelId)), $articleCount);
        }
        self::assertSame(\count($this->listFolder('')), $tallies['labeledCount']);
        self::assertSame([$this->rule->requireId() => 5], $this->countByRule());
    }

    public function testEachUnreadCountIsTheNumberOfRowsItsUnreadFolderLists(): void
    {
        $this->labelMutedPosts();
        $this->labelPostsNoFolderLists();
        $this->labelCopiesWithOneRead();
        $this->labelReadPosts();
        $both = $this->persistEntry($this->feed, 'Both labels');
        $this->labelByRule($both);
        $this->attachLabel($this->later, $both);
        $this->attachLabel($this->later, $this->persistEntry($this->feed, 'Only for later'));

        $tallies = $this->fetch('/api/labels');

        self::assertIsArray($tallies['labels']);
        $unreadCounts = array_column($tallies['labels'], 'unreadCount', 'id');
        self::assertSame(6, $unreadCounts[$this->work->requireId()]);
        self::assertSame(2, $unreadCounts[$this->later->requireId()]);
        self::assertSame(7, $tallies['unreadLabeledCount']);
        foreach ($unreadCounts as $labelId => $unreadCount) {
            self::assertSame(\count($this->listFolder('&unread=1&label=' . $labelId)), $unreadCount);
        }
        self::assertSame(\count($this->listFolder('&unread=1')), $tallies['unreadLabeledCount']);
        foreach (array_column($tallies['labels'], 'articleCount', 'id') as $labelId => $articleCount) {
            self::assertSame(\count($this->listFolder('&label=' . $labelId)), $articleCount);
        }
        self::assertSame(\count($this->listFolder('')), $tallies['labeledCount']);
    }

    /** Two unread articles for Work: a copy whose lower twin was read with its feed, and one whose twin Later holds. */
    private function labelCopiesWithOneRead(): void
    {
        [$readWithItsFeed, $unreadCopy] = $this->persistAddressCopies($this->user);
        $this->markFeedRead($readWithItsFeed->getFeed());
        $this->labelByRule($readWithItsFeed, $unreadCopy);

        $itemCopies = $this->persistItemCopies($this->user);
        $this->labelByRule(...$itemCopies);
        $this->persistState($itemCopies[0], true);
        $this->persistState($itemCopies[1], true);

        [$readPost, $unreadCrossPost] = $this->persistCrossPosts($this->user);
        $this->labelByRule($readPost, $unreadCrossPost);
        $this->persistState($readPost, true);

        $url = 'https://article.example/two-folders';
        $readForLater = $this->persistInNewFeed($this->user, 'https://copies.example/later.xml', $url);
        $unreadForWork = $this->persistInNewFeed($this->user, 'https://copies.example/work.xml', $url);
        $this->attachLabel($this->later, $readForLater);
        $this->persistState($readForLater, true);
        $this->labelByRule($unreadForWork);
    }

    /** One unread article for Work: the one marked unread again after its feed was marked read. */
    private function labelReadPosts(): void
    {
        $feed = $this->persistFeed('https://label-folders.example/marked-read.xml');
        $this->subscribe($this->user, $feed);
        $this->markFeedRead($feed);
        $markedUnread = $this->persistEntry($feed, 'Marked unread again');
        $this->persistState($markedUnread, false);
        $read = $this->persistEntry($this->feed, 'Read');
        $this->persistState($read, true);
        $this->labelByRule($markedUnread, $read, $this->persistEntry($feed, 'Read with its feed'));
    }

    private function markFeedRead(Feed $feed): void
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $this->user, 'feed' => $feed]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-12-21 00:00:00'));
        $this->entityManager->flush();
    }

    private function persistState(Entry $entry, bool $isHidden): void
    {
        $state = new EntryState($this->user, $entry);
        if ($isHidden) {
            $state->hide(new \DateTimeImmutable('2026-12-20 12:00:00'));
        }
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    /** Four articles for Work, all four with a copy a rule labelled; one of them for Later too. */
    private function labelCopies(): void
    {
        [$first, $second] = $this->persistItemCopies($this->user);
        $this->labelByRule($first, $second);

        [$byHand, $byRule] = $this->persistAddressCopies($this->user);
        $this->attachLabel($this->work, $byHand);
        $this->labelByRule($byRule);

        [$post, $crossPost] = $this->persistCrossPosts($this->user);
        $this->labelByRule($post, $crossPost);

        $url = 'https://article.example/two-folders';
        $lower = $this->persistInNewFeed($this->user, 'https://copies.example/later.xml', $url);
        $higher = $this->persistInNewFeed($this->user, 'https://copies.example/work.xml', $url);
        $this->attachLabel($this->later, $lower);
        $this->labelByRule($higher);
    }

    /** One article for Work: the one labelled by hand. */
    private function labelMutedPosts(): void
    {
        $muteRule = $this->persistRule($this->user, RuleConditionKind::Words, 'muted');
        $byRule = $this->persistEntry($this->feed, 'Muted, by rule');
        $byHand = $this->persistEntry($this->feed, 'Muted, by hand');
        $this->muteEntry($this->user, $byRule, $muteRule);
        $this->muteEntry($this->user, $byHand, $muteRule);
        $this->labelByRule($byRule);
        $this->attachLabel($this->work, $byHand);
    }

    /** One article for Work: the thread's root. */
    private function labelPostsNoFolderLists(): void
    {
        $root = $this->persistEntry($this->feed, 'Root');
        $followUp = $this->persistEntry($this->feed, 'Follow-up');
        $followUp->setParent($root);
        $this->attachLabel($this->work, $root);
        $this->labelByRule($followUp);

        $unfollowed = $this->persistFeed('https://label-folders.example/unfollowed.xml');
        $this->labelByRule($this->persistEntry($unfollowed, 'Not followed any more'));

        $stranger = $this->factory()->create('label-folders-stranger@example.com');
        $theirs = $this->labelNamed($stranger, 'Theirs');
        $this->attachLabel($theirs, $this->persistEntry($this->feed, 'Theirs'));
        $this->attachLabel($theirs, $root);
    }

    private function labelByRule(Entry ...$entries): void
    {
        foreach ($entries as $entry) {
            $this->attachLabelByRule($this->work, $entry, $this->rule);
        }
    }

    /** @return array<int, int> */
    private function countByRule(): array
    {
        $handler = self::getContainer()->get(LabelActionHandler::class);
        self::assertInstanceOf(LabelActionHandler::class, $handler);

        return $handler->countByRule($this->user->requireId());
    }

    /** @return list<mixed> the rows of every page */
    private function listFolder(string $parameters): array
    {
        $rows = [];
        $cursor = '';
        do {
            $page = $this->fetch('/api/entries?view=labeled&limit=2' . $parameters . $cursor);
            self::assertIsArray($page['entries']);
            array_push($rows, ...array_values($page['entries']));
            $cursor = \is_string($page['nextCursor']) ? '&cursor=' . rawurlencode($page['nextCursor']) : '';
        } while ('' !== $cursor);

        return $rows;
    }

    /** @return array<string, mixed> */
    private function fetch(string $path): array
    {
        $this->client->request('GET', $path, server: $this->bearerFor($this->user));
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        return $this->payload($this->client);
    }
}
