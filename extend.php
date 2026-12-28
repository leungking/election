<?php

use Flarum\Extend;
use FoF\Polls\Poll;
use Hooey\Election\Access\ElectionPollPolicy;
use Hooey\Election\Api\Controllers\ElectionActionController;
use Hooey\Election\Api\Controllers\ElectionController;
use Hooey\Election\Api\Controllers\ElectionNominationController;
use Hooey\Election\Api\Controllers\ElectionSelfCheckController;
use FoF\Polls\Events\PollVotesChanged;
use Hooey\Election\Listener\ReplaceHouseholdVote;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->route('/elections', 'hooey.elections')
        ->route('/elections/{id}', 'hooey.election'),

    new Extend\Locales(__DIR__.'/locale'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),

    // Tag/group IDs are resolved from these settings (slug/name based,
    // numeric override optional) — see ElectionConfig. No site-specific
    // numeric IDs are hardcoded anywhere in this extension.
    (new Extend\Settings())
        ->default('hooey-election.committee_tag_slug', 'hoa_election')
        ->default('hooey-election.committee_tag_id', 0)
        ->default('hooey-election.resident_group_id', 0)
        ->default('hooey-election.resident_group_name', '认证住户')
        ->default('hooey-election.committee_group_id', 0)
        ->default('hooey-election.committee_group_name', '业委会成员')
        ->default('hooey-election.quorum_percent', 0)
        ->default('hooey-election.residence_membership_table', '')
        ->default('hooey-election.show_result_shares', 1)
        ->default('hooey-election.post_result_to_voting_discussion', 1)
        ->default('hooey-election.result_post_sticky', 1)
        ->default('hooey-election.result_note', '')
        ->serializeToForum('hooeyElectionCommitteeTagSlug', 'hooey-election.committee_tag_slug', 'strval')
        ->serializeToForum('hooeyElectionQuorumPercent', 'hooey-election.quorum_percent', 'floatval'),

    // One-house-one-vote + hide live counts on election polls, layered
    // over FoF Polls' own PollPolicy (DENY wins in the Gate).
    (new Extend\Event())->listen(PollVotesChanged::class, ReplaceHouseholdVote::class),
    (new Extend\Policy())
        ->modelPolicy(Poll::class, ElectionPollPolicy::class),

    (new Extend\Routes('api'))
        ->get('/hooey/elections', 'hooey.elections.index', ElectionController::class)
        ->post('/hooey/elections', 'hooey.elections.store', ElectionController::class)
        ->get('/hooey/elections/{id}', 'hooey.elections.show', ElectionController::class)
        ->post('/hooey/elections/{id}/nominations', 'hooey.elections.nominations.store', ElectionNominationController::class)
        ->post('/hooey/elections/{id}/nominations/{nid}/remove', 'hooey.elections.nominations.remove', ElectionNominationController::class)
        ->post('/hooey/elections/{id}/publicity', 'hooey.elections.publicity', ElectionActionController::class)
        ->post('/hooey/elections/{id}/advance', 'hooey.elections.advance', ElectionActionController::class)
        ->post('/hooey/elections/{id}/publish', 'hooey.elections.publish', ElectionActionController::class)
        ->get('/hooey/admin/election/self-check', 'hooey.admin.election.self-check', ElectionSelfCheckController::class),
    // Migrations in this extension's migrations/ directory are picked up
    // automatically by Flarum 2.x (Extension::hasMigrations); no extender
    // exists for them.
];
