<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\Llm\Run;

use App\Entity\AiProviderSettings;
use App\Entity\RecommendationRun;
use App\Entity\RecommendationRunLog;
use App\Enum\CallPhase;
use App\Enum\CallVerdict;
use App\Enum\TokenLimitParameter;
use App\Repository\CallingRun;
use App\Repository\RecommendationCallRepository;
use App\Service\Curation\Ai\Factory\AiConfigurationFactory;
use App\Service\Curation\Ai\Factory\ProviderConnectionFactory;
use App\Service\Curation\Ai\Model\ProviderCredentialsModel;
use App\Service\Curation\Ai\Model\RetryPlanModel;
use App\Service\Curation\Recommendation\Llm\Completion\CompletionStreamObserver\CompletionStreamObserverInterface;
use App\Service\Curation\Recommendation\Llm\Completion\Model\CompletionRequestModel;
use App\Service\Curation\Recommendation\Llm\Completion\Model\Reasoning;
use App\Service\Curation\Recommendation\Llm\Completion\RateLimitedCompletion;
use App\Service\Curation\Recommendation\Llm\Run\RecommendationProviderCall;
use App\Service\Curation\Recommendation\Run\Model\CallProgressModel;
use App\Service\Curation\Recommendation\Run\Model\ProviderCallRouteModel;
use App\Service\Curation\Recommendation\Run\Pass\RecordedCall;
use App\Tests\DbTestCase;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\StubChatClient;
use App\Tests\Support\UserFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RecommendationProviderCallTest extends DbTestCase
{
    use ReloadsEntities;

    private RecommendationRun $run;
    private RecommendationRunLog $log;
    private AiProviderSettings $connection;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user = (new UserFactory($this->entityManager, $hasher))->create('provider-call-owner@example.test');

        /** @var AiConfigurationFactory $configurations */
        $configurations = self::getContainer()->get(AiConfigurationFactory::class);
        $this->connection = $configurations->create(
            $user,
            null,
            ProviderCredentialsModel::fromAccountInput('https://api.example.test/v1', 'sk-test-key'),
        );
        $this->entityManager->persist($this->connection);

        $this->run = new RecommendationRun($user, new \DateTimeImmutable('2026-08-08T09:00:00Z'));
        $this->entityManager->persist($this->run);
        $this->log = RecommendationRunLog::forRun(
            $this->run,
            CallPhase::Batch,
            1,
            1,
            'the request',
            new \DateTimeImmutable('2026-08-08T09:59:00Z'),
        );
        $this->entityManager->persist($this->log);
        $this->entityManager->flush();
    }

    public function testCompleteObservedReportsChunksToListener(): void
    {
        /** @var StubChatClient $chat */
        $chat = self::getContainer()->get(StubChatClient::class);
        $chat->queueStreamedReply(new CallProgressModel('Hello', 5));
        $heard = new \ArrayObject();
        $listener = new class ($heard) implements CompletionStreamObserverInterface {
            /** @param \ArrayObject<int, string> $heard */
            public function __construct(private readonly \ArrayObject $heard)
            {
            }

            public function streamProgressed(CallProgressModel $progress): void
            {
                $this->heard->append($progress->answerSoFar);
            }
        };

        $recordedCall = $this->recordedCall();
        $answer = $this->providerCall()->completeObserved($this->route(), $this->request(), $recordedCall, $listener);
        $recordedCall->finishUsable($answer);

        self::assertSame('Hello', $answer);
        self::assertSame(['Hello'], $heard->getArrayCopy());
        $log = $this->reload($this->log);
        self::assertSame(CallVerdict::Usable, $log->getVerdict());
        self::assertSame(5, $log->getWireBytes());
    }

    private function providerCall(): RecommendationProviderCall
    {
        /** @var RateLimitedCompletion $completion */
        $completion = self::getContainer()->get(RateLimitedCompletion::class);
        /** @var ProviderConnectionFactory $connections */
        $connections = self::getContainer()->get(ProviderConnectionFactory::class);

        return new RecommendationProviderCall($completion, $connections);
    }

    private function route(): ProviderCallRouteModel
    {
        return new ProviderCallRouteModel($this->connection, RetryPlanModel::blocking());
    }

    private function request(): CompletionRequestModel
    {
        return CompletionRequestModel::plainText(
            'm',
            [['role' => 'user', 'content' => 'Summarise.']],
            256,
            Reasoning::Allowed,
            TokenLimitParameter::MaxTokens,
        );
    }

    private function recordedCall(): RecordedCall
    {
        return new RecordedCall(
            new RecommendationCallRepository($this->entityManager->getConnection()),
            new MockClock('2026-08-08T10:00:00Z'),
            CallingRun::recommendationRun($this->run->requireId()),
            $this->log->requireId(),
        );
    }
}
