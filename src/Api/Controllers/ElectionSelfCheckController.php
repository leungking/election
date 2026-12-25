<?php

namespace Hooey\Election\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\Election\ElectionConfig;
use Hooey\Election\ResidenceMembership;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /hooey/admin/election/self-check — admin only. Reports the
 * resolved tag/group IDs, FoF Polls presence, the detected residence
 * membership table and warnings for anything missing, so ID drift is
 * visible instead of silently breaking eligibility.
 */
class ElectionSelfCheckController implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        if (! ElectionConfig::isActiveUser($actor) || ! $actor->isAdmin()) {
            throw new PermissionDeniedException();
        }

        $resolved = ElectionConfig::resolved();
        $resolved['verified_households'] = ResidenceMembership::verifiedHouseholdCount();

        return new JsonResponse(['data' => $resolved]);
    }
}
