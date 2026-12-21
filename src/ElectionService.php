<?php

namespace Hooey\Election;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Post\CommentPost;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollOption;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * System discussions for elections, built with core models only (this
 * plugin never touches core code, it only uses core's public models and
 * events, so upgrades stay safe):
 *
 * - Discussion title mutator sets the slug automatically.
 * - CommentPost creation auto-assigns the in-discussion number and
 *   raises the Posted event; the approval Saving hook only runs in the
 *   API resource layer, so these admin/committee-authored system posts
 *   keep the approved/public defaults (is_approved=1, is_private=0).
 * - Dispatching Started after tags are attached lets the tag metadata
 *   listeners count the discussion like any normally started one. When
 *   the caller runs inside a DB transaction it passes
 *   $dispatchStarted=false and dispatches after commit instead, so a
 *   rollback cannot leave tag counters pointing at a vanished thread.
 *
 * FoF Polls API verified against fof/polls 3.1.1 (Packagist dist):
 * Poll::build(question, postId, actorId, endDate, publicPoll,
 * allowMultipleVotes, maxVotes, hideVotes, allowChangeVote, ...) stores
 * the flags in the polls.settings JSON; PollOption::build(answer) plus
 * $poll->options()->save($option) creates options; votes live in
 * FoF\Polls\PollVote (poll_id/option_id/user_id); Poll::hasEnded()
 * reads end_date. MultipleVotesPollHandler caps selections at
 * allow_multiple_votes ? max_votes : 1 (max_votes=0 means unlimited),
 * so multi-seat elections set allow_multiple_votes=true and
 * max_votes=min(seats, candidates).
 */
class ElectionService
{
    public static function createDiscussion(User $actor, string $title, string $htmlContent, bool $sticky = false, bool $dispatchStarted = true): Discussion
    {
        $tagId = ElectionConfig::committeeTagId();

        if ($tagId === null) {
            throw new \RuntimeException('业委会标签未找到（slug='.ElectionConfig::committeeTagSlug().'），请先在后台创建标签或修正 hooey-election.committee_tag_slug 设置。');
        }

        $discussion = new Discussion();
        $discussion->title = $title;
        $discussion->user_id = $actor->id;
        $discussion->created_at = Carbon::now();
        $discussion->comment_count = 0;
        $discussion->save();

        $post = new CommentPost();
        $post->discussion_id = $discussion->id;
        $post->user_id = $actor->id;
        $post->content = $htmlContent;
        $post->created_at = Carbon::now();
        $post->save();

        $discussion->setFirstPost($post);
        $discussion->setLastPost($post);
        $discussion->refreshCommentCount();

        if ($sticky) {
            $discussion->is_sticky = true;
        }

        $discussion->tags()->attach($tagId);
        $discussion->save();

        if ($dispatchStarted) {
            self::dispatchStarted($discussion, $actor);
        }

        return $discussion->fresh();
    }

    public static function dispatchStarted(Discussion $discussion, User $actor): void
    {
        resolve(Dispatcher::class)->dispatch(new Started($discussion, $actor));
    }

    /**
     * Create the ballot poll on a discussion's first post. Ballots are
     * private (public_poll=false), live counts are hidden
     * (hide_votes=true, plus ElectionPollPolicy denies seeVoteCount to
     * non-admins until publication), votes are changeable until the
     * deadline, and each voter may select up to $seatCount candidates
     * (one-house-one-vote is enforced by ElectionPollPolicy::vote()).
     *
     * @param array $candidates [['nominee_id' => int, 'name' => string], ...]
     * @return array [Poll $poll, array $optionMap]
     */
    public static function createPoll(User $actor, Discussion $discussion, Carbon $endDate, array $candidates, int $seatCount = 1): array
    {
        if (! class_exists(Poll::class)) {
            throw new \RuntimeException('FoF Polls 未安装或未启用，无法创建投票。');
        }

        $maxVotes = max(1, min($seatCount, count($candidates)));

        $poll = Poll::build(
            $maxVotes > 1
                ? '你支持哪些候选人担任业委会委员？（最多选 '.$maxVotes.' 名）'
                : '你支持哪位候选人担任业委会委员？',
            (int) $discussion->first_post_id,
            (int) $actor->id,
            $endDate,
            false,          // public_poll: ballots stay private
            $maxVotes > 1,  // allow_multiple_votes
            $maxVotes,      // max_votes
            true,           // hide_votes: no live counts
            true            // allow_change_vote
        );
        $poll->save();

        $optionMap = [];

        foreach ($candidates as $candidate) {
            $option = PollOption::build((string) $candidate['name']);
            $poll->options()->save($option);
            $optionMap[] = ['option_id' => (int) $option->id, 'nominee_id' => (int) $candidate['nominee_id']];
        }

        return [$poll, $optionMap];
    }

