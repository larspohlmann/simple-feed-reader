<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\EntryTraits;
use App\Entity\Label;
use App\Entity\Rule;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\Theme;
use App\Service\Library\Rule\Exception\InvalidRuleException;
use App\Service\Library\Rule\Exception\RuleTooVagueException;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Rule\Support\RuleText;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
use App\Service\Operations\Backup\Model\RuleLineModel;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\LineField;
use App\Service\Operations\Backup\Support\LineFieldWithDefault;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final readonly class AccountLineNormalizer implements NormalizerInterface, DenormalizerInterface
{
    private const array EXCLUDED_NETWORKS_KEYS = [
        'forYouExcludedNetworks' => InclusionSurface::ForYou,
        'allItemsExcludedNetworks' => InclusionSurface::AllItems,
        'trendingExcludedNetworks' => InclusionSurface::Trending,
        'yourStreamExcludedNetworks' => InclusionSurface::YourStream,
    ];

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof AccountLine) {
            throw new \LogicException('Only an account line is normalized here.');
        }

        return [...[
            'kind' => BackupSchema::KIND_ACCOUNT,
            'locale' => $data->locale,
            'scrapeFallbackEnabled' => $data->reading->scrapeFallbackEnabled,
            'magazineStyle' => $data->reading->magazineStyle->value,
            'sidebarStyle' => $data->reading->sidebarStyle->value,
            'theme' => $data->reading->theme->value,
            'handedness' => $data->reading->handedness->value,
            'readingWidth' => $data->reading->readingWidth->value,
            'sharingEnabled' => $data->sharingEnabled,
            'hiddenShareTargets' => $data->hiddenShareTargets,
            'rememberShares' => $data->rememberShares,
            'trendingEnabled' => $data->reading->trendingEnabled,
            'confirmMarkRead' => $data->reading->confirmMarkRead,
            'articleLinkMenu' => $data->reading->articleLinkMenu,
            'hiddenTraits' => $data->reading->hiddenTraits->toNames(),
            'feedDirectoryScope' => [
                'countries' => $data->feedDirectoryScope->countries,
                'languages' => $data->feedDirectoryScope->languages,
            ],
            'savedSearchIncludedNetworks' => SocialNetwork::toValues($data->networks->savedSearchIncludedNetworks),
        ], ...array_map(
            fn (InclusionSurface $surface): array => SocialNetwork::toValues($data->networks->excludedFrom($surface)),
            self::EXCLUDED_NETWORKS_KEYS,
        ), 'rules' => array_map(self::buildRuleFields(...), $data->rules)];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AccountLine;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws InvalidBackupException
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): AccountLine
    {
        if (!\is_array($data)) {
            throw new \LogicException('Only an array is denormalized here.');
        }
        /** @var array<string, mixed> $data */

        return new AccountLine(
            locale: LineField::string($data, 'locale'),
            reading: self::parseReading($data),
            sharingEnabled: LineFieldWithDefault::bool($data, 'sharingEnabled', true),
            hiddenShareTargets: LineFieldWithDefault::stringList($data, 'hiddenShareTargets'),
            rememberShares: LineFieldWithDefault::bool($data, 'rememberShares', true),
            feedDirectoryScope: self::parseFeedDirectoryScope(
                LineField::objectOrNull($data, 'feedDirectoryScope') ?? [],
            ),
            networks: new AccountNetworkSwitchesModel(
                self::parseNetworks($data, 'savedSearchIncludedNetworks'),
                self::parseExcludedNetworks($data),
            ),
            rules: self::parseRuleLines($data),
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = [],
    ): bool {
        return AccountLine::class === $type;
    }

    /**
     * @return array<class-string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [AccountLine::class => true];
    }

    /** @return array{kind: string, term: string, feeds?: list<string>, action: string, label?: string} */
    private static function buildRuleFields(RuleLineModel $rule): array
    {
        return [
            'kind' => $rule->condition->kind->value,
            'term' => $rule->condition->term,
            ...(null === $rule->feedUrls ? [] : ['feeds' => $rule->feedUrls]),
            'action' => $rule->action->value,
            ...(null === $rule->labelName ? [] : ['label' => $rule->labelName]),
        ];
    }

    /**
     * An unknown value restores its default.
     *
     * @param array<string, mixed> $line
     */
    private static function parseReading(array $line): ReadingSettingsLineModel
    {
        return new ReadingSettingsLineModel(
            scrapeFallbackEnabled: LineField::bool($line, 'scrapeFallbackEnabled'),
            magazineStyle: MagazineStyle::tryFrom(
                LineFieldWithDefault::string($line, 'magazineStyle', MagazineStyle::Boxed->value),
            ) ?? MagazineStyle::Boxed,
            sidebarStyle: SidebarStyle::tryFrom(
                LineFieldWithDefault::string($line, 'sidebarStyle', SidebarStyle::Boxed->value),
            ) ?? SidebarStyle::Boxed,
            theme: Theme::tryFrom(
                LineFieldWithDefault::string($line, 'theme', Theme::Graphite->value),
            ) ?? Theme::Graphite,
            handedness: Handedness::tryFrom(
                LineFieldWithDefault::string($line, 'handedness', Handedness::Right->value),
            ) ?? Handedness::Right,
            readingWidth: ReadingWidth::tryFrom(
                LineFieldWithDefault::string($line, 'readingWidth', ReadingWidth::Standard->value),
            ) ?? ReadingWidth::Standard,
            trendingEnabled: LineFieldWithDefault::bool($line, 'trendingEnabled', true),
            confirmMarkRead: LineFieldWithDefault::bool($line, 'confirmMarkRead', true),
            articleLinkMenu: LineFieldWithDefault::bool($line, 'articleLinkMenu', false),
            hiddenTraits: EntryTraits::fromNames(...LineFieldWithDefault::stringList($line, 'hiddenTraits')),
        );
    }

    /** @param array<string, mixed> $fields */
    private static function parseFeedDirectoryScope(array $fields): FeedDirectoryScopeModel
    {
        return FeedDirectoryScopeModel::fromListsOrEmpty(
            LineFieldWithDefault::stringList($fields, 'countries'),
            LineFieldWithDefault::stringList($fields, 'languages'),
        );
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array<string, list<SocialNetwork>>
     */
    private static function parseExcludedNetworks(array $line): array
    {
        $excluded = [];
        foreach (self::EXCLUDED_NETWORKS_KEYS as $key => $surface) {
            $excluded[$surface->value] = self::parseNetworks($line, $key);
        }
        if (!\array_key_exists('yourStreamExcludedNetworks', $line)) {
            $excluded[InclusionSurface::YourStream->value] = $excluded[InclusionSurface::ForYou->value];
        }

        return $excluded;
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return list<SocialNetwork>
     */
    private static function parseNetworks(array $line, string $key): array
    {
        return array_values(array_filter(
            array_map(SocialNetwork::tryFrom(...), array_unique(LineFieldWithDefault::stringList($line, $key))),
        ));
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return list<RuleLineModel>
     */
    private static function parseRuleLines(array $line): array
    {
        $rules = [];
        foreach (self::collectRuleItems($line) as $item) {
            $rule = self::parseRuleLine($item);
            if (null === $rule) {
                continue;
            }
            $normalized = self::parseNormalizedTerm($rule->condition);
            if (null !== $normalized) {
                $key = implode("\n", [
                    $rule->action->value,
                    $rule->condition->kind->value,
                    $normalized,
                    $rule->labelName,
                ]);
                $rules[$key] ??= $rule;
            }
        }

        return \array_slice(array_values($rules), 0, RuleEditor::RULES_PER_USER);
    }

    /**
     * A file from before rules lists `mutedTerms`, each a mute without an action.
     *
     * @param array<string, mixed> $line
     *
     * @return array<array<mixed>>
     */
    private static function collectRuleItems(array $line): array
    {
        if (\array_key_exists('rules', $line)) {
            return self::collectObjects($line['rules']);
        }

        return array_map(
            static fn (array $item): array => [...$item, 'action' => RuleAction::Mute->value],
            self::collectObjects($line['mutedTerms'] ?? []),
        );
    }

    /** @return array<array<mixed>> */
    private static function collectObjects(mixed $items): array
    {
        return \is_array($items) ? array_filter($items, \is_array(...)) : [];
    }

    /** @param array<mixed> $item */
    private static function parseRuleLine(array $item): ?RuleLineModel
    {
        $condition = self::parseCondition($item);
        $action = \is_string($item['action'] ?? null) ? RuleAction::tryFrom($item['action']) : null;
        if (null === $condition || null === $action || !self::allowsLabel($action, $item['label'] ?? null)) {
            return null;
        }
        $labelName = self::parseLabelName($item['label'] ?? null);
        if (!\array_key_exists('feeds', $item)) {
            return new RuleLineModel($condition, null, $action, $labelName);
        }
        $feedUrls = self::parseFeedUrls($item['feeds']);

        return null === $feedUrls ? null : new RuleLineModel($condition, $feedUrls, $action, $labelName);
    }

    private static function allowsLabel(RuleAction $action, mixed $label): bool
    {
        return $action->needsLabel() ? null !== self::parseLabelName($label) : null === $label;
    }

    private static function parseLabelName(mixed $label): ?string
    {
        $name = \is_string($label) ? trim($label) : '';

        return '' === $name || mb_strlen($name) > Label::NAME_MAX_LENGTH ? null : $name;
    }

    /** @return list<string>|null */
    private static function parseFeedUrls(mixed $feeds): ?array
    {
        if (!\is_array($feeds) || !array_is_list($feeds)) {
            return null;
        }
        $feedUrls = array_values(array_filter($feeds, \is_string(...)));

        return \count($feedUrls) === \count($feeds) ? $feedUrls : null;
    }

    /** @param array<mixed> $item */
    private static function parseCondition(array $item): ?RuleConditionModel
    {
        if (!\is_string($item['kind'] ?? null) || !\is_string($item['term'] ?? null)) {
            return null;
        }
        $kind = RuleConditionKind::tryFrom($item['kind']);
        if (null === $kind) {
            return null;
        }
        $condition = new RuleConditionModel($kind, $item['term']);

        return mb_strlen($condition->term) > Rule::TERM_MAX_LENGTH ? null : $condition;
    }

    private static function parseNormalizedTerm(RuleConditionModel $condition): ?string
    {
        try {
            $normalized = RuleText::requireNormalized($condition->kind, $condition->term);
        } catch (InvalidRuleException | RuleTooVagueException) {
            return null;
        }

        return RuleConditionKind::Account === $condition->kind && !RuleText::isHandle($normalized)
            ? null
            : $normalized;
    }
}
