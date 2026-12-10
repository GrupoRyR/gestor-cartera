<?php

namespace App\Modules\Asesores\Http\Policies;

use App\Models\User;
use App\Modules\Asesores\Application\Commitments\AdvisorCommitments;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\Commitment;
use App\Modules\Core\Contracts\Enums\CommitmentStatus;

/**
 * Which buttons a commitment shows. The commitment was already found through
 * CompromisoService::find(), which hides what is out of the user's scope;
 * Core's write rule repeats these checks when the action runs.
 */
final readonly class CommitmentPolicy
{
    public function __construct(private CurrentCompany $current) {}

    /**
     * Write commitments at all: the permission, in a company where advisors
     * write them (AdvisorCommitments). The status is left to Core, so a double click on "fulfil"
     * gets a clear message instead of a 403.
     */
    public function manage(User $user, Commitment $commitment): bool
    {
        return $this->writes($user, $commitment);
    }

    /**
     * Change the date, amount or notes: only while pending.
     */
    public function update(User $user, Commitment $commitment): bool
    {
        return $this->writes($user, $commitment) && $commitment->status === CommitmentStatus::Pending;
    }

    /**
     * Mark as fulfilled: a pending commitment, or a broken one (a late
     * payment still fulfils it).
     */
    public function fulfill(User $user, Commitment $commitment): bool
    {
        return $this->writes($user, $commitment) && $this->isOpen($commitment);
    }

    /**
     * Record that the client paid only part of it: same states as fulfilling.
     */
    public function partiallyPay(User $user, Commitment $commitment): bool
    {
        return $this->fulfill($user, $commitment);
    }

    /**
     * Cancel with a reason: same states as fulfilling.
     */
    public function cancel(User $user, Commitment $commitment): bool
    {
        return $this->fulfill($user, $commitment);
    }

    private function writes(User $user, Commitment $commitment): bool
    {
        return $user->can('asesores.manage')
            && AdvisorCommitments::in($this->current->of($commitment->company));
    }

    private function isOpen(Commitment $commitment): bool
    {
        return in_array($commitment->status, [CommitmentStatus::Pending, CommitmentStatus::Broken], true);
    }
}
