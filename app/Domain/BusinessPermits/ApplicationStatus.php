<?php

namespace App\Domain\BusinessPermits;

enum ApplicationStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case ChangesRequested = 'changes_requested';
    case Reviewed = 'reviewed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft · Not submitted',
            self::Submitted => 'Submitted',
            self::UnderReview => 'Under review',
            self::ChangesRequested => 'Changes requested',
            self::Reviewed => 'Review complete',
        };
    }
}
