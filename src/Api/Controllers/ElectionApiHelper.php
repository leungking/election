<?php

namespace Hooey\Election\Api\Controllers;

use Flarum\Group\Permission;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Hooey\Election\Election;
use Hooey\Election\ElectionConfig;
use Hooey\Election\ElectionNomination;
use Hooey\Election\ElectionService;
use Hooey\Election\ResidenceMembership;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared controller helpers. Tag/group IDs always come from
 * ElectionConfig (settings + name/slug resolution); no numeric site IDs
 * are hardcoded here. The frontend receives server-computed
 * can_manage / is_resident / is_admin booleans instead of guessing from
 * group IDs.
 */
trait ElectionApiHelper
{
    protected function actor(ServerRequestInterface $request): User
    {
        $actor = RequestUtil::getActor($request);

        // Every election endpoint requires an active account
        // (email confirmed, not suspended), admins included.
        if (! ElectionConfig::isActiveUser($actor)) {
            throw new PermissionDeniedException();
        }

        return $actor;
    }

    protected function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return $parsed;
        }

        $raw = (string) $request->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    protected function param(ServerRequestInterface $request, string $key): ?string
    {
        $v = Arr::get($request->getAttribute('routeParameters'), $key);

        return $v === null ? null : (string) $v;
    }

    protected function error(string $detail, int $code = 422): ResponseInterface
    {
        return new JsonResponse(['errors' => [['detail' => $detail]]], $code);
    }

    protected function isManager(User $actor): bool
    {
        return ElectionConfig::isManager($actor);
    }

    protected function isResident(User $actor): bool
    {
        return ElectionConfig::isResident($actor);
    }

    /** Server-computed capability flags for the frontend. */
    protected function actorFlags(User $actor): array
    {
        return [
            'can_manage' => $this->isManager($actor),
            'is_resident' => $this->isResident($actor),
            'is_admin' => $actor->isAdmin(),
        ];
    }

    /** Election pages follow committee-board visibility (tag.viewForum). */
    protected function canViewCommittee(User $actor): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        $tagId = ElectionConfig::committeeTagId();

        if ($tagId === null) {
            // Missing tag: fail closed for non-admins; the self-check
            // endpoint tells the admin what to fix.
            return false;
        }

        $viewGroups = Permission::where('permission', 'tag'.$tagId.'.viewForum')
            ->pluck('group_id')->all();

        return ! empty(array_intersect(
            array_map('intval', $viewGroups),
            ElectionConfig::actorGroupIds($actor)
        ));
    }

    protected function visibleElection(User $actor, mixed $id): ?Election
    {
        if ($id === null || (int) $id <= 0 || ! $this->canViewCommittee($actor)) {
            return null;
        }

        return Election::where('id', (int) $id)->first();
    }

    protected function displayName(User $user): string
    {
        $nick = trim((string) ($user->getAttribute('nickname') ?? ''));

        // Never fall back to the random backend username.
        return $nick !== '' ? $nick : '新邻居';
    }

    /**
     * Candidate display: nickname + verified badge only, never any house
     * data. is_verified reflects an actual active residence membership,
     * not merely resident-group membership.
     */
    protected function nomineeArray(User $user, ?bool $isVerified = null): array
    {
        return [
            'id' => (int) $user->id,
            'nickname' => $this->displayName($user),
            'is_verified' => $isVerified ?? ResidenceMembership::isVerified((int) $user->id),
        ];
    }

    /** @param array<int, bool>|null $verifiedMap preloaded nominee verification */
    protected function nominationArray(ElectionNomination $nomination, ?array $verifiedMap = null): array
    {
        $nominee = $nomination->nominee;
        $nominator = $nomination->nominator;

        return [
            'id' => (int) $nomination->id,
            'election_id' => (int) $nomination->election_id,
            'nominee' => $nominee ? $this->nomineeArray(
                $nominee,
                $verifiedMap !== null ? (bool) ($verifiedMap[(int) $nominee->id] ?? false) : null
            ) : null,
            'nominator' => $nominator ? [
                'id' => (int) $nominator->id,
                'nickname' => $this->displayName($nominator),
            ] : null,
            'status' => $nomination->status,
            'created_at' => $nomination->created_at ? $nomination->created_at->toDateTimeString() : null,
        ];
    }

    protected function dateStr(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return substr((string) $value, 0, 19);
    }

    protected function electionArray(Election $election, bool $withNominations = false, ?User $actor = null): array
    {
        $out = [
            'id' => (int) $election->id,
            'title' => $election->title,
            'seat_count' => (int) $election->seat_count,
            'status' => $election->status,
            'status_label' => Election::STATUS_LABELS[$election->status] ?? $election->status,
            'nomination_ends_at' => $this->dateStr($election->nomination_ends_at),
            'publicity_ends_at' => $this->dateStr($election->publicity_ends_at),
            'vote_ends_at' => $this->dateStr($election->vote_ends_at),
            'publicity_text' => $election->publicity_text,
            'discussion_id' => $election->discussion_id !== null ? (int) $election->discussion_id : null,
            'poll_id' => $election->poll_id !== null ? (int) $election->poll_id : null,
            'result_discussion_id' => $election->result_discussion_id !== null ? (int) $election->result_discussion_id : null,
            'created_by' => (int) $election->created_by,
            'created_at' => $election->created_at ? $election->created_at->toDateTimeString() : null,
            'candidate_count' => $election->candidates()->count(),
        ];

        if ($actor !== null) {
            $out = array_merge($out, $this->actorFlags($actor));
        }

        // Published-result summary for list + detail. Only an ended
        // (published) election carries one: while voting this stays
        // null so no intermediate counts, shares or turnout leak,
        // even if stale result_data were present.
        $out['result_summary'] = null;
        $out['show_result_shares'] = ElectionConfig::showResultShares();

        if ($election->status === Election::STATUS_ENDED && $election->result_data) {
            $decoded = json_decode((string) $election->result_data, true);

            if (is_array($decoded)) {
                $result = ElectionService::enrichResult($decoded);
                $turnout = is_array($result['turnout'] ?? null) ? $result['turnout'] : [];
                $out['result_summary'] = [
                    'winners' => array_map(function ($w) {
                        return [
                            'nominee_id' => (int) ($w['nominee_id'] ?? 0),
                            'name' => (string) ($w['name'] ?? ''),
                            'votes' => (int) ($w['votes'] ?? 0),
                            'share_percent' => isset($w['share_percent']) ? (float) $w['share_percent'] : null,
                            'vote_share_percent' => isset($w['vote_share_percent']) ? (float) $w['vote_share_percent'] : null,
                        ];
                    }, is_array($result['winners'] ?? null) ? $result['winners'] : []),
                    'participating_households' => $result['participating_households'],
                    'participating_users' => $result['participating_users'],
                    'verified_households' => isset($turnout['verified_households']) ? $turnout['verified_households'] : null,
                    'turnout_percent' => isset($turnout['turnout_percent']) ? $turnout['turnout_percent'] : null,
                    'total_votes' => $result['total_votes'],
                    'published_at' => $result['published_at'] ?? null,
                ];
            }
        }

        if ($withNominations) {
            $nominations = $election->nominations()->with(['nominee', 'nominator'])->get();
            $verifiedMap = ResidenceMembership::verifiedMap(
                $nominations->pluck('nominee_id')->all()
            );

            $out['nominations'] = $nominations
                ->map(function (ElectionNomination $n) use ($verifiedMap) {
                    return $this->nominationArray($n, $verifiedMap);
                })->all();

            if ($election->poll_id) {
                // Live counts stay hidden until publication: non-admins
                // get null during the voting phase (even after the poll
                // deadline, until publish), admins may see them.
                $countsVisible = $election->status === Election::STATUS_ENDED
                    || ($actor !== null && $actor->isAdmin());

                $out['vote_counts'] = $countsVisible ? $this->voteCounts($election) : null;
                $out['vote_counts_hidden'] = ! $countsVisible;
            }

            // Full result only after publication. Before that the
            // key is present but null (no intermediate result), and
            // shares are backfilled for results stored before they
            // were recorded. The publicity note is likewise only
            // exposed once the result is public.
            $out['result'] = null;
            $out['result_note'] = null;

            if ($election->status === Election::STATUS_ENDED && $election->result_data) {
                $decoded = json_decode((string) $election->result_data, true);
                $out['result'] = is_array($decoded) ? ElectionService::enrichResult($decoded) : null;
                $note = ElectionConfig::resultNote();
                $out['result_note'] = $note !== '' ? $note : null;
            }
        }

        return $out;
    }

    /**
     * Vote counts per nominee id, from the poll's votes mapped back
     * through the stored option map and deduplicated by household
     * (see below). Candidates with no votes read as 0. Callers are
     * responsible for the hide-until-published rule above.
     */
    protected function voteCounts(Election $election): array
    {
        $map = $election->poll_option_map ? json_decode((string) $election->poll_option_map, true) : null;

        if (! is_array($map)) {
            return [];
        }

        $optionToNominee = [];

        foreach ($map as $row) {
            if (isset($row['option_id'], $row['nominee_id'])) {
                $optionToNominee[(int) $row['option_id']] = (int) $row['nominee_id'];
            }
        }

        $counts = [];

        foreach ($election->nominations()->where('status', ElectionNomination::STATUS_CANDIDATE)->get() as $nom) {
            $counts[(int) $nom->nominee_id] = 0;
        }

        if ($election->poll_id && class_exists(\FoF\Polls\PollVote::class)) {
            // One-house-one-vote accounting: voters are taken in
            // cast order; the first voter of a household counts,
            // later voters from an already-counted household are
            // excluded entirely, as are voters with no residence
            // membership at all (they were never eligible, admin
            // included). Membership expiry after voting does not
            // erase a household (status must still be active).
            // When the membership table is undetectable there is
            // nothing to dedupe against and raw counts stand.
            $votes = \FoF\Polls\PollVote::where('poll_id', (int) $election->poll_id)
                ->orderBy('id')
                ->get(['user_id', 'option_id']);

            $optionsByUser = [];
            foreach ($votes as $vote) {
                $optionsByUser[(int) $vote->user_id][] = (int) $vote->option_id;
            }

            if (ResidenceMembership::table() !== null) {
                $memberships = ResidenceMembership::membershipMap(
                    array_keys($optionsByUser),
                    true
                );
                $claimedResidences = [];

                foreach (array_keys($optionsByUser) as $userId) {
                    $residenceIds = $memberships[$userId] ?? [];

                    if ($residenceIds === []
                        || array_intersect($residenceIds, $claimedResidences) !== []) {
                        unset($optionsByUser[$userId]);
                        continue;
                    }

                    $claimedResidences = array_merge($claimedResidences, $residenceIds);
                }
            }

            foreach ($optionsByUser as $optionIds) {
                foreach ($optionIds as $optionId) {
                    $nomineeId = $optionToNominee[$optionId] ?? null;

                    if ($nomineeId !== null && isset($counts[$nomineeId])) {
                        $counts[$nomineeId]++;
                    }
                }
            }
        }

        return $counts;
    }
}
