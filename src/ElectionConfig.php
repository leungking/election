<?php

namespace Hooey\Election;

use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;

/**
 * Resolves the site-specific tag/group IDs from settings, never from
 * hardcoded numeric IDs (the old-site IDs 7/6/7 drifted from the live
 * forum and silently broke eligibility for non-admins).
 *
 * Settings (Extend\Settings defaults in extend.php):
 * - hooey-election.committee_tag_slug   (default hoa_election)
 * - hooey-election.committee_tag_id     (0 = resolve by slug)
 * - hooey-election.resident_group_id    (0 = resolve by name)
 * - hooey-election.resident_group_name  (default 认证住户)
 * - hooey-election.committee_group_id   (0 = resolve by name)
 * - hooey-election.committee_group_name (default 业委会成员)
 * - hooey-election.quorum_percent       (0 = quorum off)
 * - hooey-election.residence_membership_table ('' = auto-detect)
 * - hooey-election.show_result_shares          (1 = show vote shares)
 * - hooey-election.post_result_to_voting_discussion (1 = reply in voting post)
 * - hooey-election.result_post_sticky          (1 = pin the result post)
 * - hooey-election.result_note                 ('' = extra publicity note)
 *
 * Group lookup matches name_singular OR name_plural, so the group may be
 * created with either field carrying the Chinese name.
 */
class ElectionConfig
{
    /** Admin / Guest: never a resident or committee group. */
    public const UNSAFE_GROUP_IDS = [1, 2];

    public static function isUnsafeGroupId(?int $groupId): bool
    {
        return $groupId !== null && in_array($groupId, self::UNSAFE_GROUP_IDS, true);
    }

    /**
     * Active account: logged in, email confirmed, not suspended
     * (suspended_until only exists with flarum/suspend installed).
     */
    public static function isActiveUser(User $actor): bool
    {
        if ($actor->isGuest() || ! (bool) $actor->getAttribute('is_email_confirmed')) {
            return false;
        }

        $suspendedUntil = $actor->getAttribute('suspended_until');

        if ($suspendedUntil !== null && $suspendedUntil !== '') {
            $until = $suspendedUntil instanceof \DateTimeInterface
                ? $suspendedUntil->getTimestamp()
                : strtotime((string) $suspendedUntil);

            if ($until !== false && $until > time()) {
                return false;
            }
        }

        return true;
    }

    /** @var array<string, mixed>|null per-request cache */
    private static ?array $cache = null;

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    public static function settings(): SettingsRepositoryInterface
    {
        return resolve(SettingsRepositoryInterface::class);
    }

    public static function setting(string $key, mixed $default = null): mixed
    {
        $value = self::settings()->get('hooey-election.'.$key, $default);

        return $value === null || $value === '' ? $default : $value;
    }

    public static function committeeTagSlug(): string
    {
        return trim((string) self::setting('committee_tag_slug', 'hoa_election'));
    }

    public static function committeeTag(): ?Tag
    {
        return self::cached('tag', function (): ?Tag {
            $override = (int) self::setting('committee_tag_id', 0);

            if ($override > 0) {
                return Tag::where('id', $override)->first();
            }

            $slug = self::committeeTagSlug();

            return $slug !== '' ? Tag::where('slug', $slug)->first() : null;
        });
    }

    public static function committeeTagId(): ?int
    {
        $tag = self::committeeTag();

        return $tag ? (int) $tag->id : null;
    }

    public static function groupIdByName(string $name): ?int
    {
        $name = trim($name);

        if ($name === '') {
            return null;
        }

        $group = Group::where('name_singular', $name)
            ->orWhere('name_plural', $name)
            ->orderBy('id')
            ->first();

        if (! $group || self::isUnsafeGroupId((int) $group->id)) {
            return null;
        }

        return (int) $group->id;
    }

    public static function residentGroupName(): string
    {
        return trim((string) self::setting('resident_group_name', '认证住户'));
    }

