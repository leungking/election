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
    private static bool $hasExpiresAt = false;
    private static bool $hasRole = false;

    public static function resetCache(): void
    {
        self::$detected = false;
        self::$table = null;
        self::$residenceColumn = null;
        self::$hasStatus = false;
        self::$hasDeletedAt = false;
        self::$hasExpiresAt = false;
        self::$hasRole = false;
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
                        self::$hasExpiresAt = $schema->hasColumn($candidate, 'expires_at');
                        self::$hasRole = $schema->hasColumn($candidate, 'role');

                        return;
                    }
                }
            }
        } catch (\Throwable $e) {
            self::$table = null;
        }
    }

    /**
     * Base query over active memberships, or null when unavailable.
     * Active means status='active' (when the column exists), not
     * soft-deleted, and not past expires_at (when that column
     * exists): an expired tenant membership confers no eligibility.
     * $ignoreExpiry is only for accounting votes already cast
     * (household dedupe at publish time), never for eligibility.
     */
    private static function query(bool $ignoreExpiry = false): ?\Illuminate\Database\Query\Builder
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

        if (self::$hasExpiresAt && ! $ignoreExpiry) {
            $query->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', date('Y-m-d H:i:s'));
            });
        }

        return $query;
    }

    /**
     * @param int[] $userIds
     * @return array<int, int[]> user_id => residence ids (status
     *         active; expiry ignored only when $ignoreExpiry)
     */
    public static function membershipMap(array $userIds, bool $ignoreExpiry = false): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $map = array_fill_keys($userIds, []);
        $query = self::query($ignoreExpiry);

        if ($query === null || $userIds === []) {
            return $map;
        }

        $rows = $query->whereIn('user_id', $userIds)
            ->select(['user_id', self::$residenceColumn.' as residence_id'])
            ->get();

        foreach ($rows as $row) {
            $map[(int) $row->user_id][] = (int) $row->residence_id;
        }

        foreach ($map as $userId => $residenceIds) {
            $map[$userId] = array_values(array_unique($residenceIds));
        }

        return $map;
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

    /**
     * Residence ids where the user is an OWNER. Committee voting
     * right belongs to owners; resident-code members (family/tenant)
     * have none. Without a role column this degrades to all active
     * memberships (legacy tables).
     *
     * @return int[]
     */
    public static function ownerResidenceIdsForUser(int $userId): array
    {
        $query = self::query();

        if ($query === null) {
            return [];
        }
        if (self::$hasRole) {
            $query->where('role', 'owner');
        }

        return array_map('intval', $query->where('user_id', $userId)
            ->pluck(self::$residenceColumn)->all());
    }

    public static function isOwner(int $userId): bool
    {
        return self::ownerResidenceIdsForUser($userId) !== [];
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

    /**
     * @return int[] other user ids sharing a residence with $userId.
     * With $ignoreExpiry, co-members whose membership has since
     * expired still count (their already-cast vote still represents
     * the household).
     */
    public static function coMemberIds(int $userId, bool $ignoreExpiry = false): array
    {
        $residenceIds = self::residenceIdsForUser($userId);
        $query = self::query($ignoreExpiry);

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
        $query = self::query(true); // votes already cast: expiry after voting does not erase the household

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
