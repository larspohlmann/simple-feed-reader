<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\AiProviderSettings;
use App\Entity\ArticleSummary;
use App\Entity\User;
use App\Service\Curation\Ai\Model\RetryPlanModel;
use App\Service\Curation\Recommendation\Llm\Run\CompletionCallRecorder;
use App\Service\Curation\Recommendation\Llm\Run\RecommendationProviderCall;
use App\Service\Curation\Recommendation\Run\Model\ProviderCallRouteModel;
use App\Service\Curation\Summary\Exception\EmptySummaryException;
use App\Service\Curation\Summary\Exception\SummariesUnavailableException;
use App\Service\Curation\Summary\Exception\SummaryInProgressException;
use App\Service\Curation\Summary\Exception\SummarySourceTooShortException;
use App\Service\Curation\Summary\Factory\SummaryCompletionRequestFactory;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\Pass\SummaryStreamObserver;
use App\Service\Curation\Summary\SummaryTextListener\SummaryTextListenerInterface;
use App\Service\Curation\Summary\Support\SummaryLength;
use App\Service\Curation\Summary\Support\SummaryText;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/** Writes one summary from the text the reader is shown, records the call as a summary run, and saves the result. */
final readonly class SummaryWriter
{
    private const int LOCK_TTL_SECONDS = 300;

    public function __construct(
        private SummarySettingsProvider $settingsProvider,
        private LockFactory $lockFactory,
        private SummaryRuns $runs,
        private SummaryCompletionRequestFactory $requestFactory,
        private CompletionCallRecorder $callRecorder,
        private RecommendationProviderCall $providerCall,
        private SavedSummaries $savedSummaries,
    ) {
    }

    /** @throws SummariesUnavailableException while summaries are off or no connection can write them */
    public function requireConnection(User $user): AiProviderSettings
    {
        return $this->settingsProvider->findWritingConnection($user)
            ?? throw new SummariesUnavailableException('Summaries are switched off or no connection can write them.');
    }

    /**
     * @throws SummariesUnavailableException
     * @throws SummarySourceTooShortException
     * @throws SummaryInProgressException while another generation of the same summary runs
     * @throws EmptySummaryException when the model answers with nothing
     */
    public function write(SummaryRequestModel $request, SummaryTextListenerInterface $listener): ArticleSummary
    {
        $connection = $this->requireConnection($request->user);
        self::requireLongEnoughSource($request);
        $lock = $this->acquireLock($request);

        try {
            $text = $this->complete($connection, $request, $listener);

            return $this->savedSummaries->save($request, $text, $connection->getModel());
        } finally {
            $lock->release();
        }
    }

    private static function requireLongEnoughSource(SummaryRequestModel $request): void
    {
        if (SummaryText::countWords($request->sourceText) < SummaryLength::MIN_SOURCE_WORDS) {
            throw new SummarySourceTooShortException(
                sprintf('An article needs at least %d words to be summarized.', SummaryLength::MIN_SOURCE_WORDS),
            );
        }
    }

    private function acquireLock(SummaryRequestModel $request): LockInterface
    {
        $lock = $this->lockFactory->createLock(
            sprintf('summary-%d-%s', $request->user->requireId(), $request->target->key()),
            self::LOCK_TTL_SECONDS,
        );
        if (!$lock->acquire()) {
            throw new SummaryInProgressException('This summary is already being written.');
        }

        return $lock;
    }

    private function complete(
        AiProviderSettings $connection,
        SummaryRequestModel $request,
        SummaryTextListenerInterface $listener,
    ): string {
        $completionRequest = $this->requestFactory->create($connection, $request);
        $recordedCall = $this->callRecorder->beginForSummaryRun(
            $this->runs->open($request->user, $request->target, $connection),
            $completionRequest,
        );

        $answer = $this->providerCall->completeObserved(
            new ProviderCallRouteModel($connection, RetryPlanModel::deferring()),
            $completionRequest,
            $recordedCall,
            new SummaryStreamObserver($listener),
        );

        $text = trim($answer);
        if ('' === $text) {
            $recordedCall->finishUnusable($answer);

            throw new EmptySummaryException('The model answered without a summary.');
        }
        $recordedCall->finishUsable($answer);

        return $text;
    }
}
