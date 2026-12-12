<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Ai;

use App\Entity\AiProviderSettings;
use App\Entity\ModelDescriptor;
use App\Entity\ProfileSettingsValues;
use App\Entity\RecommendationSettings;
use App\Entity\StorySettings;
use App\Entity\SummarySettings;
use App\Entity\User;
use App\Enum\RecommendationEngineKind;
use App\Enum\ScoringProtocol;
use App\Repository\UserRepository;
use App\Service\Curation\Ai\AiConfigurationForUser;
use App\Service\Curation\Ai\AiProviderConfigurator;
use App\Service\Curation\Ai\Exception\AiKeyUnreadableException;
use App\Service\Curation\Ai\Exception\CredentialsRejectedException;
use App\Service\Curation\Ai\Exception\ModelNotOfferedException;
use App\Service\Curation\Ai\Exception\ModelRequiredForActivationException;
use App\Service\Curation\Ai\Exception\ProviderUnreachableException;
use App\Service\Curation\Ai\Exception\TooManyConfigurationsException;
use App\Service\Curation\Ai\Factory\ProviderConnectionFactory;
use App\Service\Curation\Ai\Model\ProviderCredentialsModel;
use App\Service\Curation\Ai\Model\ProviderTimeoutsModel;
use App\Service\Curation\Ai\ModelCatalog\ModelCatalogInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\AiSettingsRowMover;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StubModelCatalog;

/**
 * Against the real repository and entity manager: the sealed key is bound to the account id, which an unflushed
 * User lacks. Only the catalog is replaced; nothing here calls a provider.
 */
final class AiProviderConfiguratorTest extends DbTestCase
{
    use SeedsUsers;

    /**
     * @param list<string|ModelDescriptor>|\Throwable
     *     |\Closure(ProviderCredentialsModel): list<string|ModelDescriptor> $models
     */
    private function configurator(array|\Throwable|\Closure $models): AiProviderConfigurator
    {
        self::getContainer()->set(ModelCatalogInterface::class, new StubModelCatalog($models));

        /** @var AiProviderConfigurator $configurator */
        $configurator = self::getContainer()->get(AiProviderConfigurator::class);

        return $configurator;
    }

    private function configurations(): AiConfigurationForUser
    {
        /** @var AiConfigurationForUser $configurations */
        $configurations = self::getContainer()->get(AiConfigurationForUser::class);

        return $configurations;
    }

    public function testTheStoredRowDoesNotContainThePlainKey(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-secret@example.test');

        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $ciphertext = base64_decode($added->configuration->getSealedSecret()->ciphertext, true);
        self::assertIsString($ciphertext);
        self::assertStringNotContainsString('sk-abcdef1234', $ciphertext);
    }

    public function testAddingAConfigurationStampsTheVerificationTime(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-verified@example.test');
        $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        // clear() first: the assertion has to read the stamped column back out
        // of the database, not off the entity this test already holds.
        $this->entityManager->clear();
        $stored = $this->configurations()->all($this->reload('cfg-verified@example.test'));
        $verifiedAt = $stored[0]->getVerifiedAt();
        self::assertNotNull($verifiedAt);
        self::assertSame('UTC', $verifiedAt->getTimezone()->getName());
        self::assertLessThan(60, abs($verifiedAt->getTimestamp() - time()));
    }

    public function testARejectedKeyWritesNothing(): void
    {
        $configurator = $this->configurator(new CredentialsRejectedException('refused'));
        $user = $this->user('cfg-refused@example.test');

        try {
            $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');
            self::fail('Expected CredentialsRejectedException.');
        } catch (CredentialsRejectedException) {
            $this->entityManager->clear();
            $reloaded = $this->users()->findOneByEmail('cfg-refused@example.test');
            self::assertInstanceOf(User::class, $reloaded);
            self::assertSame([], $this->configurations()->all($reloaded));
        }
    }

