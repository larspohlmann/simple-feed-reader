<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto;

use App\Entity\MutedTerm;
use App\Enum\InclusionSurface;
use App\Enum\MutedTermKind;
use App\Enum\SocialNetwork;
use App\Service\Library\Mute\Exception\InvalidMutedTermException;
use App\Service\Library\Mute\Exception\MutedTermTooVagueException;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\MutedTermEditor;
use App\Service\Library\Mute\Support\MutedTermText;
use App\Service\Operations\Backup\Model\AccountNetworkSwitchesModel;
use App\Service\Operations\Backup\Model\ReadingSettingsLineModel;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\LineField;
use App\Service\Operations\Backup\Support\LineFieldWithDefault;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;

/**
 * The account's own settings, exactly once per backup.
 */
final readonly class AccountLine
{
    private const array EXCLUDED_NETWORKS_KEYS = [
        'forYouExcludedNetworks' => InclusionSurface::ForYou,
        'allItemsExcludedNetworks' => InclusionSurface::AllItems,
        'trendingExcludedNetworks' => InclusionSurface::Trending,
        'yourStreamExcludedNetworks' => InclusionSurface::YourStream,
    ];

    /**
     * @param list<string> $hiddenShareTargets
     * @param list<MutedTermDefinitionModel> $mutedTerms
     */
    public function __construct(
        public string $locale,
        public ReadingSettingsLineModel $reading,
        public bool $sharingEnabled,
        public array $hiddenShareTargets,
        public bool $rememberShares,
        public FeedDirectoryScopeModel $feedDirectoryScope,
        public AccountNetworkSwitchesModel $networks,
        public array $mutedTerms,
    ) {
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function fromLine(array $line): self
    {
        return new self(
            locale: LineField::string($line, 'locale'),
            reading: ReadingSettingsLineModel::fromLine($line),
            sharingEnabled: LineFieldWithDefault::bool($line, 'sharingEnabled', true),
            hiddenShareTargets: LineFieldWithDefault::stringList($line, 'hiddenShareTargets'),
            rememberShares: LineFieldWithDefault::bool($line, 'rememberShares', true),
            feedDirectoryScope: self::feedDirectoryScope(LineField::objectOrNull($line, 'feedDirectoryScope') ?? []),
            networks: new AccountNetworkSwitchesModel(
                self::networks($line, 'savedSearchIncludedNetworks'),
                self::excludedNetworks($line),
            ),
            mutedTerms: self::parseMutedTerms($line),
        );
    }

    public function toBackupLine(): string
    {
        return BackupLineFormat::encode([...[
            'kind' => BackupSchema::KIND_ACCOUNT,
            'locale' => $this->locale,
            'scrapeFallbackEnabled' => $this->reading->scrapeFallbackEnabled,
            'magazineStyle' => $this->reading->magazineStyle->value,
            'sidebarStyle' => $this->reading->sidebarStyle->value,
            'theme' => $this->reading->theme->value,
            'handedness' => $this->reading->handedness->value,
            'readingWidth' => $this->reading->readingWidth->value,
            'sharingEnabled' => $this->sharingEnabled,
            'hiddenShareTargets' => $this->hiddenShareTargets,
            'rememberShares' => $this->rememberShares,
            'trendingEnabled' => $this->reading->trendingEnabled,
            'confirmMarkRead' => $this->reading->confirmMarkRead,
            'feedDirectoryScope' => [
                'countries' => $this->feedDirectoryScope->countries,
                'languages' => $this->feedDirectoryScope->languages,
            ],
            'savedSearchIncludedNetworks' => SocialNetwork::toValues($this->networks->savedSearchIncludedNetworks),
        ], ...array_map(
            fn (InclusionSurface $surface): array => SocialNetwork::toValues($this->networks->excludedFrom($surface)),
            self::EXCLUDED_NETWORKS_KEYS,
        ), 'mutedTerms' => array_map(
            static fn (MutedTermDefinitionModel $term): array => ['kind' => $term->kind->value, 'term' => $term->term],
            $this->mutedTerms,
        )]);
    }

    /** @param array<string, mixed> $fields */
    private static function feedDirectoryScope(array $fields): FeedDirectoryScopeModel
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
    private static function excludedNetworks(array $line): array
    {
        $excluded = [];
        foreach (self::EXCLUDED_NETWORKS_KEYS as $key => $surface) {
            $excluded[$surface->value] = self::networks($line, $key);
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
    private static function networks(array $line, string $key): array
    {
        return array_values(array_filter(
            array_map(SocialNetwork::tryFrom(...), array_unique(LineFieldWithDefault::stringList($line, $key))),
        ));
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return list<MutedTermDefinitionModel>
     */
    private static function parseMutedTerms(array $line): array
    {
        $items = $line['mutedTerms'] ?? [];
        $terms = [];
        foreach (\is_array($items) ? $items : [] as $item) {
            $definition = self::parseMutedTerm($item);
            if (null === $definition) {
                continue;
            }
            $normalized = self::parseNormalizedTerm($definition);
            if (null !== $normalized) {
                $terms[$definition->kind->value . ' ' . $normalized] ??= $definition;
            }
        }

        return \array_slice(array_values($terms), 0, MutedTermEditor::TERMS_PER_USER);
    }

    private static function parseMutedTerm(mixed $item): ?MutedTermDefinitionModel
    {
        if (!\is_array($item) || !\is_string($item['kind'] ?? null) || !\is_string($item['term'] ?? null)) {
            return null;
        }
        $kind = MutedTermKind::tryFrom($item['kind']);
        if (null === $kind) {
            return null;
        }
        $definition = new MutedTermDefinitionModel($kind, $item['term']);

        return mb_strlen($definition->term) > MutedTerm::TERM_MAX_LENGTH ? null : $definition;
    }

    private static function parseNormalizedTerm(MutedTermDefinitionModel $definition): ?string
    {
        try {
            return MutedTermText::requireNormalized($definition->kind, $definition->term);
        } catch (InvalidMutedTermException | MutedTermTooVagueException) {
            return null;
        }
    }
}
