# 业委会选举（leungking/election）

业委会选举全流程插件：提名 → 公示 → 投票（FoF Polls）→ 结果公示并同步业委会成员组。

- 要求：Flarum ^2.1、PHP ^8.3、`flarum/tags`、`fof/polls` ^3.1、`leungking/residences` ^1.1。
- 标签/用户组不写死 ID：按 slug/名称解析，可用 settings 覆盖
  （`hooey-election.committee_tag_slug` 默认 `hoa_election`、
  `resident_group_name` 默认「认证住户」、`committee_group_name` 默认「业委会成员」，
  另有 `*_id` 数字覆盖，0 = 自动解析）。
- 管理员自检：`GET /api/hooey/admin/election/self-check`（解析结果 + 缺失警告）。
- 合规要点：投票期不显示实时票数（FoF `hide_votes` + policy 双重隐藏，管理员除外）；
  多席位多选（最多选席位数）；一户一票（同户成员已投票后其他成员被 policy 拒绝，
  本人可改投）；参与率门槛 `hooey-election.quorum_percent`（0 = 关闭，>0 时未达标阻止公布）；
  平票按提名先后，结果帖写明参与户数/参与率/计票规则。
- 推进/公布为事务 + 行锁 + 幂等：重复点击不重复建投票帖/结果帖。
- 候选人 `is_verified` 按房屋成员表（active）实时计算；表名自动探测，
  可用 `hooey-election.residence_membership_table` 指定。

纯 PHP 测试：`php tests/run.php`（排名/平票、日期顺序、quorum 纯函数）。
