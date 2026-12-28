<?php
namespace Hooey\Election\Listener;
use FoF\Polls\Events\PollVotesChanged;
use FoF\Polls\PollVote;
use Hooey\Election\Election;
use Hooey\Election\ResidenceMembership;
class ReplaceHouseholdVote {
 public function handle(PollVotesChanged $event): void {
  if (!Election::where('poll_id',(int)$event->poll->id)->exists()) return;
  if ($event->votedOptionIds->isEmpty()) return;
  $coMembers = ResidenceMembership::coMemberIds((int)$event->actor->id, true);
  if ($coMembers) PollVote::where('poll_id',(int)$event->poll->id)->whereIn('user_id',$coMembers)->delete();
 }
}
