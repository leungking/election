// jsdom tests for the built forum bundle (js/dist/forum.js) with the
// Flarum externals stubbed: voting must not leak intermediate counts,
// a published result shows vote shares + participating households,
// and the admin share toggle hides shares only.
//   npm i jsdom mithril   (anywhere on NODE_PATH)
//   node tests/forum.test.js
const fs = require('fs');
const { JSDOM } = require('jsdom');
global.requestAnimationFrame = cb => setTimeout(cb, 16);
global.cancelAnimationFrame = id => clearTimeout(id);
const mithril = require('mithril');
const code = fs.readFileSync(__dirname + '/../js/dist/forum.js', 'utf8');

let failures = 0;
function check(name, cond) {
  console.log((cond ? 'ok   ' : 'FAIL ') + name);
  if (!cond) failures++;
}
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function scenario(routeName, payload, user) {
  const dom = new JSDOM('<!doctype html><html><body><div id="app"></div></body></html>',
    { url: 'https://example.test/elections/1', runScripts: 'outside-only', pretendToBeVisual: true });
  const m = mithril;
  m.route.param = () => '1';
  dom.window.m = m;
  class Component { constructor(vnode) { this.attrs = (vnode && vnode.attrs) || {}; } oninit(vnode) { this.attrs = vnode.attrs; } }
  const LinkButton = { view: vnode => m('a', { href: vnode.attrs.href }, vnode.children) };
  class SessionDropdown { items() {} }
  const app = {
    initializers: { add: (name, fn) => fn() },
    routes: {},
    session: { user: user === undefined ? { id: 2 } : user },
    request: () => Promise.resolve(payload),
    route: () => '/elections',
    confirm: () => Promise.resolve(true),
  };
  const registry = {
    'forum/app': app,
    'common/Component': Component,
    'common/components/LinkButton': LinkButton,
    'forum/components/SessionDropdown': SessionDropdown,
    'common/extend': { extend: () => {} },
  };
  dom.window.flarum = { reg: { get: (ns, name) => registry[name] } };
  dom.window.eval(code.replace(',module.exports={}', ''));
  const comp = app.routes[routeName].component;
  m.mount(dom.window.document.getElementById('app'), comp);
  await sleep(60);
  m.redraw.sync();
  return dom.window.document.getElementById('app').innerHTML;
}

const nominations = [
  { id: 1, nominee: { id: 11, nickname: '甲', is_verified: true }, nominator: { id: 21, nickname: '邻居一' }, status: 'candidate', created_at: '2026-12-01 10:00:00' },
  { id: 2, nominee: { id: 12, nickname: '乙', is_verified: true }, nominator: { id: 22, nickname: '邻居二' }, status: 'candidate', created_at: '2026-12-01 09:00:00' },
];
const base = {
  id: 1, title: '首届选举', seat_count: 1, vote_ends_at: '2026-12-20 12:00:00',
  nomination_ends_at: null, publicity_ends_at: null, publicity_text: '',
  discussion_id: 48, poll_id: 3, result_discussion_id: null,
  candidate_count: 2, can_manage: false, is_resident: true, is_admin: false,
  nominations, show_result_shares: true, result_summary: null,
};
const ranked = [
  { nominee_id: 12, name: '乙', votes: 5, share_percent: 62.5, vote_share_percent: 55.6 },
  { nominee_id: 11, name: '甲', votes: 4, share_percent: 50, vote_share_percent: 44.4 },
];
const result = {
  winners: [ranked[0]], ranked, tie_at_cutoff: false, total_votes: 9,
  participating_households: 8, participating_users: 8,
  share_denominator: 8, share_denominator_kind: 'households',
  turnout: { voter_households: 8, voter_users: 8, verified_households: 20, turnout_percent: 40, duplicate_households: 0, unverified_voters: 0 },
  published_at: '2026-12-21 12:00:00',
};

(async () => {
  // Voting, non-admin: no counts, no shares, no turnout anywhere.
  let html = await scenario('hooey.election', { data: { ...base, status: 'voting', vote_counts: null, vote_counts_hidden: true, result: null, result_note: null } });
  check('voting shows 结果未公示', html.includes('结果未公示'));
  check('voting leaks no vote counts', !html.includes('得票：') && !html.includes('5 票'));
  check('voting leaks no shares/turnout', !html.includes('占参与户') && !html.includes('户参与投票'));
  check('voting still lists candidates + ballot link', html.includes('甲') && html.includes('/d/48'));

  // Ended with shares on: winners, shares, households, bar, links.
  html = await scenario('hooey.election', { data: { ...base, status: 'ended', result_discussion_id: 49, vote_counts: { 11: 4, 12: 5 }, result, result_note: '异议请联系筹备组。' } });
  check('ended shows participating households + turnout', html.includes('8 户参与投票') && html.includes('参与率 40%'));
  check('ended shows total valid votes', html.includes('总有效票 9 票'));
  check('ended shows household + total shares', html.includes('占参与户 62.5%') && html.includes('占总票 55.6%'));
  check('ended marks winner', html.includes('当选'));
  check('ended share bar width', html.includes('width: 62.5%') || html.includes('width:62.5%'));
  check('ended links result + voting discussions', html.includes('/d/49') && html.includes('/d/48'));
  check('ended shows publicity note', html.includes('异议请联系筹备组'));

  // Shares switched off in admin: votes stay, percentages go.
  html = await scenario('hooey.election', { data: { ...base, status: 'ended', show_result_shares: false, vote_counts: { 11: 4, 12: 5 }, result, result_note: null } });
  check('shares off hides percentages', !html.includes('占参与户') && !html.includes('占总票'));
  check('shares off keeps votes + households', html.includes('5 票') && html.includes('8 户参与投票'));

  // List: ended summary + voting line.
  html = await scenario('hooey.elections', {
    data: [
      { ...base, status: 'voting', nominations: undefined },
      { ...base, id: 2, title: '上一届', status: 'ended', nominations: undefined,
        result_summary: { winners: [{ nominee_id: 12, name: '乙', votes: 5, share_percent: 62.5, vote_share_percent: 55.6 }],
          participating_households: 8, participating_users: 8, turnout_percent: 40, total_votes: 9 } },
    ],
    meta: { can_manage: false },
  });
  check('list voting line, no counts', html.includes('结果未公示') && !html.includes('占参与户 62.5%，占总票 55.6%） ·'));
  check('list ended winner + share + households', html.includes('当选：乙（5 票）（占参与户 62.5%') && html.includes('参与 8 户'));

  // Guest sees login hint only.
  html = await scenario('hooey.election', { data: { ...base, status: 'ended', result } }, null);
  check('guest login hint, no result', html.includes('请登录后查看') && !html.includes('占参与户'));

  if (failures) { console.error(failures + ' failure(s)'); process.exit(1); }
  console.log('All election forum tests passed.');
})();
