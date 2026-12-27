<?php

namespace Hooey\Election\Api\Controllers;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use FoF\Polls\Poll;
use FoF\Polls\PollVote;
use Hooey\Election\Election;
use Hooey\Election\ElectionConfig;
use Hooey\Election\ElectionService;
use Hooey\Election\ResidenceMembership;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Stage progression and result publication. All actions are admin-or-
 * committee-group (resolved by name/setting, never a hardcoded ID);
 * progression is a button press, never a cron.
 *
 * advance/publish run in a DB transaction with the election row locked
 * (SELECT ... FOR UPDATE) and are idempotent:
 * - advance accepts an optional from_status; when the stored status no
 *   longer matches it (double click / concurrent request), the current
 *   state is returned without performing another transition. Without
 *   from_status it transitions from whatever the current stage is,
 *   except voting/ended, which return the current state instead of
 *   creating a second poll/discussion.
 * - publish on an ended election returns the stored result; no second
 *   result post, no repeated group sync.
 * Discussion Started events are dispatched after commit.
 */
class ElectionActionController implements RequestHandlerInterface
{
    use ElectionApiHelper;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->actor($request);
        $election = $this->visibleElection($actor, $this->param($request, 'id'));

        if (! $election) {
            return $this->error('选举不存在。', 404);
        }

        $path = $request->getUri()->getPath();

        if (str_ends_with($path, '/publicity')) {
            return $this->publicity($request, $actor, $election);
        }

        if (str_ends_with($path, '/advance')) {
            return $this->advance($request, $actor, $election);
        }

