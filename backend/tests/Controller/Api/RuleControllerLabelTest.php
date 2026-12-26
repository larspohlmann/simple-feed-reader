<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Service\Library\Rule\RuleEditor;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\RecordsQueries;
use App\Tests\Support\RequestsRules;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class RuleControllerLabelTest extends ApiTestCase
{
    use MutesEntries;
    use NamesLabels;
    use RecordsQueries;
    use RequestsRules;

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private User $user;

    /** @var array<string, string> */
    private array $headers;

    private Feed $feed;

    private int $subscriptionId;

    private Entry $election;

    private Label $label;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = $this->entityManager();
        $this->user = $this->factory()->create('label-rules@example.com');
        $this->headers = $this->jsonBearerFor($this->user);
        $this->feed = $this->persistFeed('https://label-rules.example/feed.xml');
        $this->subscriptionId = $this->subscribe($this->user, $this->feed)->requireId();
        $this->election = $this->persistEntry($this->feed, 'Election night');
        $this->persistEntry($this->feed, 'Football night');
        $this->label = $this->labelNamed($this->user, 'Politics');
    }

    public function testALabelRuleIsCreatedListedAndDeleted(): void
    {
        $created = $this->send($this->client, 'POST', self::RULES, $this->headers, $this->buildLabelBody());

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        $ruleId = $created['rule']['id'];
        self::assertIsInt($ruleId);
        self::assertSame([
            'id' => $ruleId,
            'kind' => 'words',
            'term' => 'election',
            'allFeeds' => false,
            'subscriptionIds' => [$this->subscriptionId],
            'action' => ['type' => 'label', 'labelId' => $this->label->requireId()],
            'matchCount' => 1,
            'matching' => false,
            'includeInDigest' => false,
        ], $created['rule']);
        self::assertSame([[$this->election->requireId(), $ruleId]], $this->findLabelRows($this->label));
        self::assertSame(['rules' => [$created['rule']]], $this->listRules());

        $this->send($this->client, 'DELETE', self::buildRuleUri($ruleId), $this->headers);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame([], $this->findLabelRows($this->label));
        self::assertSame(['rules' => []], $this->listRules());
    }

    public function testANewRuleGoesIntoTheDigestWhenAsked(): void
    {
        $body = $this->buildLabelBody() + ['includeInDigest' => true];

        $created = $this->send($this->client, 'POST', self::RULES, $this->headers, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['rule']);
        self::assertTrue($created['rule']['includeInDigest']);
        self::assertSame(['rules' => [$created['rule']]], $this->listRules());
    }

    public function testAChangeOfTheSwitchAloneMatchesNothingAgain(): void
    {
        $created = $this->send($this->client, 'POST', self::RULES, $this->headers, $this->buildLabelBody());
        self::assertIsArray($created['rule']);
        $ruleId = $created['rule']['id'];
        self::assertIsInt($ruleId);
        $bounds = $this->readBackfillBounds($ruleId);
        $labelRows = $this->findLabelRows($this->label);
        $feed = $this->entityManager->find(Feed::class, $this->feed->requireId());
        self::assertInstanceOf(Feed::class, $feed);
        $this->persistEntry($feed, 'Election recount');

        foreach ([true, false] as $includeInDigest) {
            $body = $this->buildLabelBody() + ['includeInDigest' => $includeInDigest];
            $changed = $this->send($this->client, 'PUT', self::buildRuleUri($ruleId), $this->headers, $body);

            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertIsArray($changed['rule']);
            self::assertSame($includeInDigest, $changed['rule']['includeInDigest']);
            self::assertSame(1, $changed['rule']['matchCount']);
            self::assertSame($bounds, $this->readBackfillBounds($ruleId));
            self::assertSame($labelRows, $this->findLabelRows($this->label));
        }
    }

    public function testADeletedRuleLeavesItsLabelsWhenAsked(): void
    {
        $rule = $this->persistLabelingRule($this->label, 'election');
        $this->attachLabelByRule($this->label, $this->election, $rule);

        $this->deleteKeepingLabels($rule);

        self::assertSame([[$this->election->requireId(), null]], $this->findLabelRows($this->label));
        self::assertSame(['rules' => []], $this->listRules());
    }

    public function testAnUnreadableKeepLabelsFlagRemovesNothing(): void
    {
        $rule = $this->persistLabelingRule($this->label, 'election');

        $uri = self::buildRuleUri($rule->requireId()) . '?keepLabels=abc';
        $this->send($this->client, 'DELETE', $uri, $this->headers);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame(['election'], $this->listTerms());
    }

    public function testAMutedPostWhoseLabelIsKeptShowsAgain(): void
    {
        $muting = $this->persistRule($this->user, RuleConditionKind::Words, 'election');
        $this->muteEntry($this->user, $this->election, $muting);
        $labelling = $this->persistLabelingRule($this->label, 'election');
        $this->attachLabelByRule($this->label, $this->election, $labelling);
        self::assertNotContains($this->election->requireId(), $this->listEntryIds());

        $this->deleteKeepingLabels($labelling);

        self::assertContains($this->election->requireId(), $this->listEntryIds());
    }

    public function testAMuteBecomesALabelRuleAndAMuteAgain(): void
    {
        $rule = $this->persistRestrictedRule($this->user, RuleConditionKind::Words, 'election', $this->feed);
        $this->muteEntry($this->user, $this->election, $rule);
        $ruleId = $rule->requireId();
        $labelBody = $this->buildLabelBody();
        $muteBody = ['action' => ['type' => 'mute']] + $labelBody;

        $labelling = $this->changeRule($this->client, $this->user, $rule, $labelBody);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($labelling['rule']);
        self::assertSame(
            ['type' => 'label', 'labelId' => $this->label->requireId()],
            $labelling['rule']['action'],
        );
        self::assertSame(1, $labelling['rule']['matchCount']);
        self::assertSame([], $this->findMutedRows());
        self::assertSame([[$this->election->requireId(), $ruleId]], $this->findLabelRows($this->label));

        $muting = $this->changeRule($this->client, $this->user, $rule, $muteBody);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertIsArray($muting['rule']);
        self::assertSame(['type' => 'mute'], $muting['rule']['action']);
        self::assertSame(1, $muting['rule']['matchCount']);
        self::assertSame([], $this->findLabelRows($this->label));
        self::assertSame(
            [[$this->user->requireId(), $this->election->requireId(), $ruleId]],
            $this->findMutedRows(),
        );
    }

    public function testTheListCountsWhatEachRuleDoes(): void
    {
        $muting = $this->persistRule($this->user, RuleConditionKind::Words, 'football');
        $this->muteEntry($this->user, $this->persistEntry($this->feed, 'Football again'), $muting);
        $labelling = $this->persistLabelingRule($this->label);
        foreach ([$this->election, $this->persistEntry($this->feed, 'Second round')] as $entry) {
            $this->attachLabelByRule($this->label, $entry, $labelling);
        }

        $listed = $this->listRules();

        self::assertIsArray($listed['rules']);
        self::assertSame(
            [$muting->requireId() => 1, $labelling->requireId() => 2],
            array_column($listed['rules'], 'matchCount', 'id'),
        );
    }

    public function testMoreLabelRulesTakeNoMoreQueries(): void
    {
        $this->persistLabelingRule($this->label);
        $busyUser = $this->factory()->create('many-label-rules@example.com');
        foreach (['Sport', 'Science', 'Music'] as $name) {
            $this->persistLabelingRule($this->labelNamed($busyUser, $name));
        }
        $busyHeaders = $this->jsonBearerFor($busyUser);
        $this->client->disableReboot();
        $this->entityManager->clear();

        $queriesForOne = $this->countListQueries($this->headers, 1);

        self::assertGreaterThan(0, $queriesForOne);
        self::assertSame($queriesForOne, $this->countListQueries($busyHeaders, 3));
    }

    /** @param array<string, mixed> $action */
    #[DataProvider('contradictoryActions')]
    public function testAnActionThatDoesNotFitItsLabelIsInvalid(array $action, string $field): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'football');
        $body = ['action' => $action] + self::buildBody('words', 'election');

        foreach (['POST' => self::RULES, 'PUT' => self::buildRuleUri($rule->requireId())] as $method => $uri) {
            $problem = $this->send($this->client, $method, $uri, $this->headers, $body);

            $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertSame('validation_error', $problem['type']);
            self::assertIsArray($problem['errors']);
            self::assertSame([$field], array_keys($problem['errors']));
        }
        self::assertSame(['football'], $this->listTerms());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function contradictoryActions(): iterable
    {
        yield 'mute with a label' => [['type' => 'mute', 'labelId' => 1], 'action.labelId'];
        yield 'label without one' => [['type' => 'label'], 'action.labelId'];
        yield 'label with null' => [['type' => 'label', 'labelId' => null], 'action.labelId'];
        yield 'label with zero' => [['type' => 'label', 'labelId' => 0], 'action.labelId'];
        yield 'label with a string' => [['type' => 'label', 'labelId' => '1'], 'action.labelId'];
        yield 'unknown type' => [['type' => 'archive'], 'action.type'];
        yield 'no type' => [['labelId' => 1], 'action.type'];
    }

    public function testAnotherUsersLabelIsUnknown(): void
    {
        $foreign = $this->labelNamed($this->factory()->create('label-owner@example.com'), 'Private');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'football');
        $gone = $foreign->requireId() + 1000;

        foreach ([$foreign->requireId(), $gone] as $labelId) {
            foreach (['POST' => self::RULES, 'PUT' => self::buildRuleUri($rule->requireId())] as $method => $uri) {
                $problem = $this->send(
                    $this->client,
                    $method,
                    $uri,
                    $this->headers,
                    ['action' => ['type' => 'label', 'labelId' => $labelId]] + $this->buildLabelBody(),
                );

                $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
                self::assertSame('rule_unknown_label', $problem['type']);
            }
        }
        self::assertSame(['football'], $this->listTerms());
    }

    public function testOneConditionTakesAMuteAndEachLabelOnce(): void
    {
        $otherLabel = $this->labelNamed($this->user, 'Votes')->requireId();
        $actions = [
            ['type' => 'mute'],
            ['type' => 'label', 'labelId' => $this->label->requireId()],
            ['type' => 'label', 'labelId' => $otherLabel],
        ];
        foreach ($actions as $action) {
            $body = self::buildBody('words', 'election', ['action' => $action]);
            $this->send($this->client, 'POST', self::RULES, $this->headers, $body);
            self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        }

        foreach ($actions as $action) {
            $body = self::buildBody('words', 'Election', ['action' => $action]);
            $problem = $this->send($this->client, 'POST', self::RULES, $this->headers, $body);

            $this->assertRejected($this->client, Response::HTTP_CONFLICT);
            self::assertSame('rule_taken', $problem['type']);
        }
    }

    public function testLabelRulesCountTowardsTheLimit(): void
    {
        for ($index = 0; $index < RuleEditor::RULES_PER_USER; ++$index) {
            $this->persistLabelingRule($this->label, 'term' . $index);
        }

        $problem = $this->send($this->client, 'POST', self::RULES, $this->headers, self::buildBody('words', 'mute'));

        $this->assertRejected($this->client, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('rule_limit_reached', $problem['type']);
    }

    /** @return array<string, mixed> */
    private function buildLabelBody(): array
    {
        return self::buildBody('words', 'election', [
            'allFeeds' => false,
            'subscriptionIds' => [$this->subscriptionId],
            'action' => ['type' => 'label', 'labelId' => $this->label->requireId()],
        ]);
    }

    /** @return array{int, int} matched_up_to_entry_id and backfill_ceiling_entry_id */
    private function readBackfillBounds(int $ruleId): array
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $rule = $entityManager->find(Rule::class, $ruleId);
        self::assertInstanceOf(Rule::class, $rule);

        return [$rule->getMatchedUpToEntryId(), $rule->getBackfillCeilingEntryId()];
    }

    private function deleteKeepingLabels(Rule $rule): void
    {
        $uri = self::buildRuleUri($rule->requireId()) . '?keepLabels=1';
        $this->send($this->client, 'DELETE', $uri, $this->headers);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    /** @return list<mixed> */
    private function listEntryIds(): array
    {
        $entries = $this->send($this->client, 'GET', '/api/entries?view=all', $this->headers)['entries'];
        self::assertIsArray($entries);

        return array_column($entries, 'id');
    }

    /** @return array<mixed> */
    private function listRules(): array
    {
        $listed = $this->send($this->client, 'GET', self::RULES, $this->headers);
        self::assertResponseIsSuccessful();

        return $listed;
    }

    /** @return list<mixed> */
    private function listTerms(): array
    {
        $rules = $this->listRules()['rules'];
        self::assertIsArray($rules);

        return array_column($rules, 'term');
    }

    /** @param array<string, string> $headers */
    private function countListQueries(array $headers, int $ruleCount): int
    {
        $this->startRecordingQueries();
        $listed = $this->send($this->client, 'GET', self::RULES, $headers);
        self::assertIsArray($listed['rules']);
        self::assertCount($ruleCount, $listed['rules']);

        return \count($this->recordedQueries());
    }
}
