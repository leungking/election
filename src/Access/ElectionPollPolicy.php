<?php

namespace Hooey\Election\Access;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollVote;
use Hooey\Election\Election;
use Hooey\Election\ResidenceMembership;

/**
 * Extra rules for polls that belong to an election (hooey_elections.
 * poll_id), layered on top of FoF Polls' own PollPolicy. The Gate gives
 * DENY priority over ALLOW, so returning deny() here wins over FoF's
 * allow() without forking FoF code. Non-election polls return null and
 * are untouched.
 *
 * Verified against fof/polls 3.1.1 source (downloaded from Packagist):
 * - FoF\Polls\Access\PollPolicy::vote() allows when the actor can
 *   'polls.vote' on the discussion and the poll has not ended; the vote
 *   endpoint (Commands\MultipleVotesPollHandler) first loads the poll
 *   through PollRepository::findOrFail(), which applies the visibility
 *   scope, then assertCan('vote', $poll) — so this policy is evaluated
 *   on every real vote, before any vote row is written.
 * - PollPolicy::seeVoteCount() already denies non-authors while
 *   hide_votes is on and the poll has not ended, but exempts the poll
 *   author. Election polls are created with hide_votes=true AND this
 *   policy denies seeVoteCount/seeVoters to every non-admin until the
 *   election is published (status=ended), closing the author exemption
 *   for committee managers who started the vote.
 *
 * One-house-one-vote: if another active member of any residence the
 * actor belongs to has already voted in this poll, the actor is denied.
 * The actor's own existing vote never blocks them (change-vote stays
 * possible). Known limit: FoF's handler does not lock the poll row, so
 * two household members voting in the same instant can both pass this
 * check; publish() detects and reports duplicate households instead of
 * silently counting them twice in turnout.
 */
class ElectionPollPolicy extends AbstractPolicy
{
    /** @var array<int, ?string> poll_id => election status, per request */
    private static array $statusCache = [];

    private function electionStatus(Poll $poll): ?string
    {
        $pollId = (int) $poll->id;

        if (! array_key_exists($pollId, self::$statusCache)) {
            $election = Election::where('poll_id', $pollId)->first();
            self::$statusCache[$pollId] = $election ? (string) $election->status : null;
        }

        return self::$statusCache[$pollId];
    }

    public function seeVoteCount(User $actor, Poll $poll): ?string
    {
        if ($actor->isAdmin()) {
            return null;
        }

        $status = $this->electionStatus($poll);

        if ($status !== null && $status !== Election::STATUS_ENDED) {
            return $this->deny();
        }

        return null;
    }

    public function seeVoters(User $actor, Poll $poll): ?string
    {
        return $this->seeVoteCount($actor, $poll);
    }

    public function vote(User $actor, Poll $poll): ?string
    {
        if ($actor->isGuest() || $actor->isAdmin()) {
            return null;
        }

        if ($this->electionStatus($poll) === null) {
            return null;
        }

        // Own vote already cast: changing it must stay possible.
        $ownVote = PollVote::where('poll_id', (int) $poll->id)
            ->where('user_id', (int) $actor->id)
            ->exists();

        if ($ownVote) {
            return null;
        }

        $coMembers = ResidenceMembership::coMemberIds((int) $actor->id);

        if ($coMembers === []) {
            return null;
        }

        $householdAlreadyVoted = PollVote::where('poll_id', (int) $poll->id)
            ->whereIn('user_id', $coMembers)
            ->exists();

        return $householdAlreadyVoted ? $this->deny() : null;
    }
}