    public static function committeeGroupName(): string
    {
        return trim((string) self::setting('committee_group_name', '业委会成员'));
    }

    public static function residentGroupId(): ?int
    {
        return self::cached('resident_group_id', function (): ?int {
            $override = (int) self::setting('resident_group_id', 0);

            // Admin/Guest overrides are rejected outright (and
            // reported by the self-check); resolution then falls
            // back to the configured group name.
            if ($override > 0 && ! self::isUnsafeGroupId($override)) {
                return Group::where('id', $override)->exists() ? $override : null;
            }

            return self::groupIdByName(self::residentGroupName());
        });
    }

    public static function committeeGroupId(): ?int
    {
        return self::cached('committee_group_id', function (): ?int {
            $override = (int) self::setting('committee_group_id', 0);

            // Admin/Guest overrides are rejected outright (and
            // reported by the self-check); resolution then falls
            // back to the configured group name.
            if ($override > 0 && ! self::isUnsafeGroupId($override)) {
                return Group::where('id', $override)->exists() ? $override : null;
            }

            return self::groupIdByName(self::committeeGroupName());
        });
    }

    /** Quorum as a percent of verified households; 0 disables the gate. */
    public static function quorumPercent(): float
    {
        $value = (float) self::setting('quorum_percent', 0);

        return max(0.0, min(100.0, $value));
    }


