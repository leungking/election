<?php

// Plain-PHP tests for the pure election logic (ranking/tie-break, date
// order, quorum). ElectionService's FoF/core type hints are only loaded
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

if ($failures > 0) {
    fwrite(STDERR, "$failures failure(s)\n");
    exit(1);
}

echo "All election logic tests passed.\n";
