<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use App\Service\Outbound\Mail\Digest\Model\DigestRenderedMailModel;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Renders a DigestModel to the subject and the plain-text body, which an HTML digest keeps as its alternative part. */
final readonly class DigestTextRenderer
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function render(DigestModel $model, string $locale): DigestRenderedMailModel
    {
        $subject = $this->translator->trans('digest.subject', ['%count%' => $model->totalCount], 'emails', $locale);

        $intro = $this->translator->trans('digest.intro', [], 'emails', $locale);
        $blocks = array_map(fn (DigestPartModel $part): string => $this->formatPart($part, $locale), $model->parts);
        $footer = $this->translator->trans('digest.footer', [], 'emails', $locale);

        $body = $intro . "\n\n" . implode("\n\n", $blocks) . "\n\n" . $footer;

        return new DigestRenderedMailModel($subject, $body);
    }

    private function formatPart(DigestPartModel $part, string $locale): string
    {
        $heading = mb_strtoupper($this->translator->trans($part->titleKey, [], 'emails', $locale));
        $groups = array_map(fn (DigestGroupModel $group): string => $this->formatGroup($group, $locale), $part->groups);

        return implode("\n\n", [$heading, ...$groups]);
    }

    private function formatGroup(DigestGroupModel $group, string $locale): string
    {
        $heading = $this->translator->trans(
            'digest.group_heading',
            ['%title%' => $group->title, '%count%' => $group->totalCount],
            'emails',
            $locale,
        );

        $entries = array_map(fn (DigestEntryModel $entry): string => $this->formatEntry($entry), $group->entries);
        $lines = [$heading, ...$entries];

        if ($group->countRemaining() > 0) {
            $lines[] = $this->translator->trans('digest.more', ['%url%' => $group->moreUrl], 'emails', $locale);
        }

        return implode("\n", $lines);
    }

    private function formatEntry(DigestEntryModel $entry): string
    {
        $lines = [$this->formatHeadlineLine($entry)];

        if ('' !== $entry->shortDescription) {
            $lines[] = "  {$entry->shortDescription}";
        }

        $lines[] = "  {$entry->url}";

        return implode("\n", $lines);
    }

    private function formatHeadlineLine(DigestEntryModel $entry): string
    {
        return $entry->isUntitled() ? "• {$entry->feedName}" : "• {$entry->title} — {$entry->feedName}";
    }
}
