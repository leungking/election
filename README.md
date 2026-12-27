# 业委会选举（leungking/election）

业委会选举全流程插件：提名 → 公示 → 投票（FoF Polls）→ 结果公示并同步业委会成员组。

- 要求：Flarum ^2.1、PHP ^8.3、`flarum/tags`、`fof/polls` ^3.1、`leungking/residences` ^1.1。
- 标签/用户组不写死 ID：按 slug/名称解析，可用 settings 覆盖
  （`hooey-election.committee_tag_slug` 默认 `hoa_election`、
  `resident_group_name` 默认「认证住户」、`committee_group_name` 默认「业委会成员」，
  另有 `*_id` 数字覆盖，0 = 自动解析）。
- 管理员自检：`GET /api/hooey/admin/election/self-check`（解析结果 + 缺失警告）。
- 结果公示：公布后选举详情页（`/elections/:id`）与列表显示当选名单、全部候选人
  得票与占比条、参与户数/参与率/总有效票；占比含「占参与户」（得票户数÷参与投票
  户数，户数未知时按参与人数）与「占总票」，公布时冻结进 `result_data`，旧结果
  读取时自动补算。结果公示帖含同样数字并链接结果页与投票帖；投票帖内自动回帖
  公示当选名单与参与户数。投票期间 API 的 `result`/`result_summary`/`vote_counts`
  对非管理员均为 null，不泄中间结果（管理员可看实时票数，为既有规则）。
  后台可设置：`show_result_shares`（显示占比）、`post_result_to_voting_discussion`
  （投票帖内回帖公示）、`result_post_sticky`（结果帖置顶）、`result_note`
  （公示附加说明），均为 `hooey-election.*` 设置。
- 合规要点：投票期不显示实时票数（FoF `hide_votes` + policy 双重隐藏，管理员除外）；
  多席位多选（最多选席位数）；一户一票（同户成员已投票后其他成员被 policy 拒绝，
  本人可改投）；参与率门槛 `hooey-election.quorum_percent`（0 = 关闭，>0 时未达标阻止公布）；
  平票按提名先后，结果帖写明参与户数/参与率/计票规则。
- 推进/公布为事务 + 行锁 + 幂等：重复点击不重复建投票帖/结果帖。
- 候选人 `is_verified` 按房屋成员表（active）实时计算；表名自动探测，
  可用 `hooey-election.residence_membership_table` 指定。

纯 PHP 测试：`php tests/run.php`（排名/平票、日期顺序、quorum、票数占比/旧结果补算）。
前端 jsdom 测试：`node tests/forum.test.js`（需 jsdom + mithril，投票中不泄票数、
已结束显示占比/参与户数、占比开关）。
