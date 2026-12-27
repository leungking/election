<?php

// Plain-PHP tests for the pure election logic (ranking/tie-break, date
// order, quorum, vote shares / result backfill). ElectionService's FoF/core type hints are only loaded
// when those methods are called, so this runs without Flarum:
//   php tests/run.php

require __DIR__.'/../src/ElectionService.php';

use Hooey\Election\ElectionService;

$failures = 0;

function check(string $label, mixed $actual, mixed $expected): void
{
    global $failures;

    if ($actual !== $expected) {
        $failures++;
        fwrite(STDERR, "FAIL: $label — expected ".var_export($expected, true).", got ".var_export($actual, true)."\n");
    } else {
        echo "ok: $label\n";
    }
}

$candidates = [
    ['nominee_id' => 11, 'name' => '甲', 'nominated_at' => '2026-12-01 10:00:00', 'nomination_id' => 1],
    ['nominee_id' => 12, 'name' => '乙', 'nominated_at' => '2026-12-01 09:00:00', 'nomination_id' => 2],
    ['nominee_id' => 13, 'name' => '丙', 'nominated_at' => '2026-12-01 11:00:00', 'nomination_id' => 3],
];

$ranking = ElectionService::rankCandidates($candidates, [11 => 5, 12 => 5, 13 => 3], 2);
check('tie broken by earliest nomination', array_column($ranking['ranked'], 'nominee_id'), [12, 11, 13]);
check('winners are top seats', array_column($ranking['winners'], 'nominee_id'), [12, 11]);
check('no tie at cutoff when votes differ', $ranking['tie_at_cutoff'], false);

$tie = ElectionService::rankCandidates($candidates, [11 => 5, 12 => 3, 13 => 3], 2);
check('tie at cutoff detected', $tie['tie_at_cutoff'], true);
check('cutoff tie goes to earlier nomination', array_column($tie['winners'], 'nominee_id'), [11, 12]);

$zero = ElectionService::rankCandidates($candidates, [], 5);
check('missing counts read as zero, seats capped by candidates', count($zero['winners']), 3);

check('valid date order', ElectionService::validateDateOrder(100, 200, 300), null);
check('nomination after publicity rejected', ElectionService::validateDateOrder(250, 200, 300) !== null, true);
check('publicity after vote rejected', ElectionService::validateDateOrder(100, 350, 300) !== null, true);
check('nomination after vote rejected', ElectionService::validateDateOrder(350, null, 300) !== null, true);
check('equal deadlines rejected', ElectionService::validateDateOrder(200, 200, 300) !== null, true);
check('optional dates may be null', ElectionService::validateDateOrder(null, null, 300), null);

check('quorum off always met', ElectionService::evaluateQuorum(0, null)['met'], true);
check('quorum met', ElectionService::evaluateQuorum(50, 50.0)['met'], true);
check('quorum not met', ElectionService::evaluateQuorum(50, 49.9)['met'], false);
check('quorum unknown turnout blocked', ElectionService::evaluateQuorum(50, null)['met'], false);

// --- vote shares / result publicity ---
$shares = ElectionService::withShares($ranking['ranked'], 8, 9);
check('total votes summed', $shares['total_votes'], 13);
check('share denominator is participating households', [$shares['denominator'], $shares['denominator_kind']], [8, 'households']);
check('share of participating households', array_column($shares['ranked'], 'share_percent'), [62.5, 62.5, 37.5]);
check('share of total votes', array_column($shares['ranked'], 'vote_share_percent'), [38.5, 38.5, 23.1]);

$byUsers = ElectionService::withShares($ranking['ranked'], null, 10);
check('households unknown falls back to participating users', [$byUsers['denominator'], $byUsers['denominator_kind']], [10, 'users']);
check('user-based share', $byUsers['ranked'][0]['share_percent'], 50.0);

$zeroTurnout = ElectionService::withShares([['nominee_id' => 1, 'name' => '甲', 'votes' => 0]], 0, 0);
check('zero turnout share is 0 not NaN', [$zeroTurnout['ranked'][0]['share_percent'], $zeroTurnout['ranked'][0]['vote_share_percent'], $zeroTurnout['denominator']], [0.0, 0.0, null]);

// Old stored result (no shares) is backfilled on read; frozen shares stay.
$legacy = ElectionService::enrichResult([
    'winners' => [['nominee_id' => 12, 'name' => '乙', 'votes' => 5]],
    'ranked' => $ranking['ranked'],
    'turnout' => ['voter_households' => 8, 'voter_users' => 9, 'verified_households' => 20, 'turnout_percent' => 40.0],
]);
check('legacy result shares backfilled', $legacy['ranked'][0]['share_percent'], 62.5);
check('legacy winner share backfilled', $legacy['winners'][0]['share_percent'], 62.5);
check('legacy totals backfilled', [$legacy['total_votes'], $legacy['participating_households']], [13, 8]);

$frozen = ElectionService::enrichResult([
    'ranked' => [['nominee_id' => 12, 'name' => '乙', 'votes' => 5, 'share_percent' => 99.9, 'vote_share_percent' => 88.8]],
    'turnout' => ['voter_households' => 8, 'voter_users' => 9],
]);
check('frozen shares not recomputed', $frozen['ranked'][0]['share_percent'], 99.9);

check('percent formatting', [ElectionService::formatPercent(62.5), ElectionService::formatPercent(50.0), ElectionService::formatPercent(0)], ['62.5%', '50%', '0%']);

if ($failures > 0) {
    fwrite(STDERR, "$failures failure(s)\n");
    exit(1);
}

echo "All election logic tests passed.\n";