    /** Boolean setting stored as 1/0/'true'/'false' by the admin UI. */
    public static function boolSetting(string $key, bool $default): bool
    {
        $value = self::setting($key, $default ? 1 : 0);

        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /** Show each candidate's vote share on the result page/post. */
    public static function showResultShares(): bool
    {
        return self::boolSetting('show_result_shares', true);
    }

    /** Reply with the result summary inside the voting discussion. */
    public static function postResultToVotingDiscussion(): bool
    {
        return self::boolSetting('post_result_to_voting_discussion', true);
    }

    /** Pin (sticky) the result publicity discussion. */
    public static function resultPostSticky(): bool
    {
        return self::boolSetting('result_post_sticky', true);
    }

    /** Extra note appended to the result post/page ('' = none). */
    public static function resultNote(): string
    {
        return trim((string) self::setting('result_note', ''));
    }

    /** @return int[] */
    public static function actorGroupIds(User $actor): array
    {
        $ids = array_map('intval', $actor->groups->pluck('id')->all());

        // Every registered user implicitly belongs to the Member group,
        // even when it is not in the pivot table.
        if (! $actor->isGuest() && defined(Group::class.'::MEMBER_ID')) {
            $ids[] = (int) Group::MEMBER_ID;
        }

        return array_values(array_unique($ids));
    }

    public static function isManager(User $actor): bool
    {
        if (! self::isActiveUser($actor)) {
            return false;
        }

        if ($actor->isAdmin()) {
            return true;
        }

        $groupId = self::committeeGroupId();

        return $groupId !== null && in_array($groupId, self::actorGroupIds($actor), true);
    }

    /**
     * Resident = active account holding an active (not revoked, not
     * expired) residence membership. Group membership alone is NOT
     * enough when the membership table is detectable: a resident
     * whose certification expired or was revoked keeps the group
     * until sync runs, and must not nominate or vote meanwhile.
     * Only when no membership table can be detected does the
     * resolved resident group decide (self-check warns then).
     */
    public static function isResident(User $actor): bool
    {
        if (! self::isActiveUser($actor)) {
            return false;
        }

        if (ResidenceMembership::table() !== null) {
            return ResidenceMembership::isVerified((int) $actor->id);
        }

        $groupId = self::residentGroupId();

        return $groupId !== null && in_array($groupId, self::actorGroupIds($actor), true);
    }

    public static function fofPollsPresent(): bool
    {
        if (! class_exists(\FoF\Polls\Poll::class)) {
            return false;
        }

        $enabled = self::settings()->get('extensions_enabled');
        $list = is_string($enabled) ? json_decode($enabled, true) : $enabled;

        // If the setting cannot be read, class presence is the best signal.
        return ! is_array($list) || in_array('fof-polls', $list, true);
    }

    /** Resolved configuration + warnings, for the admin self-check. */
    public static function resolved(): array
    {
        $tag = self::committeeTag();
        $residentGroupId = self::residentGroupId();
        $committeeGroupId = self::committeeGroupId();
        $membershipTable = ResidenceMembership::table();
        $fofPolls = self::fofPollsPresent();

        $warnings = [];

        if (! $tag) {
            $warnings[] = '业委会标签未找到（slug='.self::committeeTagSlug().'，id 覆盖='.(int) self::setting('committee_tag_id', 0).'）：选举帖无法打标签，开始投票/公布结果会被拒绝。';
        }

        if ($tag && ! Permission::where('permission', 'tag'.$tag->id.'.viewForum')->exists()) {
            $warnings[] = '业委会标签没有任何 viewForum 授权：除管理员外无人能打开选举页面，请在标签权限中给认证住户等组授权查看。';
        }

        foreach (['resident_group_id' => '认证住户组', 'committee_group_id' => '业委会成员组'] as $key => $label) {
            $configured = (int) self::setting($key, 0);
            if (self::isUnsafeGroupId($configured)) {
                $warnings[] = $label.'设置 hooey-election.'.$key.'='.$configured
                    .' 是 Admin/Guest 组，已拒绝该设置并改按组名解析；请修正后台设置。';
            }
        }

        if ($residentGroupId !== null && $residentGroupId === $committeeGroupId) {
            $warnings[] = '认证住户组与业委会成员组解析为同一组（id='.$residentGroupId
                .'）：全体认证住户都将能推进选举，请检查组设置。';
        }

        if ($residentGroupId === null) {
            $warnings[] = '认证住户组未找到（名称='.self::residentGroupName().'）：提名资格只能靠房屋成员关系判定。';
        }

        if ($committeeGroupId === null) {
            $warnings[] = '业委会成员组未找到（名称='.self::committeeGroupName().'）：只有管理员可推进选举，公布结果时无法同步委员组。';
        }

        if (! $fofPolls) {
            $warnings[] = 'FoF Polls 未安装或未启用：无法开始投票。';
        }

        if ($membershipTable === null) {
            $warnings[] = '房屋成员表未探测到：候选人 is_verified 将为 false，一户一票与参与率无法按户计算。可设置 hooey-election.residence_membership_table 指定表名。';
        }

        return [
            'committee_tag' => $tag ? [
                'id' => (int) $tag->id,
                'slug' => $tag->slug,
                'name' => $tag->name,
            ] : null,
            'committee_tag_slug_setting' => self::committeeTagSlug(),
            'committee_tag_id_override' => (int) self::setting('committee_tag_id', 0),
            'resident_group' => self::groupArray($residentGroupId, self::residentGroupName()),
            'committee_group' => self::groupArray($committeeGroupId, self::committeeGroupName()),
            'quorum_percent' => self::quorumPercent(),
            'show_result_shares' => self::showResultShares(),
            'post_result_to_voting_discussion' => self::postResultToVotingDiscussion(),
            'result_post_sticky' => self::resultPostSticky(),
            'result_note' => self::resultNote(),
            'residence_membership_table' => $membershipTable,
            'fof_polls_present' => $fofPolls,
            'warnings' => $warnings,
        ];
    }

    private static function groupArray(?int $id, string $nameSetting): ?array
    {
        if ($id === null) {
            return null;
        }

        $group = Group::where('id', $id)->first();

        return [
            'id' => $id,
            'name_singular' => $group ? $group->name_singular : null,
            'name_plural' => $group ? $group->name_plural : null,
            'name_setting' => $nameSetting,
        ];
    }

    private static function cached(string $key, callable $resolver): mixed
    {
        if (self::$cache === null) {
            self::$cache = [];
        }

        if (! array_key_exists($key, self::$cache)) {
            self::$cache[$key] = $resolver();
        }

        return self::$cache[$key];
    }
}