    /**
     * Rank candidates by votes (desc), then earliest nomination first
     * (created_at, then id) — the deterministic tie-break, stated in the
     * published result. Returns the full ranking plus the winner list.
     *
     * @param array $candidates [['nominee_id','name','nominated_at','nomination_id'], ...]
     * @param array $counts [nominee_id => votes]
     */
    public static function rankCandidates(array $candidates, array $counts, int $seatCount): array
    {
        $ranked = [];

        foreach ($candidates as $candidate) {
            $ranked[] = [
                'nominee_id' => (int) $candidate['nominee_id'],
                'name' => (string) $candidate['name'],
                'votes' => (int) ($counts[(int) $candidate['nominee_id']] ?? 0),
                'nominated_at' => $candidate['nominated_at'],
                'nomination_id' => (int) $candidate['nomination_id'],
            ];
        }

        usort($ranked, function (array $a, array $b) {
            if ($a['votes'] !== $b['votes']) {
                return $b['votes'] <=> $a['votes'];
            }

            $ta = $a['nominated_at'] ?? '';
            $tb = $b['nominated_at'] ?? '';

            if ($ta !== $tb) {
                return strcmp((string) $ta, (string) $tb);
            }

            return $a['nomination_id'] <=> $b['nomination_id'];
        });

        $winners = array_slice($ranked, 0, max(0, $seatCount));

        // Tie exactly at the cutoff (the Nth and N+1th share votes).
        $tieAtCutoff = false;

        if ($seatCount > 0 && count($ranked) > $seatCount) {
            $tieAtCutoff = $ranked[$seatCount - 1]['votes'] === $ranked[$seatCount]['votes'];
        }

        return ['ranked' => $ranked, 'winners' => $winners, 'tie_at_cutoff' => $tieAtCutoff];
    }

    /**
     * Pure date-order validation for election creation. Timestamps are
     * unix seconds; nomination/publicity may be null (display-only), but
     * when present they must satisfy nomination < publicity < vote.
     * Returns a Chinese error message, or null when valid.
     */
    public static function validateDateOrder(?int $nominationEnds, ?int $publicityEnds, int $voteEnds): ?string
    {
        if ($nominationEnds !== null && $publicityEnds !== null && $nominationEnds >= $publicityEnds) {
            return '提名截止须早于公示截止。';
        }

        if ($nominationEnds !== null && $nominationEnds >= $voteEnds) {
            return '提名截止须早于投票截止。';
        }

        if ($publicityEnds !== null && $publicityEnds >= $voteEnds) {
            return '公示截止须早于投票截止。';
        }

        return null;
    }

    /**
     * Pure quorum evaluation. $turnoutPercent is null when the verified
     * household count is unknown; a positive quorum then cannot be
     * verified and publish is blocked with that reason.
     *
     * @return array{met: bool, reason: ?string}
     */
    public static function evaluateQuorum(float $quorumPercent, ?float $turnoutPercent): array
    {
        if ($quorumPercent <= 0) {
            return ['met' => true, 'reason' => null];
        }

        if ($turnoutPercent === null) {
            return ['met' => false, 'reason' => '已设置参与率门槛 '.$quorumPercent.'%，但认证户数未知（房屋成员表未探测到），无法核验参与率；请先修复成员表探测或将 hooey-election.quorum_percent 设为 0。'];
        }

        if ($turnoutPercent < $quorumPercent) {
            return ['met' => false, 'reason' => '参与率 '.round($turnoutPercent, 2).'% 未达到门槛 '.$quorumPercent.'%，暂不能公布结果；如章程允许，可将 hooey-election.quorum_percent 调低或设为 0 后再公布。'];
        }

        return ['met' => true, 'reason' => null];
    }

    /**
     * Sync the resolved committee group to exactly the winner list:
     * grant winners, remove every current member who did not win
     * (losers and old members alike). The resident group is untouched.
     *
     * @param int[] $winnerIds
     * @return array ['granted' => int[], 'removed' => int[]]
     */
    public static function syncCommitteeGroup(array $winnerIds): array
    {
        $groupId = ElectionConfig::committeeGroupId();

        if ($groupId === null) {
            throw new \RuntimeException('业委会成员组未找到（名称='.ElectionConfig::committeeGroupName().'），请先创建该用户组或修正 hooey-election.committee_group_name 设置。');
        }

        $winnerIds = array_values(array_unique(array_map('intval', $winnerIds)));

        $current = User::whereHas('groups', function ($q) use ($groupId) {
            $q->where('groups.id', $groupId);
        })->pluck('users.id')->all();
        $current = array_map('intval', $current);

        $toRemove = array_values(array_diff($current, $winnerIds));
        $toGrant = array_values(array_diff($winnerIds, $current));

        foreach ($toRemove as $userId) {
            $user = User::find($userId);

            if ($user) {
                $user->groups()->detach($groupId);
            }
        }

        foreach ($toGrant as $userId) {
            $user = User::find($userId);

            if ($user) {
                $user->groups()->syncWithoutDetaching([$groupId]);
            }
        }

        return ['granted' => $toGrant, 'removed' => $toRemove];
    }
}
