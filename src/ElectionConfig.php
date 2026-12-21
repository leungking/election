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
 *
 * Group lookup matches name_singular OR name_plural, so the group may be
 * created with either field carrying the Chinese name.
 */
class ElectionConfig
{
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

        return $group ? (int) $group->id : null;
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

            if ($override > 0) {
                return Group::where('id', $override)->exists() ? $override : null;
            }

            return self::groupIdByName(self::residentGroupName());
        });
    }

    public static function committeeGroupId(): ?int
    {
        return self::cached('committee_group_id', function (): ?int {
            $override = (int) self::setting('committee_group_id', 0);

            if ($override > 0) {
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
        if ($actor->isAdmin()) {
            return true;
        }

        $groupId = self::committeeGroupId();

        return $groupId !== null && in_array($groupId, self::actorGroupIds($actor), true);
    }

    /**
     * Resident = in the resolved resident group, or (when the membership
     * table is detectable) holding an active residence membership. The
     * membership path keeps eligibility working if group sync lags.
     */
    public static function isResident(User $actor): bool
    {
        if ($actor->isGuest()) {
            return false;
        }

        $groupId = self::residentGroupId();

        if ($groupId !== null && in_array($groupId, self::actorGroupIds($actor), true)) {
            return true;
        }

        return ResidenceMembership::isVerified((int) $actor->id);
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