        return $this->publish($request, $actor, $election);
    }

    protected function requireManager(User $actor): void
    {
        if (! $this->isManager($actor)) {
            throw new PermissionDeniedException();
        }
    }

    /** Publicity board text: manager only, publicity stage only. */
    protected function publicity(ServerRequestInterface $request, User $actor, Election $election): ResponseInterface
    {
        $this->requireManager($actor);

        if ($election->status !== Election::STATUS_PUBLICITY) {
            return $this->error('只有公示期可以填写公示牌。');
        }

        $body = $this->body($request);

        if (! array_key_exists('publicity_text', $body)) {
            return $this->error('公示牌内容不能为空。');
        }

        $election->publicity_text = (string) $body['publicity_text'];
        $election->save();

        return new JsonResponse(['data' => $this->electionArray($election, true, $actor)]);
    }

    protected function advance(ServerRequestInterface $request, User $actor, Election $election): ResponseInterface
    {
        $this->requireManager($actor);

        $body = $this->body($request);
        $fromStatus = isset($body['from_status']) ? (string) $body['from_status'] : null;
        $startedDiscussion = null;

        try {
            $response = Election::query()->getConnection()->transaction(
                function () use ($actor, $election, $fromStatus, &$startedDiscussion): ResponseInterface {
                    $locked = Election::where('id', $election->id)->lockForUpdate()->first() ?? $election;

                    // Idempotent replay: the caller expected a stage that
                    // has already been left behind.
                    if ($fromStatus !== null && $locked->status !== $fromStatus) {
                        return new JsonResponse(['data' => $this->electionArray($locked, true, $actor)]);
                    }

                    if ($locked->status === Election::STATUS_NOMINATION) {
                        $locked->status = Election::STATUS_PUBLICITY;
                        $locked->save();

                        return new JsonResponse(['data' => $this->electionArray($locked, true, $actor)]);
                    }

                    if ($locked->status === Election::STATUS_PUBLICITY) {
                        return $this->startVoting($actor, $locked, $startedDiscussion);
                    }

                    // voting / ended: already advanced; return current
                    // state, never create a second poll or discussion.
                    return new JsonResponse(['data' => $this->electionArray($locked, true, $actor)]);
                }
            );
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        if ($startedDiscussion instanceof Discussion) {
            ElectionService::dispatchStarted($startedDiscussion, $actor);
        }

        return $response;
    }

    /**
     * Runs inside advance()'s transaction with the election row locked.
     * $startedDiscussion is set (by reference) for post-commit dispatch.
     */
    protected function startVoting(User $actor, Election $election, ?Discussion &$startedDiscussion): ResponseInterface
    {
        if ($election->poll_id) {
            // Defensive: a poll already exists for this election.
            $election->status = Election::STATUS_VOTING;
            $election->save();

            return new JsonResponse(['data' => $this->electionArray($election, true, $actor)]);
        }

        $candidates = $election->candidates()->with('nominee')->get();

        if ($candidates->isEmpty()) {
            return $this->error('暂无候选人，无法开始投票。');
        }

        $endDate = $election->vote_ends_at ? new Carbon($election->vote_ends_at) : null;

        if ($endDate === null || $endDate->isPast()) {
            return $this->error('投票截止时间须在未来。');
        }

        if (! ElectionConfig::fofPollsPresent()) {
            return $this->error('FoF Polls 未安装或未启用，无法开始投票。');
        }

        $seatCount = (int) $election->seat_count;
        $maxVotes = max(1, min($seatCount, $candidates->count()));
        $items = [];
        $lines = [];

        foreach ($candidates as $nomination) {
            $name = $this->displayName($nomination->nominee);
            $items[] = ['nominee_id' => (int) $nomination->nominee_id, 'name' => $name];
            $lines[] = '<li>'.htmlspecialchars($name, ENT_QUOTES, 'UTF-8').'</li>';
        }

        $content = '<p>业委会选举投票：'.htmlspecialchars($election->title, ENT_QUOTES, 'UTF-8')
            .'，席位 '.$seatCount.' 名，投票截止 '
            .htmlspecialchars($endDate->format('Y-m-d H:i'), ENT_QUOTES, 'UTF-8')
            .'。候选人：</p><ul>'.implode('', $lines).'</ul>'
            .'<p>业委会投票仅认证住户可投，每户限投一轮（同户成员已投票后，其他成员不能再投），'
            .'每轮最多选 '.$maxVotes.' 名候选人，截止前可改投。投票期间不显示实时票数，结果公布后统一公示。</p>';

        $discussion = ElectionService::createDiscussion(
            $actor,
            '业委会选举投票：'.$election->title,
            $content,
            false,
            false
        );

        [$poll, $optionMap] = ElectionService::createPoll($actor, $discussion, $endDate, $items, $seatCount);

        $election->discussion_id = $discussion->id;
        $election->poll_id = $poll->id;
        $election->poll_option_map = json_encode($optionMap);
        $election->status = Election::STATUS_VOTING;
        $election->save();

        $startedDiscussion = $discussion;

        return new JsonResponse(['data' => $this->electionArray($election, true, $actor)]);
    }

    protected function publish(ServerRequestInterface $request, User $actor, Election $election): ResponseInterface
    {
        $this->requireManager($actor);

        $startedDiscussion = null;

        try {
            $response = Election::query()->getConnection()->transaction(
                function () use ($actor, $election, &$startedDiscussion): ResponseInterface {
                    $locked = Election::where('id', $election->id)->lockForUpdate()->first() ?? $election;

                    // Repeat publication is idempotent: same stored
                    // result, no new post, no group changes.
                    if ($locked->status === Election::STATUS_ENDED) {
                        return new JsonResponse(['data' => $this->electionArray($locked, true, $actor)]);
                    }

                    if ($locked->status !== Election::STATUS_VOTING) {
                        return $this->error('未进入投票期，无法公布结果。');
                    }

                    return $this->publishLocked($actor, $locked, $startedDiscussion);
                }
            );
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        if ($startedDiscussion instanceof Discussion) {
            ElectionService::dispatchStarted($startedDiscussion, $actor);
        }

        return $response;
    }

    /** Runs inside publish()'s transaction with the election row locked. */
    protected function publishLocked(User $actor, Election $election, ?Discussion &$startedDiscussion): ResponseInterface
    {
        if (! class_exists(Poll::class)) {
            return $this->error('FoF Polls 未安装或未启用，无法读取投票结果。');
        }

        $poll = $election->poll_id ? Poll::find((int) $election->poll_id) : null;

        if (! $poll || ! $poll->hasEnded()) {
            return $this->error('投票尚未截止，无法公布结果。');
        }

        // Fail before any side effect if the committee group is missing.
        if (ElectionConfig::committeeGroupId() === null) {
            return $this->error('业委会成员组未找到（名称='.ElectionConfig::committeeGroupName().'），请先创建该用户组或修正设置后再公布。');
        }

        $counts = $this->voteCounts($election);

        $candidates = [];
        foreach ($election->candidates()->with('nominee')->get() as $nomination) {
            $candidates[] = [
                'nominee_id' => (int) $nomination->nominee_id,
                'name' => $this->displayName($nomination->nominee),
                'nominated_at' => $nomination->created_at ? $nomination->created_at->toDateTimeString() : null,
                'nomination_id' => (int) $nomination->id,
            ];
        }

        $ranking = ElectionService::rankCandidates($candidates, $counts, (int) $election->seat_count);
        $winnerIds = array_map(function ($w) { return (int) $w['nominee_id']; }, $ranking['winners']);

        // Turnout by household (one-house-one-vote accounting).
        $voterIds = PollVote::where('poll_id', (int) $election->poll_id)
            ->distinct()->pluck('user_id')->all();
        $turnout = ResidenceMembership::householdTurnout($voterIds);
        $verifiedHouseholds = ResidenceMembership::verifiedHouseholdCount();
        $turnoutPercent = ($verifiedHouseholds !== null && $verifiedHouseholds > 0 && $turnout['voter_households'] !== null)
            ? $turnout['voter_households'] * 100.0 / $verifiedHouseholds
            : null;
        $quorumPercent = ElectionConfig::quorumPercent();
        $quorum = ElectionService::evaluateQuorum($quorumPercent, $turnoutPercent);

        if (! $quorum['met']) {
            return $this->error((string) $quorum['reason']);
        }

        // Vote shares: of participating households (one house, one
        // ballot round) and of total valid votes. Frozen into
        // result_data at publication; the result page/post and the
        // voting-discussion reply all read the same numbers.
        $showShares = ElectionConfig::showResultShares();
        $shares = ElectionService::withShares(
            $ranking['ranked'],
            $turnout['voter_households'],
            $turnout['voter_users']
        );
        $ranked = $shares['ranked'];
        $byNominee = [];
        foreach ($ranked as $row) {
            $byNominee[(int) $row['nominee_id']] = $row;
        }
        $winners = [];
        foreach ($ranking['winners'] as $w) {
            $winners[] = $byNominee[(int) $w['nominee_id']] ?? $w;
        }

        $shareText = function (array $row) use ($showShares, $shares): string {
            if (! $showShares) {
                return '';
            }
            $of = $shares['denominator_kind'] === 'users' ? '占参与人数' : '占参与户';

            return '（'.$of.' '.ElectionService::formatPercent($row['share_percent'] ?? 0)
                .'，占总票 '.ElectionService::formatPercent($row['vote_share_percent'] ?? 0).'）';
        };

        $winnerLines = [];
        foreach ($winners as $w) {
            $winnerLines[] = '<li>'.htmlspecialchars($w['name'], ENT_QUOTES, 'UTF-8')
                .'（'.$w['votes'].' 票）'.$shareText($w).'</li>';
        }

        $rankLines = [];
        foreach ($ranked as $i => $r) {
            $elected = in_array((int) $r['nominee_id'], $winnerIds, true) ? '【当选】' : '';
            $rankLines[] = '<li>第 '.($i + 1).' 名：'.htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8')
                .$elected.'（'.$r['votes'].' 票）'.$shareText($r).'</li>';
        }

        $participation = $turnout['voter_households'] !== null && $verifiedHouseholds !== null
            ? '共 '.$turnout['voter_households'].' 户参与投票，认证户数 '
                .$verifiedHouseholds.' 户，参与率 '.round((float) $turnoutPercent, 2).'%'
                .($quorumPercent > 0 ? '（参与率门槛 '.$quorumPercent.'%，已达到）' : '（未设置参与率门槛）')
            : '共 '.$turnout['voter_users'].' 名住户参与投票（房屋成员表不可用，参与率按户无法计算）';

        $content = '<p>业委会选举结果公示：'.htmlspecialchars($election->title, ENT_QUOTES, 'UTF-8')
            .'，席位 '.(int) $election->seat_count.' 名。</p>'
            .'<p>参与情况：'.$participation.'；总有效票 '.$shares['total_votes'].' 票。</p>'
            .'<p>当选名单：</p><ul>'.implode('', $winnerLines).'</ul>'
            .'<p>全部候选人得票：</p><ul>'.implode('', $rankLines).'</ul>';

        if ($turnout['duplicate_households'] > 0) {
            $content .= '<p>说明：检测到 '.$turnout['duplicate_households']
                .' 户有多名成员投票（可能为同时投票），参与户数与得票均已按户去重'
                .'（同户只计最早投票成员的一轮）。</p>';
        }

        if ($turnout['unverified_voters'] > 0) {
            $content .= '<p>说明：另有 '.$turnout['unverified_voters']
                .' 名投票者无有效房屋认证，其票未计入得票。</p>';
        }

        $content .= '<p>计票规则：每户限投一轮，每轮最多选 '.max(1, min((int) $election->seat_count, count($candidates)))
            .' 名；得票相同者按提名先后排序'
            .($ranking['tie_at_cutoff'] ? '，本次第 '.(int) $election->seat_count.' 名出现平票，已按最早提名者优先确定当选' : '')
            .($showShares ? '；占比中「占参与户」为得票户数占参与投票户数的比例，「占总票」为占全部有效票的比例' : '')
            .'。</p>';

        $resultNote = ElectionConfig::resultNote();
        if ($resultNote !== '') {
            $content .= '<p>'.htmlspecialchars($resultNote, ENT_QUOTES, 'UTF-8').'</p>';
        }

        $content .= '<p><a href="/elections/'.(int) $election->id.'">选举结果页</a>'
            .' · <a href="/d/'.(int) $election->discussion_id.'">投票帖</a></p>';

        $resultDiscussion = ElectionService::createDiscussion(
            $actor,
            '业委会选举结果公示：'.$election->title,
            $content,
            ElectionConfig::resultPostSticky(),
            false
        );

        // Result summary inside the voting discussion itself, so
        // voters landing on the ballot post see the outcome and the
        // participating-household count without hunting for the
        // result post. Same transaction: publish stays atomic and
        // idempotent (a repeat publish adds no second reply).
        if (ElectionConfig::postResultToVotingDiscussion() && $election->discussion_id) {
            $votingDiscussion = Discussion::find((int) $election->discussion_id);

            if ($votingDiscussion) {
                $reply = '<p>投票已结束，结果已公示。</p>'
                    .'<p>参与情况：'.$participation.'；总有效票 '.$shares['total_votes'].' 票。</p>'
                    .'<p>当选名单：</p><ul>'.implode('', $winnerLines).'</ul>'
                    .'<p><a href="/d/'.(int) $resultDiscussion->id.'">结果公示帖</a>'
                    .' · <a href="/elections/'.(int) $election->id.'">选举结果页</a></p>';
                ElectionService::addReply($votingDiscussion, $actor, $reply);
            }
        }

        $sync = ElectionService::syncCommitteeGroup($winnerIds);

        $resultData = [
            'winners' => $winners,
            'ranked' => $ranked,
            'tie_at_cutoff' => $ranking['tie_at_cutoff'],
            'tie_rule' => 'votes desc, then earliest nomination (created_at, id)',
            'total_votes' => $shares['total_votes'],
            'participating_households' => $turnout['voter_households'],
            'participating_users' => $turnout['voter_users'],
            'share_denominator' => $shares['denominator'],
            'share_denominator_kind' => $shares['denominator_kind'],
            'turnout' => array_merge($turnout, [
                'verified_households' => $verifiedHouseholds,
                'turnout_percent' => $turnoutPercent !== null ? round($turnoutPercent, 2) : null,
                'quorum_percent' => $quorumPercent,
                'quorum_met' => $quorum['met'],
            ]),
            'published_at' => Carbon::now()->toDateTimeString(),
            'discussion_id' => (int) $election->discussion_id,
            'result_discussion_id' => (int) $resultDiscussion->id,
            'poll_id' => (int) $election->poll_id,
            'group_sync' => $sync,
        ];

        $election->result_discussion_id = $resultDiscussion->id;
        $election->result_data = json_encode($resultData);
        $election->status = Election::STATUS_ENDED;
        $election->save();

        $startedDiscussion = $resultDiscussion;

        $data = $this->electionArray($election, true, $actor);
        $data['publish'] = $resultData;

        return new JsonResponse(['data' => $data]);
    }
}
