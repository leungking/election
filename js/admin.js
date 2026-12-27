(function () {
  var app = flarum.reg.get('core', 'admin/app');
  app.initializers.add('leungking-election-admin', function () {
    app.registry.for('leungking-election')
      .registerSetting({ setting: 'hooey-election.committee_tag_slug', type: 'text', label: '业委会板块 slug', help: '选举帖打此标签。当前站点为 hoa。' })
      .registerSetting({ setting: 'hooey-election.committee_tag_id', type: 'number', label: '业委会板块 ID 覆盖（0=按 slug）', help: '一般填 0。' })
      .registerSetting({ setting: 'hooey-election.resident_group_name', type: 'text', label: '认证住户组名称', help: '提名资格按此组判定（也可凭房屋认证关系）。默认：认证住户。' })
      .registerSetting({ setting: 'hooey-election.resident_group_id', type: 'number', label: '认证住户组 ID 覆盖（0=按名称）', help: '一般填 0。' })
      .registerSetting({ setting: 'hooey-election.committee_group_name', type: 'text', label: '业委会成员组名称', help: '此组可推进选举阶段；公布结果时当选人同步进此组。默认：业委会成员。' })
      .registerSetting({ setting: 'hooey-election.committee_group_id', type: 'number', label: '业委会成员组 ID 覆盖（0=按名称）', help: '一般填 0。' })
      .registerSetting({ setting: 'hooey-election.quorum_percent', type: 'number', label: '参与率门槛（%，0=关闭）', help: '按认证户数计算参与率，未达到则不能公布结果。0 表示不设门槛。', min: 0, max: 100 })
      .registerSetting({ setting: 'hooey-election.residence_membership_table', type: 'text', label: '房屋成员表名（留空自动探测）', help: '一户一票与参与率靠此表；一般留空。' })
      .registerSetting({ setting: 'hooey-election.show_result_shares', type: 'bool', label: '结果公示显示票数占比', help: '开启后结果页与结果公示帖显示每位候选人得票占参与户数与占总票的百分比。投票期间始终不显示中间结果。' })
      .registerSetting({ setting: 'hooey-election.post_result_to_voting_discussion', type: 'bool', label: '在投票帖内回帖公示结果', help: '公布结果时在原投票帖内回复当选名单、参与户数，并链接到结果公示帖与选举结果页。' })
      .registerSetting({ setting: 'hooey-election.result_post_sticky', type: 'bool', label: '结果公示帖置顶', help: '公布结果生成的结果公示帖是否置顶。' })
      .registerSetting({ setting: 'hooey-election.result_note', type: 'text', label: '结果公示附加说明（可空）', help: '公布时附在结果公示帖与选举结果页末尾，如异议受理方式。留空不显示。' });
  });
})();
module.exports = {};
