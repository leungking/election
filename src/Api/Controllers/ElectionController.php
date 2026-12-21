<?php

namespace Hooey\Election\Api\Controllers;

use Carbon\Carbon;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Hooey\Election\Election;
use Hooey\Election\ElectionService;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class ElectionController implements RequestHandlerInterface
{
    use ElectionApiHelper;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->actor($request);
        $method = strtoupper($request->getMethod());

        if (! $this->canViewCommittee($actor)) {
            throw new PermissionDeniedException();
        }

        if ($method === 'POST') {
            return $this->store($request, $actor);
        }

        $id = $this->param($request, 'id');

        if ($id !== null) {
            $election = $this->visibleElection($actor, $id);

            if (! $election) {
                return $this->error('选举不存在。', 404);
            }

            return new JsonResponse(['data' => $this->electionArray($election, true, $actor)]);
        }

        $elections = Election::orderBy('id', 'desc')->get()->map(function (Election $e) use ($actor) {
            return $this->electionArray($e, false, $actor);
        })->all();

        return new JsonResponse([
            'data' => $elections,
            // Capability flags even when the list is empty, so the
            // frontend never has to guess from group IDs.
            'meta' => $this->actorFlags($actor),
        ]);
    }

    protected function store(ServerRequestInterface $request, User $actor): ResponseInterface
    {
        if (! $this->isManager($actor)) {
            throw new PermissionDeniedException();
        }

        $body = $this->body($request);
        $title = trim((string) ($body['title'] ?? ''));

        if ($title === '' || mb_strlen($title) > 200) {
            return $this->error('选举标题不能为空且不超过 200 字。');
        }

        $seatCount = (int) ($body['seat_count'] ?? 0);

        if ($seatCount < 1 || $seatCount > 100) {
            return $this->error('席位数须为 1–100 的整数。');
        }

        $voteEndsAt = $this->parseDateTime($body['vote_ends_at'] ?? null);

        if ($voteEndsAt === null) {
            return $this->error('投票截止时间格式无效。');
        }

        if ($voteEndsAt->isPast()) {
            return $this->error('投票截止时间须在未来。');
        }

        // Optional stage dates: when supplied they must parse and obey
        // nomination < publicity < vote (previously invalid values were
        // silently dropped and order was never checked).
        $nominationEndsAt = null;
        $publicityEndsAt = null;

        if (isset($body['nomination_ends_at']) && $body['nomination_ends_at'] !== null && $body['nomination_ends_at'] !== '') {
            $nominationEndsAt = $this->parseDateTime($body['nomination_ends_at']);

            if ($nominationEndsAt === null) {
                return $this->error('提名截止时间格式无效。');
            }
        }

        if (isset($body['publicity_ends_at']) && $body['publicity_ends_at'] !== null && $body['publicity_ends_at'] !== '') {
            $publicityEndsAt = $this->parseDateTime($body['publicity_ends_at']);

            if ($publicityEndsAt === null) {
                return $this->error('公示截止时间格式无效。');
            }
        }

        $orderError = ElectionService::validateDateOrder(
            $nominationEndsAt?->getTimestamp(),
            $publicityEndsAt?->getTimestamp(),
            $voteEndsAt->getTimestamp()
        );

        if ($orderError !== null) {
            return $this->error($orderError);
        }

        $election = new Election();
        $election->title = $title;
        $election->seat_count = $seatCount;
        $election->status = Election::STATUS_NOMINATION;
        $election->nomination_ends_at = $nominationEndsAt;
        $election->publicity_ends_at = $publicityEndsAt;
        $election->vote_ends_at = $voteEndsAt;
        $election->created_by = $actor->id;
        $election->save();

        return new JsonResponse(['data' => $this->electionArray($election, true, $actor)], 201);
    }

    protected function parseDateTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return new Carbon((string) $value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
