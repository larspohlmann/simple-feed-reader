<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

enum DigestAttempt
{
    case NotDue;
    case Ineligible;
    case NothingToReport;
    case SendFailed;
    case Sent;
    case Errored;
}
