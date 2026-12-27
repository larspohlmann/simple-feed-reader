<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\RuleEditor;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\RequestsRules;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class RuleControllerTest extends ApiTestCase
{
    use MutesEntries;
    use NamesLabels;
    use RequestsRules;

    private EntityManagerInterface $entityManager;

    #[DataProvider('routes')]
    public function testAnonymousIsRejected(string $method, string $uri): void
    {
        $client = self::createClient();
        $client->request($method, $uri);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        yield 'list' => ['GET', self::RULES];
        yield 'create' => ['POST', self::RULES];
        yield 'change' => ['PUT', self::buildRuleUri(1)];
        yield 'delete' => ['DELETE', self::buildRuleUri(1)];
        yield 'digest' => ['PATCH', self::buildRuleUri(1)];
    }

    public function testCreateListAndDelete(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-crud@example.com');
        $headers = $this->jsonBearerFor($user);
        $this->persistEntry($this->persistFeed('https://muted-crud.example/feed.xml'), 'Anything');

        $created = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', ' (g+) '));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertSame('(g+)', $created['rule']['term']);
        self::assertSame('words', $created['rule']['kind']);
        self::assertSame(0, $created['rule']['matchCount']);
        self::assertFalse($created['rule']['matching']);
        self::assertNull($created['rule']['progress']);
        $id = $created['rule']['id'];
        self::assertIsInt($id);

        $listed = $this->send($client, 'GET', self::RULES, $headers);
        self::assertResponseIsSuccessful();
        self::assertSame(['rules' => [$created['rule']]], $listed);

        $this->send($client, 'DELETE', self::buildRuleUri($id), $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        self::assertSame(['rules' => []], $this->send($client, 'GET', self::RULES, $headers));
    }

    public function testListIsOldestFirst(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-order@example.com'));
        foreach (['zulu', 'alpha'] as $term) {
            $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', $term));
        }

        $listed = $this->send($client, 'GET', self::RULES, $headers);

        self::assertIsArray($listed['rules']);
        self::assertSame(['zulu', 'alpha'], array_column($listed['rules'], 'term'));
    }

    public function testDuplicateIsAConflict(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-dupe@example.com'));
        $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', 'Bayern'));

        $conflict = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', 'bayern'));

        $this->assertRejected($client, Response::HTTP_CONFLICT);
        self::assertSame('rule_taken', $conflict['type']);
    }

    public function testAnAccountTermIsStoredAsTyped(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-account@example.com'));

        $created = $this->send(
            $client,
            'POST',
            self::RULES,
            $headers,
            self::buildBody('account', '@Jane@Mastodon.social'),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertSame('@Jane@Mastodon.social', $created['rule']['term']);
        $stored = $this->entityManager->getRepository(Rule::class)
            ->findOneBy(['kind' => RuleConditionKind::Account]);
        self::assertInstanceOf(Rule::class, $stored);
        self::assertSame('jane@mastodon.social', $stored->getNormalizedTerm());
    }

    public function testATitleTermIsStoredAsTypedAndNormalisedLikeWords(): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-title@example.com'));

        $created = $this->send(
            $client,
            'POST',
            self::RULES,
            $headers,
            self::buildBody('title', ' Weekly  Roundup '),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertSame('title', $created['rule']['kind']);
        self::assertSame('Weekly  Roundup', $created['rule']['term']);
        $stored = $this->entityManager->getRepository(Rule::class)
            ->findOneBy(['kind' => RuleConditionKind::Title]);
        self::assertInstanceOf(Rule::class, $stored);
        self::assertSame('weekly roundup', $stored->getNormalizedTerm());
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidRules')]
    public function testAnInvalidRuleIsUnprocessableOnCreate(array $body, string $type): void
    {
        $client = $this->bootClient();
        $headers = $this->jsonBearerFor($this->factory()->create('muted-invalid@example.com'));

        $problem = $this->send($client, 'POST', self::RULES, $headers, $body);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($type, $problem['type']);
        self::assertSame(['rules' => []], $this->send($client, 'GET', self::RULES, $headers));
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidRules')]
    public function testAnInvalidRuleIsUnprocessableOnChange(array $body, string $type): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-invalid@example.com');
        $headers = $this->jsonBearerFor($user);
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $before = $this->send($client, 'GET', self::RULES, $headers);

        $problem = $this->changeRule($client, $user, $rule, $body);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame($type, $problem['type']);
        self::assertSame($before, $this->send($client, 'GET', self::RULES, $headers));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidRules(): iterable
    {
        yield 'blank' => [self::buildBody('words', '   '), 'validation_error'];
        yield 'too long' => [self::buildBody('words', str_repeat('a', 101)), 'validation_error'];
        yield 'unknown kind' => [self::buildBody('regex', 'x+'), 'validation_error'];
        yield 'not a handle' => [self::buildBody('account', 'did:plc:x'), 'rule_not_a_handle'];
        yield 'too vague' => [self::buildBody('words', 'a*'), 'rule_too_vague'];
        yield 'control character' => [self::buildBody('words', "a\x07b"), 'invalid_rule'];
        foreach (['kind', 'term', 'allFeeds', 'action'] as $field) {
            yield $field . ' missing' => [
                array_diff_key(self::buildBody('words', 'Bayern'), [$field => true]),
                'validation_error',
            ];
        }
        yield 'allFeeds null' => [self::buildBody('words', 'Bayern', ['allFeeds' => null]), 'validation_error'];
        yield 'allFeeds a string' => [self::buildBody('words', 'Bayern', ['allFeeds' => 'false']), 'validation_error'];
        yield 'allFeeds zero' => [self::buildBody('words', 'Bayern', ['allFeeds' => 0]), 'validation_error'];
        yield 'action null' => [self::buildBody('words', 'Bayern', ['action' => null]), 'validation_error'];
        yield 'action a string' => [self::buildBody('words', 'Bayern', ['action' => 'mute']), 'validation_error'];
    }

    public function testTheRuleBeyondTheLimitIsUnprocessable(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-limit@example.com');
        $headers = $this->jsonBearerFor($user);
        for ($index = 0; $index < RuleEditor::RULES_PER_USER; ++$index) {
            $this->persistRule($user, RuleConditionKind::Words, 'term' . $index);
        }

        $problem = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', 'one more'));

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('rule_limit_reached', $problem['type']);
    }

    public function testAnotherUsersRuleIsNotFound(): void
    {
        $client = $this->bootClient();
        $owner = $this->factory()->create('muted-owner@example.com');
        $rule = $this->persistRule($owner, RuleConditionKind::Words, 'private');
        $headers = $this->jsonBearerFor($this->factory()->create('muted-thief@example.com'));

        $this->send($client, 'DELETE', self::buildRuleUri($rule->requireId()), $headers);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        self::assertNotNull($this->entityManager->getRepository(Rule::class)->find($rule->requireId()));
    }

    public function testCreateOnChosenFeeds(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-chosen@example.com');
        $subscription = $this->subscribe($user, $this->persistFeed('https://muted-chosen.example/feed.xml'));
        $headers = $this->jsonBearerFor($user);

        $created = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', 'Bayern', [
            'allFeeds' => false,
            'subscriptionIds' => [$subscription->requireId()],
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertFalse($created['rule']['allFeeds']);
        self::assertSame([$subscription->requireId()], $created['rule']['subscriptionIds']);
        self::assertSame(['rules' => [$created['rule']]], $this->send($client, 'GET', self::RULES, $headers));
    }

    public function testARestrictedRuleIsMatchedWhenItIsAdded(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-at-once@example.com');
        $feed = $this->persistFeed('https://muted-at-once.example/feed.xml');
        $subscription = $this->subscribe($user, $feed);
        $this->persistEntry($feed, '(g+) x');
        $body = self::buildBody('words', '(g+)', [
            'allFeeds' => false,
            'subscriptionIds' => [$subscription->requireId()],
        ]);

        $created = $this->send($client, 'POST', self::RULES, $this->jsonBearerFor($user), $body);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertFalse($created['rule']['matching']);
        self::assertSame(1, $created['rule']['matchCount']);
    }

    public function testARuleOnAllFeedsIsMatchedWhenItIsAdded(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('all-feeds-at-once@example.com');
        $feed = $this->persistFeed('https://all-feeds-at-once.example/feed.xml');
        $this->subscribe($user, $feed);
        $this->persistEntry($feed, '(g+) x');

        $headers = $this->jsonBearerFor($user);

        $created = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', '(g+)'));

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertFalse($created['rule']['matching']);
        self::assertSame(1, $created['rule']['matchCount']);
        self::assertNull($created['rule']['progress']);
    }

    public function testAMatchingRuleCarriesItsProgress(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('rule-progress@example.com');
        $feed = $this->persistFeed('https://rule-progress.example/feed.xml');
        $this->subscribe($user, $feed);
        $first = $this->persistEntry($feed, 'one');
        $this->persistEntry($feed, 'two');
        $this->persistEntry($feed, 'three');
        $fourth = $this->persistEntry($feed, 'four');
        $rule = $this->persistRule($user, RuleConditionKind::Words, '(g+)');
        $rule->startBackfill();
        $rule->fixBackfillCeiling($fourth->requireId());
        $rule->advanceMatchedUpTo($first->requireId());
        $this->entityManager->flush();

        $listed = $this->send($client, 'GET', self::RULES, $this->jsonBearerFor($user));

        self::assertIsArray($listed['rules']);
        self::assertIsArray($listed['rules'][0]);
        self::assertTrue($listed['rules'][0]['matching']);
        self::assertSame(0.25, $listed['rules'][0]['progress']);
    }

    public function testAnAddedFeedIsMatchedWhenItIsSaved(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-widened@example.com');
        $chosen = $this->persistFeed('https://muted-chosen-first.example/feed.xml');
        $added = $this->persistFeed('https://muted-added.example/feed.xml');
        $subscriptionIds = [
            $this->subscribe($user, $chosen)->requireId(),
            $this->subscribe($user, $added)->requireId(),
        ];
        $rule = $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $chosen);
        $this->muteEntry($user, $this->persistEntry($chosen, '(g+) here'), $rule);
        $this->persistEntry($added, '(g+) there');

        $changed = $this->changeRule($client, $user, $rule, self::buildBody('words', '(g+)', [
            'allFeeds' => false,
            'subscriptionIds' => $subscriptionIds,
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($changed['rule']);
        self::assertFalse($changed['rule']['matching']);
        self::assertSame(2, $changed['rule']['matchCount']);
    }

    public function testChangingTheFeedsAnswersWithTheRuleAndItsCount(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-change@example.com');
        $kept = $this->persistFeed('https://muted-kept.example/feed.xml');
        $dropped = $this->persistFeed('https://muted-dropped.example/feed.xml');
        $keptSubscription = $this->subscribe($user, $kept);
        $this->subscribe($user, $dropped);
        $rule = $this->persistRestrictedRule($user, RuleConditionKind::Words, 'election', $kept, $dropped);
        foreach ([$kept, $dropped] as $feed) {
            $this->muteEntry($user, $this->persistEntry($feed, 'Election night'), $rule);
        }

        $changed = $this->changeRule($client, $user, $rule, self::buildBody('words', 'election', [
            'allFeeds' => false,
            'subscriptionIds' => [$keptSubscription->requireId()],
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($changed['rule']);
        self::assertSame($rule->requireId(), $changed['rule']['id']);
        self::assertSame([$keptSubscription->requireId()], $changed['rule']['subscriptionIds']);
        self::assertSame(1, $changed['rule']['matchCount']);
    }

    public function testChangedFeedsAreAnsweredLowestIdFirst(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-sorted@example.com');
        $earlier = $this->persistFeed('https://muted-earlier.example/feed.xml');
        $later = $this->persistFeed('https://muted-later.example/feed.xml');
        $ids = [
            $this->subscribe($user, $earlier)->requireId(),
            $this->subscribe($user, $later)->requireId(),
        ];
        $rule = $this->persistRestrictedRule($user, RuleConditionKind::Words, 'election', $later);

        $changed = $this->changeRule($client, $user, $rule, self::buildBody('words', 'election', [
            'allFeeds' => false,
            'subscriptionIds' => $ids,
        ]));

        self::assertIsArray($changed['rule']);
        self::assertSame($ids, $changed['rule']['subscriptionIds']);
    }

    #[DataProvider('contradictoryChoices')]
    public function testAContradictoryChoiceIsUnprocessableOnCreate(bool $allFeeds, bool $namesAFeed): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-contradiction@example.com');
        $subscription = $this->subscribe($user, $this->persistFeed('https://muted-either.example/feed.xml'));
        $headers = $this->jsonBearerFor($user);

        $problem = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', 'Bayern', [
            'allFeeds' => $allFeeds,
            'subscriptionIds' => $namesAFeed ? [$subscription->requireId()] : [],
        ]));

        $this->assertFeedChoiceIsRejected($client, $problem);
        self::assertSame(['rules' => []], $this->send($client, 'GET', self::RULES, $headers));
    }

    #[DataProvider('contradictoryChoices')]
    public function testAContradictoryChoiceIsUnprocessableOnChange(bool $allFeeds, bool $namesAFeed): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-contradiction@example.com');
        [$rule, $subscriptionId] = $this->persistRuleOnOneFeed($user);

        $problem = $this->changeRule($client, $user, $rule, self::buildBody('words', 'election', [
            'allFeeds' => $allFeeds,
            'subscriptionIds' => $namesAFeed ? [$subscriptionId] : [],
        ]));

        $this->assertFeedChoiceIsRejected($client, $problem);
        $this->assertStillOnFeed($rule, $subscriptionId);
    }

    public function testARuleWhoseFeedsAreGoneCannotBeSavedWithoutAFeed(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-lost@example.com');
        $rule = $this->persistRestrictedRule($user, RuleConditionKind::Words, 'election');

        $problem = $this->changeRule($client, $user, $rule, self::buildBody('words', 'ballot', ['allFeeds' => false]));

        $this->assertFeedChoiceIsRejected($client, $problem);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function contradictoryChoices(): iterable
    {
        yield 'no feed chosen' => [false, false];
        yield 'all feeds and one' => [true, true];
    }

    public function testAMissingAllFeedsCannotWidenARule(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-missing@example.com');
        [$rule, $subscriptionId] = $this->persistRuleOnOneFeed($user);
        $body = self::buildBody('words', 'election');
        unset($body['allFeeds'], $body['subscriptionIds']);

        $problem = $this->changeRule($client, $user, $rule, $body);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $problem['type']);
        $this->assertStillOnFeed($rule, $subscriptionId);
    }

    /** @param 'foreign'|'unknown'|'repeated' $choice */
    #[DataProvider('feedsThatCannotBeChosen')]
    public function testFeedsThatAreNotTheUsersOwnAreUnprocessableOnChange(string $choice): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-own@example.com');
        [$rule, $subscriptionId] = $this->persistRuleOnOneFeed($user);

        $problem = $this->changeRule($client, $user, $rule, self::buildBody('words', 'election', [
            'allFeeds' => false,
            'subscriptionIds' => $this->buildRefusedChoice($choice, $subscriptionId),
        ]));

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('rule_unknown_feed', $problem['type']);
        $this->assertStillOnFeed($rule, $subscriptionId);
    }

    /** @param 'foreign'|'unknown'|'repeated' $choice */
    #[DataProvider('feedsThatCannotBeChosen')]
    public function testFeedsThatAreNotTheUsersOwnAreUnprocessableOnCreate(string $choice): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-own-new@example.com');
        $subscription = $this->subscribe($user, $this->persistFeed('https://muted-mine.example/feed.xml'));
        $headers = $this->jsonBearerFor($user);

        $problem = $this->send($client, 'POST', self::RULES, $headers, self::buildBody('words', 'Bayern', [
            'allFeeds' => false,
            'subscriptionIds' => $this->buildRefusedChoice($choice, $subscription->requireId()),
        ]));

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('rule_unknown_feed', $problem['type']);
        self::assertSame(['rules' => []], $this->send($client, 'GET', self::RULES, $headers));
    }

    /** @return iterable<string, array{string}> */
    public static function feedsThatCannotBeChosen(): iterable
    {
        yield 'foreign' => ['foreign'];
        yield 'unknown' => ['unknown'];
        yield 'repeated' => ['repeated'];
    }

    public function testAnotherUsersRuleCannotBeChanged(): void
    {
        $client = $this->bootClient();
        [$rule, $subscriptionId] = $this->persistRuleOnOneFeed($this->factory()->create('muted-mine@example.com'));
        $intruder = $this->factory()->create('muted-intruder@example.com');

        $this->changeRule($client, $intruder, $rule, self::buildBody('words', 'election'));

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        $this->assertStillOnFeed($rule, $subscriptionId);
    }

    public function testAnUnknownRuleIsNotFound(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-gone@example.com');
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $headers = $this->jsonBearerFor($user);
        $uri = self::buildRuleUri($rule->requireId());
        $this->send($client, 'DELETE', $uri, $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        foreach (['PUT' => self::buildBody('words', 'election'), 'DELETE' => null] as $method => $body) {
            $this->send($client, $method, $uri, $headers, $body);

            $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        }
        self::assertSame(['rules' => []], $this->send($client, 'GET', self::RULES, $headers));
    }

    public function testAnotherTermTakesBackTheMutesAndMatchesFromTheStart(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-new-term@example.com');
        $feed = $this->persistFeed('https://muted-new-term.example/feed.xml');
        $subscriptionId = $this->subscribe($user, $feed)->requireId();
        $rule = $this->persistRestrictedRule($user, RuleConditionKind::Words, 'election', $feed);
        $this->muteEntry($user, $this->persistEntry($feed, 'Election night'), $rule);
        $football = $this->persistEntry($feed, 'Football night');

        $changed = $this->changeRule($client, $user, $rule, self::buildBody('title', ' football* ', [
            'allFeeds' => false,
            'subscriptionIds' => [$subscriptionId],
        ]));

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame(['rule' => [
            'id' => $rule->requireId(),
            'kind' => 'title',
            'term' => 'football*',
            'allFeeds' => false,
            'subscriptionIds' => [$subscriptionId],
            'action' => ['type' => 'mute'],
            'matchCount' => 1,
            'matching' => false,
            'progress' => null,
            'includeInDigest' => false,
        ]], $changed);
        self::assertSame(
            [[$user->requireId(), $football->requireId(), $rule->requireId()]],
            $this->findMutedRows(),
        );
    }

    public function testAChangeThatChangesNothingMatchesNothingAgain(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-same@example.com');
        $feed = $this->persistFeed('https://muted-same.example/feed.xml');
        $this->subscribe($user, $feed);
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $this->muteEntry($user, $this->persistEntry($feed, 'Election night'), $rule);
        $this->persistEntry($feed, 'Election recount');
        $rows = $this->findMutedRows();

        $changed = $this->changeRule($client, $user, $rule, self::buildBody('words', 'election'));

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($changed['rule']);
        self::assertFalse($changed['rule']['matching']);
        self::assertSame(1, $changed['rule']['matchCount']);
        self::assertSame($rows, $this->findMutedRows());
    }

    public function testAChangeToATakenRuleIsAConflict(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-taken@example.com');
        $this->persistRule($user, RuleConditionKind::Words, 'election');
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'football');

        $problem = $this->changeRule($client, $user, $rule, self::buildBody('words', 'Election'));

        $this->assertRejected($client, Response::HTTP_CONFLICT);
        self::assertSame('rule_taken', $problem['type']);
    }

    public function testMatchCountCountsHiddenEntries(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('muted-count@example.com');
        $feed = $this->persistFeed('https://muted-count.example/feed.xml');
        $this->subscribe($user, $feed);
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $idle = $this->persistRule($user, RuleConditionKind::Words, 'idle');
        foreach (['One', 'Two'] as $title) {
            $this->muteEntry($user, $this->persistEntry($feed, $title), $rule);
        }

        $listed = $this->send($client, 'GET', self::RULES, $this->jsonBearerFor($user));

        self::assertIsArray($listed['rules']);
        self::assertSame(
            [$rule->requireId() => 2, $idle->requireId() => 0],
            array_column($listed['rules'], 'matchCount', 'id'),
        );
    }

    public function testARuleStartsOutsideTheDigest(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('digest-default@example.com');
        $this->persistRule($user, RuleConditionKind::Words, 'election');

        self::assertSame([false], $this->listDigestFlags($client, $this->jsonBearerFor($user)));
    }

    public function testThePatchPutsARuleIntoTheDigest(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('digest-on@example.com');
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $headers = $this->jsonBearerFor($user);

        $this->send($client, 'PATCH', self::buildRuleUri($rule->requireId()), $headers, ['includeInDigest' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([true], $this->listDigestFlags($client, $headers));
    }

    public function testThePatchAnswers404ForAnotherReadersRule(): void
    {
        $client = $this->bootClient();
        $owner = $this->factory()->create('digest-owner@example.com');
        $rule = $this->persistRule($owner, RuleConditionKind::Words, 'election');
        $headers = $this->jsonBearerFor($this->factory()->create('digest-intruder@example.com'));

        $this->send($client, 'PATCH', self::buildRuleUri($rule->requireId()), $headers, ['includeInDigest' => true]);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        self::assertSame([false], $this->listDigestFlags($client, $this->jsonBearerFor($owner)));
    }

    public function testThePatchRefusesABodyWithoutTheSwitch(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('digest-empty@example.com');
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $headers = $this->jsonBearerFor($user);

        $this->send($client, 'PATCH', self::buildRuleUri($rule->requireId()), $headers, ['unrelated' => true]);

        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testSendingTheSameValueAgainAnswers204(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('digest-again@example.com');
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $headers = $this->jsonBearerFor($user);
        $uri = self::buildRuleUri($rule->requireId());
        $this->send($client, 'PATCH', $uri, $headers, ['includeInDigest' => true]);

        $this->send($client, 'PATCH', $uri, $headers, ['includeInDigest' => true]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testEditingARuleKeepsItsPlaceInTheDigest(): void
    {
        $client = $this->bootClient();
        $user = $this->factory()->create('digest-edit@example.com');
        $rule = $this->persistRule($user, RuleConditionKind::Words, 'election');
        $labelling = ['type' => 'label', 'labelId' => $this->labelNamed($user, 'Work')->requireId()];
        $headers = $this->jsonBearerFor($user);
        $uri = self::buildRuleUri($rule->requireId());
        $this->send($client, 'PATCH', $uri, $headers, ['includeInDigest' => true]);

        foreach ([['type' => 'mute'], $labelling] as $action) {
            $this->send($client, 'PUT', $uri, $headers, self::buildBody('words', 'election', ['action' => $action]));
            self::assertResponseIsSuccessful();
        }

        self::assertSame([true], $this->listDigestFlags($client, $headers));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<mixed> includeInDigest of each listed rule
     */
    private function listDigestFlags(KernelBrowser $client, array $headers): array
    {
        $listed = $this->send($client, 'GET', self::RULES, $headers);
        self::assertIsArray($listed['rules']);

        return array_column($listed['rules'], 'includeInDigest');
    }

    /**
     * @param 'foreign'|'unknown'|'repeated' $choice
     *
     * @return list<int>
     */
    private function buildRefusedChoice(string $choice, int $ownId): array
    {
        $foreignId = $this->subscribe(
            $this->factory()->create('muted-other@example.com'),
            $this->persistFeed('https://muted-foreign.example/feed.xml'),
        )->requireId();

        return match ($choice) {
            'foreign' => [$ownId, $foreignId],
            'unknown' => [$ownId, $foreignId + 1000],
            'repeated' => [$ownId, $ownId],
        };
    }

    /** @return array{Rule, int} the rule and the one subscription it is restricted to */
    private function persistRuleOnOneFeed(User $user): array
    {
        $feed = $this->persistFeed('https://muted-one.example/feed.xml');
        $subscription = $this->subscribe($user, $feed);
        $rule = $this->persistRestrictedRule($user, RuleConditionKind::Words, 'election', $feed);

        return [$rule, $subscription->requireId()];
    }

    /** @param array<mixed> $problem */
    private function assertFeedChoiceIsRejected(KernelBrowser $client, array $problem): void
    {
        $this->assertRejected($client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $problem['type']);
        self::assertSame(
            ['subscriptionIds' => ['Name a feed when allFeeds is false, and none otherwise.']],
            $problem['errors'],
        );
    }

    private function assertStillOnFeed(Rule $rule, int $subscriptionId): void
    {
        $this->entityManager->clear();
        $stored = $this->entityManager->find(Rule::class, $rule->requireId());
        self::assertInstanceOf(Rule::class, $stored);
        self::assertFalse($stored->isForAllFeeds());
        self::assertSame(
            [$subscriptionId],
            array_map(
                static fn (Subscription $subscription): int => $subscription->requireId(),
                $stored->getSubscriptions(),
            ),
        );
    }

    private function bootClient(): KernelBrowser
    {
        $client = self::createClient();
        $this->entityManager = $this->entityManager();

        return $client;
    }
}
