<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\Rule;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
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
use App\Service\Operations\Backup\Model\MutedTermLineModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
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
            'feedDirectoryScope' => [
                'countries' => $data->feedDirectoryScope->countries,
                'languages' => $data->feedDirectoryScope->languages,
            ],
            'savedSearchIncludedNetworks' => SocialNetwork::toValues($data->networks->savedSearchIncludedNetworks),
        ], ...array_map(
            fn (InclusionSurface $surface): array => SocialNetwork::toValues($data->networks->excludedFrom($surface)),
            self::EXCLUDED_NETWORKS_KEYS,
        ), 'mutedTerms' => array_map(self::buildRuleFields(...), $data->mutedTerms)];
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
            mutedTerms: self::parseRuleLines($data),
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

    /** @return array{kind: string, term: string, feeds?: list<string>} */
    private static function buildRuleFields(MutedTermLineModel $rule): array
    {
        $fields = ['kind' => $rule->definition->kind->value, 'term' => $rule->definition->term];

        return null === $rule->feedUrls ? $fields : [...$fields, 'feeds' => $rule->feedUrls];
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
     * @return list<MutedTermLineModel>
     */
    private static function parseRuleLines(array $line): array
    {
        $items = $line['mutedTerms'] ?? [];
        $rules = [];
        foreach (\is_array($items) ? $items : [] as $item) {
            $rule = \is_array($item) ? self::parseRuleLine($item) : null;
            if (null === $rule) {
                continue;
            }
            $normalized = self::parseNormalizedTerm($rule->definition);
            if (null !== $normalized) {
                $rules[$rule->definition->kind->value . ' ' . $normalized] ??= $rule;
            }
        }

        return \array_slice(array_values($rules), 0, RuleEditor::RULES_PER_USER);
    }

    /** @param array<mixed> $item */
    private static function parseRuleLine(array $item): ?MutedTermLineModel
    {
        $definition = self::parseDefinition($item);
        if (null === $definition) {
            return null;
        }
        if (!\array_key_exists('feeds', $item)) {
            return new MutedTermLineModel($definition, null);
        }
        $feedUrls = self::parseFeedUrls($item['feeds']);

        return null === $feedUrls ? null : new MutedTermLineModel($definition, $feedUrls);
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
    private static function parseDefinition(array $item): ?RuleConditionModel
    {
        if (!\is_string($item['kind'] ?? null) || !\is_string($item['term'] ?? null)) {
            return null;
        }
        $kind = RuleConditionKind::tryFrom($item['kind']);
        if (null === $kind) {
            return null;
        }
        $definition = new RuleConditionModel($kind, $item['term']);

        return mb_strlen($definition->term) > Rule::TERM_MAX_LENGTH ? null : $definition;
    }

    private static function parseNormalizedTerm(RuleConditionModel $definition): ?string
    {
        try {
            return RuleText::requireNormalized($definition->kind, $definition->term);
        } catch (InvalidRuleException | RuleTooVagueException) {
            return null;
        }
    }
}