    public function testChoosingAnOfferedModelStoresIt(): void
    {
        $configurator = $this->configurator(['gpt-4o', 'gpt-4o-mini']);
        $user = $this->user('cfg-model@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $configurator->chooseModel($added->configuration, 'gpt-4o-mini');

        // clear() first: without it the identity map serves the entity this
        // test already holds, and the assertion would pass even if nothing was
        // ever written to the database.
        $this->entityManager->clear();
        $stored = $this->reload('cfg-model@example.test')->getActiveAiProviderSettings();
        self::assertSame('gpt-4o-mini', $stored?->getModel());
    }

    public function testChoosingAModelStoresItsReportedContextWindow(): void
    {
        $configurator = $this->configurator([
            new ModelDescriptor('big', 200000),
            new ModelDescriptor('small', null),
        ]);
        $user = $this->user('cfg-context-window@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $configurator->chooseModel($added->configuration, 'big');

        self::assertSame(200000, $added->configuration->getModelContextWindow());
    }

    public function testChoosingAScoringModelStoresTheKindAndProtocolTheCatalogTaggedItWith(): void
    {
        $configurator = $this->configurator([
            new ModelDescriptor('gpt-4o', 128_000),
            new ModelDescriptor('acme/decider-2', 16_000, ScoringProtocol::SystemOne),
        ]);
        $user = $this->user('cfg-scoring-model@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $configurator->chooseModel($added->configuration, 'acme/decider-2');

        $this->entityManager->clear();
        $stored = $this->reload('cfg-scoring-model@example.test')->getActiveAiProviderSettings();
        self::assertNotNull($stored);
        self::assertSame(RecommendationEngineKind::Scoring, $stored->getModelKind());
        self::assertSame(ScoringProtocol::SystemOne, $stored->getScoringProtocol());
    }

    public function testChoosingAModelTheProviderDoesNotOfferIsRefused(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-badmodel@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $this->expectException(ModelNotOfferedException::class);
        $configurator->chooseModel($added->configuration, 'gpt-4o-mini');
    }

    /** credentials() is public for callers that talk to the provider; called from outside to pin the visibility. */
    public function testCredentialsCanBeOpenedFromOutsideTheConfigurator(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-public-credentials@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $credentials = $configurator->credentials($added->configuration);

        self::assertSame('https://api.example.test/v1', $credentials->baseUrl);
        self::assertSame('sk-abcdef1234', $credentials->apiKey);
    }

    public function testAStoredKeyCannotBeOpenedUnderAnotherAccount(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $owner = $this->user('cfg-owner@example.test');
        $thief = $this->user('cfg-thief@example.test');
        $configurator->addConfiguration($owner, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $this->moveSettingsRow($owner, $thief);

        // The row is now the thief's, so the configurator seals/opens it under
        // the thief's id — which is not the id the key was bound to.
        $thiefSettings = $this->reload('cfg-thief@example.test')->getActiveAiProviderSettings();
        self::assertNotNull($thiefSettings);

        $this->expectException(AiKeyUnreadableException::class);
        $configurator->listModels($thiefSettings);
    }

    public function testAddConfigurationPersistsItAndReturnsTheOfferedModelIds(): void
    {
        $configurator = $this->configurator(['gpt-4o', 'gpt-4o-mini']);
        $user = $this->user('cfg-add@example.test');

        $added = $configurator->addConfiguration($user, 'Work OpenAI', 'https://api.example.test/v1/', 'sk-abcdef1234');

        self::assertSame(
            ['gpt-4o', 'gpt-4o-mini'],
            array_map(static fn (ModelDescriptor $model): string => $model->id, $added->models),
        );
        self::assertSame('Work OpenAI', $added->configuration->getName());
        self::assertSame('https://api.example.test/v1', $added->configuration->getBaseUrl());
        self::assertSame('1234', $added->configuration->getApiKeyHint());
    }

    public function testAddRefusesBeyondTheCap(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-cap@example.test');

        for ($index = 0; $index < 20; ++$index) {
            $configurator->addConfiguration($user, null, 'https://api.example.test/v1', sprintf('sk-key-%04d', $index));
        }

        $this->expectException(TooManyConfigurationsException::class);
        $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-key-extra');
    }

    public function testListConfigurationsReturnsAllOwnedRowsOrderedById(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-list@example.test');
        $first = $configurator->addConfiguration($user, 'First', 'https://api.example.test/v1', 'sk-abcdef1234');
        $second = $configurator->addConfiguration($user, 'Second', 'https://api.example.test/v1', 'sk-zyxwvu9876');

        self::assertSame(
            [$first->configuration, $second->configuration],
            $this->configurations()->all($user),
        );
    }

    public function testChooseModelAutoActivatesWhenNoConfigurationIsActive(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-auto-activate@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');
        self::assertNull($user->getActiveAiProviderSettings());

        $configurator->chooseModel($added->configuration, 'gpt-4o');

        self::assertSame($added->configuration, $user->getActiveAiProviderSettings());
    }

    public function testChooseModelLeavesTheActivePointerWhenOneIsAlreadyActive(): void
    {
        $configurator = $this->configurator(['gpt-4o', 'gpt-4o-mini']);
        $user = $this->user('cfg-leave-active@example.test');
        $first = $configurator->addConfiguration($user, 'First', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->chooseModel($first->configuration, 'gpt-4o');

        $second = $configurator->addConfiguration($user, 'Second', 'https://api.example.test/v1', 'sk-zyxwvu9876');
        $configurator->chooseModel($second->configuration, 'gpt-4o-mini');

        self::assertSame($first->configuration, $user->getActiveAiProviderSettings());
    }

    public function testActivateRefusesAConfigurationWithoutAModel(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-activate-no-model@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $this->expectException(ModelRequiredForActivationException::class);
        $configurator->activate($added->configuration);
    }

    public function testActivateSetsThePointerAfterASuccessfulReverify(): void
    {
        $configurator = $this->configurator(['gpt-4o', 'gpt-4o-mini']);
        $user = $this->user('cfg-activate-success@example.test');
        $first = $configurator->addConfiguration($user, 'First', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->chooseModel($first->configuration, 'gpt-4o');
        $second = $configurator->addConfiguration($user, 'Second', 'https://api.example.test/v1', 'sk-zyxwvu9876');
        $configurator->chooseModel($second->configuration, 'gpt-4o-mini');
        self::assertSame($first->configuration, $user->getActiveAiProviderSettings());

        $configurator->activate($second->configuration);

        self::assertSame($second->configuration, $user->getActiveAiProviderSettings());
    }

    /** A failed reverify (provider gone, model withdrawn) leaves the previously active configuration active. */
    public function testActivateLeavesTheCurrentActiveWhenReverifyFails(): void
    {
        $callCount = 0;
        $configurator = $this->configurator(
            function (ProviderCredentialsModel $credentials) use (&$callCount): array {
                ++$callCount;
                if ($callCount >= 5) {
                    throw new ProviderUnreachableException('The provider stopped answering.');
                }

                return str_contains($credentials->baseUrl, 'beta') ? ['gpt-4o-mini'] : ['gpt-4o'];
            },
        );
        $user = $this->user('cfg-activate-fails@example.test');
        $first = $configurator->addConfiguration($user, 'First', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->chooseModel($first->configuration, 'gpt-4o');
        $second = $configurator->addConfiguration($user, 'Second', 'https://beta.example.test/v1', 'sk-zyxwvu9876');
        $configurator->chooseModel($second->configuration, 'gpt-4o-mini');

        try {
            $configurator->activate($second->configuration);
            self::fail('Expected ProviderUnreachableException.');
        } catch (ProviderUnreachableException) {
            // expected — the reverify call above is the 5th and is scripted to fail
        } finally {
            self::assertSame($first->configuration, $user->getActiveAiProviderSettings());
        }
    }

    public function testDeleteClearsThePointerWhenRemovingTheActiveConfiguration(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-delete-active@example.test');
        $added = $configurator->addConfiguration($user, 'Only', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->chooseModel($added->configuration, 'gpt-4o');
        self::assertSame($added->configuration, $user->getActiveAiProviderSettings());

        $configurator->deleteConfiguration($added->configuration);

        self::assertNull($user->getActiveAiProviderSettings());
    }

    public function testDeletingANonActiveConfigurationLeavesTheActivePointerUntouched(): void
    {
        $configurator = $this->configurator(['gpt-4o', 'gpt-4o-mini']);
        $user = $this->user('cfg-delete-inactive@example.test');
        $first = $configurator->addConfiguration($user, 'First', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->chooseModel($first->configuration, 'gpt-4o');
        $second = $configurator->addConfiguration($user, 'Second', 'https://api.example.test/v1', 'sk-zyxwvu9876');

        $configurator->deleteConfiguration($second->configuration);

        self::assertSame($first->configuration, $user->getActiveAiProviderSettings());
        self::assertCount(1, $this->configurations()->all($user));
    }

    public function testDeletingTheProfileConnectionClearsTheProfileSettingAndKeepsTheSchedule(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-delete-profile@example.test');
        $this->readyConfiguration($configurator, $user, 'gpt-4o');
        $chosen = $this->readyConfiguration($configurator, $user, 'gpt-4o');
        $settings = new RecommendationSettings($user);
        $settings->updateProfileSettings(new ProfileSettingsValues(24, $chosen, 40, 80));
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
        $userId = $user->requireId();

        $configurator->deleteConfiguration($chosen);

        self::assertNull($settings->profileSettings()->connection);
        $this->entityManager->clear();
        $persisted = $this->entityManager->getRepository(RecommendationSettings::class)
            ->findOneBy(['user' => $userId]);
        self::assertNull($persisted?->profileSettings()->connection);
        self::assertSame(24, $persisted?->profileSettings()->intervalHours);
    }

    public function testDeletingTheWritingConnectionFallsBackToTheActiveOne(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-delete-writing@example.test');
        $this->readyConfiguration($configurator, $user, 'gpt-4o');
        $chosen = $this->readyConfiguration($configurator, $user, 'gpt-4o');
        $settings = new StorySettings($user);
        $settings->update($chosen, false);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();

        $configurator->deleteConfiguration($chosen);

        self::assertNull($settings->getWritingConnection());
        self::assertFalse($settings->isTitlesEnabled());
        $this->entityManager->clear();
        $persisted = $this->entityManager->find(StorySettings::class, $user->requireId());
        self::assertNull($persisted?->getWritingConnection());
    }

    public function testDeletingTheSummaryConnectionFallsBackToTheActiveOne(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-delete-summary@example.test');
        $this->readyConfiguration($configurator, $user, 'gpt-4o');
        $chosen = $this->readyConfiguration($configurator, $user, 'gpt-4o');
        $settings = new SummarySettings($user);
        $settings->update($chosen, false);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();

        $configurator->deleteConfiguration($chosen);

        self::assertNull($settings->getSummaryConnection());
        self::assertFalse($settings->isEnabled());
        $this->entityManager->clear();
        $persisted = $this->entityManager->find(SummarySettings::class, $user->requireId());
        self::assertNull($persisted?->getSummaryConnection());
    }

    public function testDuplicateReusesTheKeyAndStartsWithoutAModel(): void
    {
        $configurator = $this->configurator(['gpt-4o', 'gpt-4o-mini']);
        $user = $this->user('cfg-duplicate@example.test');
        $added = $configurator->addConfiguration($user, 'Work OpenAI', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->chooseModel($added->configuration, 'gpt-4o');
        $added->configuration->setBatchConcurrency(3);
        $added->configuration->setSuppressReasoning(false);
        $added->configuration->setSlowModel(true);
        $added->configuration->setMaxBatchSize(25);

        $copy = $configurator->duplicateConfiguration($added->configuration);

        self::assertNotSame($added->configuration->getId(), $copy->getId());
        self::assertSame('Copy of Work OpenAI', $copy->getName());
        self::assertSame('https://api.example.test/v1', $copy->getBaseUrl());
        self::assertSame($added->configuration->getApiKeyHint(), $copy->getApiKeyHint());
        self::assertNull($copy->getModel());
        self::assertSame(3, $copy->getRunTuning()->batchConcurrency());
        self::assertFalse($copy->suppressesReasoning());
        // A copy of a local endpoint is still that local endpoint: it answers
        // just as slowly, so the profile travels with it.
        self::assertTrue($copy->isSlowModel());
        // A copy left at NULL would silently raise its batch ceiling to the default.
        self::assertSame(25, $copy->getRunTuning()->maxBatchSize());
        self::assertNotSame($copy, $user->getActiveAiProviderSettings());
        // The re-sealed key opens back to the same plaintext under the copy's own row.
        self::assertSame('sk-abcdef1234', $configurator->credentials($copy)->apiKey);
    }

    /**
     * The connection decides which profile a call runs under, so this is the
     * one place that turns the stored flag into bounds. A configuration that
     * was never marked must not inherit a slow connection's patience.
     */
    public function testTheConnectionCarriesTheProfileTheConfigurationAsksFor(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $connections = new ProviderConnectionFactory($configurator);
        $user = $this->user('cfg-timeouts@example.test');
        $added = $configurator->addConfiguration($user, 'Local', 'https://api.example.test/v1', 'sk-abcdef1234');

        self::assertEquals(
            ProviderTimeoutsModel::standard(),
            $connections->forSettings($added->configuration)->timeouts,
        );

        $added->configuration->setSlowModel(true);

        self::assertEquals(
            ProviderTimeoutsModel::forSlowModel(),
            $connections->forSettings($added->configuration)->timeouts,
        );
    }

    public function testDuplicateOfAnUnnamedConfigurationIsNamedCopy(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-duplicate-unnamed@example.test');
        $added = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234');

        $copy = $configurator->duplicateConfiguration($added->configuration);

        self::assertSame('Copy', $copy->getName());
    }

    public function testDuplicateRefusesBeyondTheCap(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-duplicate-cap@example.test');
        $first = $configurator->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-key-0000');
        for ($index = 1; $index < 20; ++$index) {
            $configurator->addConfiguration($user, null, 'https://api.example.test/v1', sprintf('sk-key-%04d', $index));
        }

        $this->expectException(TooManyConfigurationsException::class);
        $configurator->duplicateConfiguration($first->configuration);
    }

    public function testDuplicatePersistsAnIndependentRow(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-duplicate-persist@example.test');
        $added = $configurator->addConfiguration($user, 'Original', 'https://api.example.test/v1', 'sk-abcdef1234');
        $configurator->duplicateConfiguration($added->configuration);

        // clear() first: otherwise the identity map serves the entities this test
        // already holds and the count/name would pass without any real write.
        $this->entityManager->clear();
        $stored = $this->configurations()->all($this->reload('cfg-duplicate-persist@example.test'));

        self::assertCount(2, $stored);
        self::assertSame(['Original', 'Copy of Original'], array_map(
            static fn (AiProviderSettings $each): ?string => $each->getName(),
            $stored,
        ));
    }

    public function testDuplicateCapsALongMultibyteNameToTheColumnLimit(): void
    {
        $configurator = $this->configurator(['gpt-4o']);
        $user = $this->user('cfg-duplicate-longname@example.test');
        // Exactly the column limit (120 chars): long enough that "Copy of " + name
        // overflows and forces truncation, but still valid to persist as the source
        // row (a longer name would 22001 on MySQL, which does enforce the length).
        $longName = str_repeat('ä', 120);
        $added = $configurator->addConfiguration($user, $longName, 'https://api.example.test/v1', 'sk-abcdef1234');

        $copy = $configurator->duplicateConfiguration($added->configuration);

        $name = $copy->getName();
        self::assertNotNull($name);
        // 120 characters, "Copy of " + 112: a byte-wise substr() would give 64 and could split a UTF-8 sequence.
        self::assertSame(120, mb_strlen($name));
        self::assertSame($name, mb_convert_encoding($name, 'UTF-8', 'UTF-8'));
        self::assertStringStartsWith('Copy of ', $name);
    }

    private function readyConfiguration(
        AiProviderConfigurator $configurator,
        User $user,
        string $model,
    ): AiProviderSettings {
        $configuration = $configurator
            ->addConfiguration($user, null, 'https://api.example.test/v1', 'sk-abcdef1234')
            ->configuration;
        $configurator->chooseModel($configuration, $model);

        return $configuration;
    }

    /**
     * Moves the row's owner FK and the recipient's active pointer, which getActiveAiProviderSettings()
     * resolves through. pointActiveAt() writes at the database level, so the caller reloads $to.
     */
    private function moveSettingsRow(User $from, User $to): void
    {
        $mover = new AiSettingsRowMover($this->entityManager);
        $moved = $mover->moveOwnership($from, $to);
        $mover->pointActiveAt($to, $moved);
    }

    private function reload(string $email): User
    {
        $user = $this->users()->findOneByEmail($email);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function users(): UserRepository
    {
        /** @var UserRepository $repository */
        $repository = self::getContainer()->get(UserRepository::class);

        return $repository;
    }
}
