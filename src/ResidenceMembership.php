<?php

namespace Hooey\Election;

use Illuminate\Database\ConnectionInterface;

/**
 * Read-only access to the residences plugin's membership table, used for
 * nominee is_verified, one-house-one-vote and turnout-by-household.
 *
 * The table is not assumed: a setting (hooey-election.
 * residence_membership_table) may name it explicitly, otherwise a list of
 * candidate names is probed with the schema builder. A usable table must
 * have user_id plus residence_id (or house_id). If a status column
 * exists only status='active' rows count (the residences batch adds that
 * column with default 'active'); a deleted_at column, when present, must
 * be null. When no table is found every query degrades to "unknown"
 * (empty/false) and the admin self-check reports a warning — it never
 * fabricates a verified flag.
 */
class ResidenceMembership
{
    /** @var string[] */
    private const CANDIDATE_TABLES = [
        'hooey_residence_members',
        'hooey_residence_memberships',
        'hooey_residences_members',
        'hooey_residence_users',
        'residence_members',
        'residence_memberships',
        'residence_users',
        'residence_user',
        'hooey_user_residences',
        'user_residences',
        'hooey_household_members',
        'household_members',
    ];

    /** @var string[] */
    private const RESIDENCE_COLUMNS = ['residence_id', 'house_id', 'home_id'];

    private static bool $detected = false;
    private static ?string $table = null;
    private static ?string $residenceColumn = null;
    private static bool $hasStatus = false;
    private static bool $hasDeletedAt = false;

    public static function resetCache(): void
    {
        self::$detected = false;
        self::$table = null;
        self::$residenceColumn = null;
        self::$hasStatus = false;
        self::$hasDeletedAt = false;
    }

    private static function connection(): ConnectionInterface
    {
        return Election::query()->getConnection();
    }

    public static function table(): ?string
    {
        self::detect();

        return self::$table;
    }

    private static function detect(): void
    {
        if (self::$detected) {
            return;
        }

        self::$detected = true;

        try {
            $schema = self::connection()->getSchemaBuilder();
            $configured = trim((string) ElectionConfig::setting('residence_membership_table', ''));
            $candidates = $configured !== '' ? [$configured] : self::CANDIDATE_TABLES;

            foreach ($candidates as $candidate) {
                // Table names come from settings/code only; still restrict
                // to a plain identifier before handing it to the builder.
                if (! preg_match('/^[A-Za-z0-9_]+$/', $candidate)) {
                    continue;
                }

                if (! $schema->hasTable($candidate) || ! $schema->hasColumn($candidate, 'user_id')) {
                    continue;
                }

                foreach (self::RESIDENCE_COLUMNS as $column) {
                    if ($schema->hasColumn($candidate, $column)) {
                        self::$table = $candidate;
                        self::$residenceColumn = $column;
                        self::$hasStatus = $schema->hasColumn($candidate, 'status');
                        self::$hasDeletedAt = $schema->hasColumn($candidate, 'deleted_at');

                        return;
                    }
                }
            }
        } catch (\Throwable $e) {
            self::$table = null;
        }
    }

    /** Base query over active memberships, or null when unavailable. */
    private static function query(): ?\Illuminate\Database\Query\Builder
    {
        self::detect();

        if (self::$table === null) {
            return null;
        }

        $query = self::connection()->table(self::$table);

        if (self::$hasStatus) {
            $query->where('status', 'active');
        }

        if (self::$hasDeletedAt) {
            $query->whereNull('deleted_at');
        }

        return $query;
    }

    public static function isVerified(int $userId): bool
    {
        $query = self::query();

        return $query !== null && $query->where('user_id', $userId)->exists();
    }

    /**
     * @param int[] $userIds
     * @return array<int, bool> user_id => verified
     */
    public static function verifiedMap(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $map = array_fill_keys($userIds, false);
        $query = self::query();

        if ($query === null || $userIds === []) {
            return $map;
        }

        foreach ($query->whereIn('user_id', $userIds)->pluck('user_id')->all() as $id) {
            $map[(int) $id] = true;
        }

        return $map;
    }

    /** @return int[] residence ids the user actively belongs to */
    public static function residenceIdsForUser(int $userId): array
    {
        $query = self::query();

        if ($query === null) {
            return [];
        }

        return array_map('intval', $query->where('user_id', $userId)
            ->pluck(self::$residenceColumn)->all());
    }

    /** @return int[] other user ids sharing an active residence with $userId */
    public static function coMemberIds(int $userId): array
    {
        $residenceIds = self::residenceIdsForUser($userId);
        $query = self::query();

        if ($query === null || $residenceIds === []) {
            return [];
        }

        return array_map('intval', $query->whereIn(self::$residenceColumn, $residenceIds)
            ->where('user_id', '!=', $userId)
            ->distinct()
            ->pluck('user_id')->all());
    }

    /** Distinct households with at least one active member; null if unknown. */
    public static function verifiedHouseholdCount(): ?int
    {
        $query = self::query();

        if ($query === null) {
            return null;
        }

        return $query->distinct()->pluck(self::$residenceColumn)->count();
    }

    /**
     * Household turnout for a set of voter user ids.
     *
     * @param int[] $voterIds distinct voter user ids
     * @return array{voter_users:int, voter_households:?int, duplicate_households:int, unverified_voters:int}
     *         voter_households is null when the membership table is unknown.
     */
    public static function householdTurnout(array $voterIds): array
    {
        $voterIds = array_values(array_unique(array_map('intval', $voterIds)));
        $query = self::query();

        if ($query === null) {
            return [
                'voter_users' => count($voterIds),
                'voter_households' => null,
                'duplicate_households' => 0,
                'unverified_voters' => count($voterIds),
            ];
        }

        if ($voterIds === []) {
            return [
                'voter_users' => 0,
                'voter_households' => 0,
                'duplicate_households' => 0,
                'unverified_voters' => 0,
            ];
        }

        $rows = $query->whereIn('user_id', $voterIds)
            ->select(['user_id', self::$residenceColumn.' as residence_id'])
            ->get();

        $usersByHousehold = [];
        $verifiedVoters = [];

        foreach ($rows as $row) {
            $usersByHousehold[(int) $row->residence_id][(int) $row->user_id] = true;
            $verifiedVoters[(int) $row->user_id] = true;
        }

        $duplicates = 0;

        foreach ($usersByHousehold as $users) {
            if (count($users) > 1) {
                $duplicates++;
            }
        }

        return [
            'voter_users' => count($voterIds),
            'voter_households' => count($usersByHousehold),
            'duplicate_households' => $duplicates,
            'unverified_voters' => count($voterIds) - count($verifiedVoters),
        ];
    }
}
