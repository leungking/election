<?php

namespace Hooey\Election\Access;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollVote;
use Hooey\Election\Election;
use Hooey\Election\ElectionConfig;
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
 *   for committee managers who started the vote. Admins keep live
 *   count visibility; that is the only admin exemption left.
 *
 * One-house-one-vote, same rules for admins: the actor must be an
 * active account (email confirmed, not suspended) holding an active
 * (not revoked, not expired) residence membership, and no other
 * member of any of the actor's households may have voted already.
 * The actor's own existing vote never blocks them (change-vote stays
 * possible while their membership is active).
 *
 * Concurrency: before the household check, a MySQL/MariaDB named
 * lock per (poll, residence) is taken with GET_LOCK and held for
 * the rest of the request (released when the DB connection closes
 * at request end; the connection is not persistent). A household
 * member voting at the same instant waits on the lock, then
 * re-checks and sees the first vote, so two members cannot both
 * slip through. Publish-time counting additionally deduplicates
 * by household as a backstop.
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
        if ($this->electionStatus($poll) === null) {
            return null; // not an election poll: FoF rules only
        }

        if (! ElectionConfig::isActiveUser($actor)) {
            return $this->deny();
        }

        // Eligibility is an active residence membership, for admins
        // too. When the membership table cannot be detected at all,
        // fall back to the resident-group rule instead of locking
        // every voter out (the self-check warns about that state).
        // Owner-only ballot: resident-code members have no
        // committee voting right.
        $residenceIds = ResidenceMembership::ownerResidenceIdsForUser((int) $actor->id);

        if ($residenceIds === []) {
            if (ResidenceMembership::table() !== null
                || ! ElectionConfig::isResident($actor)) {
                return $this->deny();
            }

            return null;
        }

        // Serialize household members for the rest of this request,
        // then check below with the first voter's row visible.
        if (! $this->acquireHouseholdLocks((int) $poll->id, $residenceIds)) {
            return $this->deny();
        }

        // Own vote already cast: changing it must stay possible.
        $ownVote = PollVote::where('poll_id', (int) $poll->id)
            ->where('user_id', (int) $actor->id)
            ->exists();

        if ($ownVote) {
            return null;
        }

        // Co-members whose membership expired after they voted still
        // represent the household.
        $coMembers = ResidenceMembership::coMemberIds((int) $actor->id, true);

        if ($coMembers === []) {
            return null;
        }

        $householdAlreadyVoted = PollVote::where('poll_id', (int) $poll->id)
            ->whereIn('user_id', $coMembers)
            ->exists();

        return $householdAlreadyVoted ? $this->deny() : null;
    }

    /**
     * Take GET_LOCK for each household (sorted, so multi-household
     * members cannot deadlock each other). Locks are intentionally
     * not released here: they must cover FoF's vote write later in
     * the same request, and MySQL releases them when the request's
     * DB connection closes. Re-acquiring the same lock in one
     * request (canVote serialization) is re-entrant in MariaDB.
     *
     * @param int[] $residenceIds
     */
    private function acquireHouseholdLocks(int $pollId, array $residenceIds): bool
    {
        try {
            $connection = Election::query()->getConnection();

            if ($connection->getDriverName() !== 'mysql') {
                return true; // named locks are MySQL/MariaDB only
            }

            sort($residenceIds);

            foreach ($residenceIds as $residenceId) {
                $row = $connection->selectOne(
                    'SELECT GET_LOCK(?, 2) AS locked',
                    ['hooey-election-vote-'.$pollId.'-'.$residenceId]
                );

                if (! $row || (int) $row->locked !== 1) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $e) {
            // Fail closed on the production driver: a vote that
            // cannot be serialized must not race the household.
            return false;
        }
    }
}
