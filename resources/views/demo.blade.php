<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Event Ticketing · Demo Console</title>
<style>
  :root {
    --bg: #f4f5f7; --card: #fff; --ink: #1d2330; --muted: #6b7280; --line: #e5e7eb;
    --brand: #4f46e5; --ok: #15803d; --okbg: #dcfce7; --warn: #b45309; --warnbg: #fef3c7;
    --bad: #b91c1c; --badbg: #fee2e2; --info: #1d4ed8; --infobg: #dbeafe; --grey: #e5e7eb;
  }
  * { box-sizing: border-box; }
  body { margin: 0; font: 14px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--ink); }
  header { display: flex; align-items: center; gap: 16px; padding: 10px 20px; background: #111827; color: #fff; position: sticky; top: 0; z-index: 5; }
  header .brand { font-weight: 700; font-size: 16px; white-space: nowrap; }
  header .brand span { font-weight: 400; color: #9ca3af; margin-left: 6px; }
  header .actors { display: flex; gap: 6px; flex-wrap: wrap; flex: 1; }
  header a { color: #c7d2fe; text-decoration: none; white-space: nowrap; }
  .actor { border: 1px solid #374151; background: #1f2937; color: #e5e7eb; border-radius: 999px; padding: 4px 12px; cursor: pointer; font-size: 13px; }
  .actor.active { background: var(--brand); border-color: var(--brand); color: #fff; }
  .actor small { opacity: .7; margin-left: 4px; }
  main { display: grid; grid-template-columns: minmax(330px, 1.1fr) minmax(380px, 1.3fr) minmax(330px, 1fr); gap: 14px; padding: 14px 20px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 12px 14px; min-width: 0; }
  .card h2 { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); margin: 0 0 10px; display: flex; align-items: center; gap: 8px; }
  .card h2 small { text-transform: none; letter-spacing: 0; font-weight: 400; }
  table { width: 100%; border-collapse: collapse; }
  td { padding: 6px 4px; border-top: 1px solid var(--line); vertical-align: middle; }
  tr.event { cursor: pointer; }
  tr.event:hover { background: #f9fafb; }
  tr.event.selected { background: #eef2ff; outline: 2px solid var(--brand); outline-offset: -2px; }
  .title { font-weight: 600; }
  .sub { color: var(--muted); font-size: 12px; }
  .bar { width: 90px; height: 8px; background: var(--grey); border-radius: 4px; overflow: hidden; }
  .bar > div { height: 100%; background: var(--ok); transition: width .4s; }
  .bar.low > div { background: var(--warn); } .bar.out > div { background: var(--bad); }
  .seats { font-variant-numeric: tabular-nums; font-size: 12px; color: var(--muted); white-space: nowrap; }
  .badge { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
  .b-held { background: var(--warnbg); color: var(--warn); } .b-confirmed, .b-succeeded, .b-ready, .b-published { background: var(--okbg); color: var(--ok); }
  .b-cancelled, .b-expired, .b-failed, .b-soldout { background: var(--badbg); color: var(--bad); }
  .b-pending, .b-draft, .b-refund_pending { background: var(--infobg); color: var(--info); } .b-refunded { background: var(--grey); color: #374151; }
  .tabs { display: flex; gap: 4px; flex-wrap: wrap; margin-bottom: 10px; }
  .tab { border: 1px solid var(--line); background: #f9fafb; border-radius: 6px; padding: 5px 10px; cursor: pointer; font-size: 13px; }
  .tab.active { background: var(--brand); color: #fff; border-color: var(--brand); }
  .pane { display: none; } .pane.active { display: block; }
  .pane p.hint { color: var(--muted); margin: 4px 0 10px; font-size: 13px; }
  .row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin: 8px 0; }
  label.f { font-size: 12px; color: var(--muted); display: flex; flex-direction: column; gap: 2px; }
  input[type=text], input[type=number], input[type=datetime-local] { border: 1px solid #d1d5db; border-radius: 6px; padding: 5px 8px; font: inherit; width: 120px; }
  input[type=datetime-local] { width: 190px; } input.wide { width: 200px; }
  .edit-box { border-top: 1px solid #e5e7eb; margin-top: 12px; padding-top: 8px; }
  input.key { width: 170px; font-family: ui-monospace, monospace; font-size: 12px; }
  button.btn { border: 1px solid #d1d5db; background: #fff; border-radius: 6px; padding: 6px 10px; cursor: pointer; font: inherit; font-size: 13px; }
  button.btn:hover { border-color: var(--brand); color: var(--brand); }
  button.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
  button.primary:hover { color: #fff; opacity: .9; }
  button.danger { color: var(--bad); }
  button.sm { padding: 3px 8px; font-size: 12px; }
  button:disabled { opacity: .5; cursor: wait; }
  .selected-event { background: #eef2ff; border-radius: 6px; padding: 6px 10px; font-size: 13px; margin-bottom: 8px; }
  .booking { border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; margin-bottom: 8px; }
  .booking .head { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
  .booking .actions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
  .countdown { font-variant-numeric: tabular-nums; font-weight: 600; color: var(--warn); }
  .grid-cells { display: grid; grid-template-columns: repeat(25, 1fr); gap: 3px; margin: 10px 0; }
  .cell { aspect-ratio: 1; border-radius: 3px; background: var(--grey); transition: background .2s; }
  .cell.ok { background: var(--ok); } .cell.no { background: #fca5a5; } .cell.err { background: var(--warn); }
  .result { border-radius: 8px; padding: 10px 12px; margin-top: 8px; font-size: 13px; }
  .result.good { background: var(--okbg); color: #14532d; } .result.bad { background: var(--badbg); color: #7f1d1d; } .result.neutral { background: #f3f4f6; }
  .stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin: 8px 0; }
  .stat { background: #f9fafb; border: 1px solid var(--line); border-radius: 8px; padding: 8px; }
  .stat b { display: block; font-size: 18px; }
  pre.csv { background: #111827; color: #e5e7eb; padding: 8px; border-radius: 6px; font-size: 11px; overflow: auto; max-height: 160px; }
  img.poster { max-width: 100%; max-height: 160px; border-radius: 6px; margin-top: 6px; display: block; }
  section.log { margin: 0 20px 20px; }
  #log { list-style: none; margin: 0; padding: 0; max-height: 340px; overflow: auto; font-size: 12.5px; }
  #log li { border-top: 1px solid var(--line); }
  #log summary { padding: 5px 4px; cursor: pointer; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; list-style: none; }
  #log summary::-webkit-details-marker { display: none; }
  #log time { color: var(--muted); font-variant-numeric: tabular-nums; }
  #log code { font-family: ui-monospace, monospace; }
  #log .st { font-weight: 700; padding: 0 6px; border-radius: 4px; font-variant-numeric: tabular-nums; }
  #log .s2 .st { background: var(--okbg); color: var(--ok); } #log .s4 .st { background: var(--badbg); color: var(--bad); }
  #log .s5 .st, #log .s0 .st { background: var(--bad); color: #fff; } #log .sg .st { background: var(--grey); color: #374151; }
  #log .who { color: var(--muted); } #log .tag { background: #f3f4f6; border-radius: 4px; padding: 0 5px; font-family: ui-monospace, monospace; font-size: 11px; }
  #log .tag.replay { background: var(--infobg); color: var(--info); } #log .demo-helper { opacity: .65; }
  #log pre { margin: 0 0 6px; background: #f9fafb; border-radius: 6px; padding: 8px; overflow: auto; max-height: 260px; font-size: 11.5px; }
  .muted { color: var(--muted); }
  @media (max-width: 1200px) { main { grid-template-columns: 1fr 1fr; } }
</style>
</head>
<body>
<header>
  <div class="brand">Event Ticketing <span>demo console · every action calls the real API</span></div>
  <div class="actors" id="actors"></div>
  <a href="{{ $mailpitUrl }}" target="_blank" rel="noopener">Mailpit ↗</a>
</header>

<main>
  <section class="card">
    <h2>Events <small id="events-note">live · GET /api/v1/events</small></h2>
    <table><tbody id="events"></tbody></table>
  </section>

  <section class="card">
    <h2>Scenarios</h2>
    <div class="selected-event" id="selected-event">Select an event on the left.</div>
    <div class="tabs" id="tabs"></div>

    <div class="pane" data-pane="Book">
      <p class="hint">Hold seats as the current attendee. A hold lasts 10 minutes. Same key + same body = replayed; same key + different body = 409.</p>
      <div class="row">
        <label class="f">Quantity <input type="number" id="qty" min="1" max="10" value="2"></label>
        <label class="f">Idempotency-Key <input type="text" class="key" id="idem-key"></label>
        <button class="btn sm" id="new-key">New key</button>
      </div>
      <div class="row">
        <button class="btn primary" data-act="hold">Hold seats</button>
        <button class="btn" data-act="hold-retry">Retry same request</button>
        <button class="btn" data-act="hold-other">Same key, different quantity</button>
        <button class="btn" data-act="hold-nokey">No Idempotency-Key</button>
      </div>
      <p class="hint">Then use the buttons on each booking (right) to pay, simulate provider failures, expire the hold or cancel. Keep <code>make worker</code> running so payments are processed.</p>
    </div>

    <div class="pane" data-pane="Stampede">
      <p class="hint">Creates a fresh event and fires many booking attempts at it at the same moment. It must never sell more seats than exist.</p>
      <div class="row">
        <label class="f">Seats <input type="number" id="st-seats" min="1" max="100" value="5"></label>
        <label class="f">Attempts <input type="number" id="st-requests" min="2" max="100" value="50"></label>
      </div>
      <div class="row">
        <button class="btn primary" data-act="stampede-http">Run in browser (parallel HTTP)</button>
        <button class="btn" data-act="stampede-proc">Run on server (separate PHP processes)</button>
      </div>
      <div class="grid-cells" id="st-cells"></div>
      <div id="st-result"></div>
      <p class="hint">Browser run: real <code>POST /api/v1/bookings</code> calls with tokens and idempotency keys (browsers keep ~6 in flight per host). Server run: every attempt is its own PHP process with its own PostgreSQL connection, released together.</p>
    </div>

    <div class="pane" data-pane="Waitlist">
      <p class="hint">Select a <b>sold-out</b> event, join as an attendee, then free a seat. The first person waiting gets a "Seats available" email (Mailpit). The notification does not reserve the seat.</p>
      <div class="row">
        <button class="btn primary" data-act="wl-join">Join waitlist (current attendee)</button>
        <button class="btn" data-act="wl-leave">Leave waitlist</button>
      </div>
      <div class="row">
        <button class="btn" data-act="wl-free">Free a seat: another attendee cancels on this event</button>
      </div>
    </div>

    <div class="pane" data-pane="Organiser">
      <p class="hint">Runs as <b>Organiser 1</b>. Policies allow editing only your own events; capacity cannot drop below held + sold seats.</p>
      <div class="row">
        <label class="f">Title <input type="text" id="ev-title" value="Demo Night"></label>
        <label class="f">Seats <input type="number" id="ev-seats" value="10" min="1"></label>
        <label class="f">Price (₹) <input type="number" id="ev-price" value="1499" min="0"></label>
        <label class="f">Starts in (days) <input type="number" id="ev-days" value="30" min="1"></label>
      </div>
      <div class="row">
        <button class="btn primary" data-act="ev-create">Create draft</button>
        <button class="btn" data-act="ev-publish">Publish selected</button>
      </div>
      <div class="edit-box">
        <p class="hint" id="edit-for">Edit selected event: select an event on the left.</p>
        <div class="row">
          <label class="f">Title <input type="text" class="wide" id="ed-title"></label>
          <label class="f">Venue <input type="text" id="ed-venue"></label>
          <label class="f">Starts at <input type="datetime-local" id="ed-starts"></label>
          <label class="f">Seats (capacity) <input type="number" id="ed-seats" min="1"></label>
          <label class="f">Price (₹) <input type="number" id="ed-price" min="0" step="0.01"></label>
        </div>
        <div class="row">
          <button class="btn primary" data-act="ev-save">Save changes (PATCH changed fields)</button>
          <button class="btn" data-act="ev-reload">Reset form</button>
          <button class="btn danger" data-act="ev-hijack">Edit another organiser's event</button>
        </div>
      </div>
      <div class="row">
        <label class="f">Poster (jpg/png/webp) <input type="file" id="ev-poster" accept="image/*"></label>
        <button class="btn" data-act="ev-poster">Upload to selected</button>
        <button class="btn danger" data-act="ev-poster-fake">Upload a fake image</button>
      </div>
      <div id="poster-out"></div>
    </div>

    <div class="pane" data-pane="Admin">
      <p class="hint">Runs as <b>Admin</b>. Tickets sold = confirmed bookings; revenue = succeeded payments (refunds excluded). Cached in Redis, cleared on booking changes.</p>
      <div class="row">
        <button class="btn primary" data-act="stats">Load stats</button>
        <button class="btn" data-act="stats-event">Stats for selected event</button>
        <button class="btn" data-act="report">Generate CSV report (selected)</button>
      </div>
      <div id="stats-out"></div>
      <div id="report-out"></div>
    </div>

    <div class="pane" data-pane="Security">
      <p class="hint">Each of these should be refused. Other users' data returns 404, so its existence is not revealed.</p>
      <div class="row"><button class="btn" data-act="sec-idor">Attendee 2 opens Attendee 1's latest booking</button></div>
      <div class="row"><button class="btn" data-act="sec-role">Attendee tries to create an event</button></div>
      <div class="row"><button class="btn" data-act="sec-register">Register with "role": "admin"</button></div>
      <div class="row"><button class="btn" data-act="sec-webhook">Forged payment webhook (bad signature)</button></div>
      <div class="row"><button class="btn" data-act="sec-noauth">List bookings without a token</button></div>
    </div>
  </section>

  <section class="card">
    <h2>Bookings <small id="bookings-owner"></small></h2>
    <div id="bookings"></div>
  </section>
</main>

<section class="card log">
  <h2>Request log <small>click a line for the request and response</small> <button class="btn sm" id="clear-log">Clear</button></h2>
  <ol id="log"></ol>
</section>

<script>
@verbatim
'use strict';

const API = '/api/v1';
const ACTORS = [
  { id: 'attendee1', label: 'Attendee 1', role: 'attendee' },
  { id: 'attendee2', label: 'Attendee 2', role: 'attendee' },
  { id: 'attendee3', label: 'Attendee 3', role: 'attendee' },
  { id: 'organiser1', label: 'Organiser 1', role: 'organiser' },
  { id: 'admin', label: 'Admin', role: 'admin' },
];
const TABS = ['Book', 'Stampede', 'Waitlist', 'Organiser', 'Admin', 'Security'];
const S = {
  actor: 'attendee1', tokens: {}, users: {}, events: [], ownEvents: [], selected: null, editFor: undefined,
  bookings: [], failedAttempts: {}, tab: 'Book',
};

const $ = (sel, el = document) => el.querySelector(sel);
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const newKey = () => 'key-' + Math.random().toString(36).slice(2, 10);
const actorInfo = (id) => ACTORS.find((a) => a.id === id) ?? { id, label: id, role: 'attendee' };
const isAttendee = () => actorInfo(S.actor).role === 'attendee';

// ---------------------------------------------------------------- API client
async function call(method, path, { body, actor, token, headers = {}, log = true, note, form } = {}) {
  if (actor && !token) token = await tokenFor(actor);
  const h = { Accept: 'application/json', ...headers };
  if (body !== undefined) h['Content-Type'] = 'application/json';
  if (token) h.Authorization = 'Bearer ' + token;

  const started = performance.now();
  let res, text;
  try {
    res = await fetch(API + path, { method, headers: h, body: form ?? (body === undefined ? undefined : JSON.stringify(body)) });
    text = await res.text();
  } catch (e) {
    addLog({ method, path, actor, status: 0, note: 'network error: ' + e.message });
    throw e;
  }
  let json = null;
  try { json = text ? JSON.parse(text) : null; } catch { json = text; }
  const r = { status: res.status, json, replayed: res.headers.get('Idempotent-Replayed') === 'true', ms: Math.round(performance.now() - started) };
  if (log) addLog({ method, path, actor, headers, body: form ? '(multipart upload)' : body, note, ...r });
  return r;
}

async function tokenFor(actor) {
  if (S.tokens[actor]) return S.tokens[actor];
  const r = await call('POST', '/login', {
    body: { email: `${actor}@event-ticketing.test`, password: 'password', device_name: 'demo-console' },
    note: `log in as ${actor}`,
  });
  if (r.status !== 200) throw new Error('Login failed for ' + actor);
  S.tokens[actor] = r.json.token;
  S.users[actor] = r.json.user;
  return S.tokens[actor];
}

// ---------------------------------------------------------------- request log
function summarize(e) {
  const j = e.json;
  if (!j || typeof j !== 'object') return '';
  if (j.error) return j.error.code;
  if (j.outcome) return 'outcome: ' + j.outcome;
  const d = j.data;
  if (Array.isArray(d)) return d.length + ' items';
  if (d && typeof d === 'object') {
    const bits = [];
    if (d.id !== undefined) bits.push('#' + d.id);
    if (d.status) bits.push(d.status);
    if (d.role) bits.push('role: ' + d.role);
    if (d.tickets_sold !== undefined) bits.push(`${d.tickets_sold} sold · ${d.revenue.formatted}`);
    return bits.join(' ');
  }
  if (j.user) return `user #${j.user.id} role: ${j.user.role}`;
  return '';
}

function mask(body) {
  if (!body || typeof body !== 'object') return body;
  const copy = { ...body };
  for (const k of ['password', 'password_confirmation']) if (k in copy) copy[k] = '••••••';
  return copy;
}

function addLog(e) {
  const li = document.createElement('li');
  const cls = e.group ? 'sg' : 's' + Math.floor((e.status ?? 0) / 100);
  li.className = cls + (e.demoHelper ? ' demo-helper' : '');
  const key = e.headers?.['Idempotency-Key'];
  const sig = e.headers?.['X-Signature'];
  li.innerHTML = `<details><summary>
      <time>${new Date().toLocaleTimeString()}</time>
      <span class="st">${esc(e.status ?? '')}</span>
      <b>${esc(e.method)}</b> <code>${esc(e.path)}</code>
      ${key ? `<span class="tag">Idempotency-Key: ${esc(key)}</span>` : ''}
      ${sig ? `<span class="tag">X-Signature: ${esc(sig)}</span>` : ''}
      ${e.replayed ? '<span class="tag replay">Idempotent-Replayed: true</span>' : ''}
      <span class="who">${esc(e.actor ? 'as ' + e.actor : '')}</span>
      <b>${esc(summarize(e))}</b>
      ${e.note ? `<span class="muted">· ${esc(e.note)}</span>` : ''}
      ${e.ms !== undefined ? `<span class="muted">${e.ms} ms</span>` : ''}
    </summary><pre>${esc(JSON.stringify({ request: mask(e.body) ?? null, response: e.json ?? null }, null, 2))}</pre></details>`;
  $('#log').prepend(li);
  while ($('#log').children.length > 250) $('#log').lastChild.remove();
}

// ---------------------------------------------------------------- rendering
function renderActors() {
  $('#actors').innerHTML = ACTORS.map((a) => `<button class="actor ${a.id === S.actor ? 'active' : ''}" data-actor="${a.id}">${esc(a.label)}<small>${a.role}</small></button>`).join('');
}

// Drafts are not public: list them for the organiser in the top bar, or for
// organiser1 while the Organiser tab (which always acts as organiser1) is open.
function draftOwner() {
  if (actorInfo(S.actor).role === 'organiser') return S.actor;
  return S.tab === 'Organiser' ? 'organiser1' : null;
}

function allEvents() {
  const map = new Map(S.events.map((e) => [e.id, e]));
  if (draftOwner()) for (const e of S.ownEvents) if (!map.has(e.id)) map.set(e.id, e);
  return [...map.values()].sort((a, b) => a.starts_at.localeCompare(b.starts_at) || a.id - b.id);
}

function selectedEvent() {
  return allEvents().find((e) => e.id === S.selected) ?? null;
}

function renderEvents() {
  const rows = allEvents().map((e) => {
    const pct = e.total_seats ? (e.available_seats / e.total_seats) * 100 : 0;
    const bar = e.available_seats === 0 ? 'out' : pct < 20 ? 'low' : '';
    const hours = (new Date(e.starts_at) - Date.now()) / 36e5;
    const badges = [
      e.status === 'draft' ? '<span class="badge b-draft">draft</span>' : '',
      e.sold_out && e.status !== 'draft' ? '<span class="badge b-soldout">sold out</span>' : '',
      hours < 0 ? '<span class="badge b-draft">past</span>' : hours < 24 ? '<span class="badge b-pending">&lt; 24h</span>' : '',
    ].join(' ');
    return `<tr class="event ${e.id === S.selected ? 'selected' : ''}" data-event="${e.id}">
      <td><div class="title">#${e.id} ${esc(e.title)} ${badges}</div>
          <div class="sub">${esc(e.venue)} · ${new Date(e.starts_at).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })} · ${esc(e.price.formatted)}${e.organiser ? ' · ' + esc(e.organiser.name) : ''}</div></td>
      <td><div class="bar ${bar}"><div style="width:${pct}%"></div></div><div class="seats">${e.available_seats} / ${e.total_seats} left</div></td>
    </tr>`;
  }).join('');
  $('#events').innerHTML = rows || '<tr><td class="muted">No upcoming events.</td></tr>';

  const sel = selectedEvent();
  if ((sel?.id ?? null) !== S.editFor) fillEditForm(sel);
  $('#selected-event').innerHTML = sel
    ? `Selected: <b>#${sel.id} ${esc(sel.title)}</b> · ${sel.available_seats}/${sel.total_seats} seats left · ${esc(sel.price.formatted)}`
    : 'Select an event on the left.';
}

function localInput(iso) {
  const d = new Date(iso);
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function fillEditForm(e) {
  S.editFor = e?.id ?? null;
  $('#ed-title').value = e?.title ?? '';
  $('#ed-venue').value = e?.venue ?? '';
  $('#ed-starts').value = e ? localInput(e.starts_at) : '';
  $('#ed-seats').value = e?.total_seats ?? '';
  $('#ed-price').value = e ? e.price.paise / 100 : '';
  const owner = e?.organiser?.name ? ` (owner: ${esc(e.organiser.name)})` : '';
  $('#edit-for').innerHTML = e
    ? `Edit selected event <b>#${e.id} ${esc(e.title)}</b>${owner}. Saves as <b>Organiser 1</b>: someone else's event gives 403.`
    : 'Edit selected event: select an event on the left.';
}

/** Only the fields that differ from the selected event, as the API expects them. */
function editedFields(e) {
  const changed = {};
  const title = $('#ed-title').value.trim(); if (title !== e.title) changed.title = title;
  const venue = $('#ed-venue').value.trim(); if (venue !== e.venue) changed.venue = venue;
  if ($('#ed-starts').value && $('#ed-starts').value !== localInput(e.starts_at)) changed.starts_at = new Date($('#ed-starts').value).toISOString();
  const seats = +$('#ed-seats').value; if (seats !== e.total_seats) changed.total_seats = seats;
  const paise = Math.round(+$('#ed-price').value * 100); if (paise !== e.price.paise) changed.price_paise = paise;
  return changed;
}

function renderBookings() {
  const actor = actorInfo(S.actor);
  $('#bookings-owner').textContent = `of ${actor.label} · GET /api/v1/bookings`;
  if (actor.role !== 'attendee') {
    $('#bookings').innerHTML = '<p class="muted">Switch to an attendee to see their bookings.</p>';
    return;
  }
  if (!S.bookings.length) {
    $('#bookings').innerHTML = '<p class="muted">No bookings yet. Select an event and use "Hold seats".</p>';
    return;
  }
  $('#bookings').innerHTML = S.bookings.slice(0, 12).map((b) => {
    const p = b.payment;
    const failed = S.failedAttempts[b.id] ?? [];
    const actions = [];
    if (b.status === 'held') {
      actions.push(`<button class="btn sm primary" data-act="pay" data-booking="${b.id}">Pay</button>`);
      actions.push(`<button class="btn sm" data-act="pay-fail" data-booking="${b.id}">Pay → provider declines</button>`);
      actions.push(`<button class="btn sm" data-act="expire" data-booking="${b.id}">Expire hold now</button>`);
    }
    if (b.status === 'held' || b.status === 'confirmed') {
      actions.push(`<button class="btn sm danger" data-act="cancel" data-booking="${b.id}">Cancel</button>`);
    }
    if (p && ['succeeded', 'refund_pending', 'refunded'].includes(p.status) || (p && p.status === 'pending' && b.status === 'expired')) {
      actions.push(`<button class="btn sm" data-act="wh-replay" data-payment="${p.id}">Replay webhook</button>`);
      actions.push(`<button class="btn sm" data-act="wh-tamper" data-payment="${p.id}">Tampered webhook</button>`);
      actions.push(`<button class="btn sm" data-act="wh-wrong" data-payment="${p.id}">Wrong amount</button>`);
    }
    for (const pid of failed) {
      actions.push(`<button class="btn sm" data-act="wh-stale" data-payment="${pid}">Provider: payment #${pid} succeeded after all</button>`);
    }
    const countdown = b.status === 'held' && b.hold_expires_at
      ? ` · hold <span class="countdown" data-expires="${esc(b.hold_expires_at)}"></span>` : '';
    return `<div class="booking">
      <div class="head"><div><b>#${b.id}</b> ${esc(b.event?.title ?? 'event #' + b.event_id)}</div><span class="badge b-${esc(b.status)}">${esc(b.status)}</span></div>
      <div class="sub">${b.quantity} × ticket · ${esc(b.amount.formatted)}${countdown}${p ? ` · payment <span class="badge b-${esc(p.status)}">${esc(p.status)}</span> (attempt ${p.attempt})` : ''}</div>
      <div class="actions">${actions.join('')}</div>
    </div>`;
  }).join('');
  tickCountdowns();
}

function tickCountdowns() {
  document.querySelectorAll('[data-expires]').forEach((el) => {
    const s = Math.max(0, Math.round((new Date(el.dataset.expires) - Date.now()) / 1000));
    el.textContent = s > 0 ? `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')} left` : 'lapsed';
  });
}

function renderTabs() {
  $('#tabs').innerHTML = TABS.map((t) => `<button class="tab ${t === S.tab ? 'active' : ''}" data-tab="${t}">${t}</button>`).join('');
  document.querySelectorAll('.pane').forEach((p) => p.classList.toggle('active', p.dataset.pane === S.tab));
}

// ---------------------------------------------------------------- polling
async function loadEvents() {
  const r = await call('GET', '/events?per_page=50', { log: false });
  if (r.status === 200) S.events = r.json.data;
  const owner = draftOwner();
  if (owner) {
    const own = await call('GET', '/organiser/events', { actor: owner, log: false });
    if (own.status === 200) S.ownEvents = own.json.data;
  }
  if (S.selected === null && S.events.length) S.selected = S.events[0].id;
  renderEvents();
}

async function loadBookings() {
  if (!isAttendee()) { renderBookings(); return; }
  const r = await call('GET', '/bookings', { actor: S.actor, log: false });
  if (r.status === 200) S.bookings = r.json.data;
  renderBookings();
}

const refresh = () => Promise.all([loadEvents(), loadBookings()]);

// ---------------------------------------------------------------- scenarios
function requireEvent() {
  const e = selectedEvent();
  if (!e) { alert('Select an event first.'); throw new Error('no event'); }
  return e;
}

function requireAttendee() {
  if (!isAttendee()) { alert('Switch to an attendee (top bar) first.'); throw new Error('not attendee'); }
}

const actions = {
  async hold() {
    requireAttendee();
    const e = requireEvent();
    await call('POST', '/bookings', { actor: S.actor, headers: { 'Idempotency-Key': $('#idem-key').value }, body: { event_id: e.id, quantity: +$('#qty').value } });
  },
  async 'hold-retry'() { return actions.hold(); },
  async 'hold-other'() {
    requireAttendee();
    const e = requireEvent();
    await call('POST', '/bookings', { actor: S.actor, headers: { 'Idempotency-Key': $('#idem-key').value }, body: { event_id: e.id, quantity: +$('#qty').value + 1 } });
  },
  async 'hold-nokey'() {
    requireAttendee();
    const e = requireEvent();
    await call('POST', '/bookings', { actor: S.actor, body: { event_id: e.id, quantity: +$('#qty').value } });
  },

  async pay(btn) { await call('POST', `/bookings/${btn.dataset.booking}/pay`, { actor: S.actor, note: 'provider job queued; webhook confirms' }); },
  async 'pay-fail'(btn) {
    const r = await call('POST', `/bookings/${btn.dataset.booking}/pay`, { actor: S.actor, body: { outcome: 'fail' }, note: 'simulated decline' });
    if (r.status === 202) (S.failedAttempts[btn.dataset.booking] ??= []).includes(r.json.data.id) || S.failedAttempts[btn.dataset.booking].push(r.json.data.id);
  },
  async expire(btn) { await call('POST', `/demo/bookings/${btn.dataset.booking}/expire-hold`, { note: 'demo helper: fast-forward the 10-minute hold' }); },
  async cancel(btn) { await call('POST', `/bookings/${btn.dataset.booking}/cancel`, { actor: S.actor }); },
  async 'wh-replay'(btn) { await webhook(btn.dataset.payment, 'replay'); },
  async 'wh-tamper'(btn) { await webhook(btn.dataset.payment, 'tamper'); },
  async 'wh-wrong'(btn) { await webhook(btn.dataset.payment, 'wrong_amount'); },
  async 'wh-stale'(btn) { await webhook(btn.dataset.payment, 'deliver', 'succeeded'); },

  async 'stampede-http'() {
    const seats = +$('#st-seats').value, n = +$('#st-requests').value;
    const prep = await call('POST', '/demo/stampede/prepare', { body: { seats, requests: n }, note: 'demo helper: fresh event + attendee tokens' });
    if (prep.status !== 200) return;
    const event = prep.json.event;
    S.selected = event.id;
    const cells = $('#st-cells');
    cells.innerHTML = Array.from({ length: n }, () => '<div class="cell"></div>').join('');
    $('#st-result').innerHTML = `<div class="result neutral">Firing ${n} requests at #${event.id} (${seats} seats)…</div>`;

    const started = performance.now();
    const stamp = Date.now();
    const outcomes = await Promise.all(prep.json.tokens.map(async (token, i) => {
      try {
        const res = await fetch(API + '/bookings', {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + token, 'Idempotency-Key': `stampede-${stamp}-${i}` },
          body: JSON.stringify({ event_id: event.id, quantity: 1 }),
        });
        const json = await res.json().catch(() => null);
        cells.children[i].className = 'cell ' + (res.status === 201 ? 'ok' : res.status === 409 ? 'no' : 'err');
        return res.status === 201 ? '201 booked' : `${res.status} ${json?.error?.code ?? ''}`.trim();
      } catch (e) {
        cells.children[i].className = 'cell err';
        return 'network error';
      }
    }));
    const ms = Math.round(performance.now() - started);
    const counts = outcomes.reduce((acc, o) => ((acc[o] = (acc[o] ?? 0) + 1), acc), {});
    addLog({ method: 'POST', path: `/bookings ×${n}`, status: 'x' + n, group: true, note: `parallel, one attendee each · ${ms} ms`, json: counts });

    const inv = await call('GET', `/demo/events/${event.id}/inventory`, { note: 'demo helper: invariant check' });
    showStampedeResult(counts['201 booked'] ?? 0, counts, inv.json, `${n} HTTP requests in ${ms} ms`);
    await loadEvents();
  },

  async 'stampede-proc'(btn) {
    const seats = +$('#st-seats').value, n = +$('#st-requests').value;
    $('#st-cells').innerHTML = '';
    $('#st-result').innerHTML = `<div class="result neutral">Launching ${n} PHP processes… (about 10–15 s)</div>`;
    const r = await call('POST', '/demo/stampede/processes', { body: { seats, requests: n }, note: 'demo helper: N separate PHP processes' });
    if (r.status !== 200) return;
    S.selected = r.json.event_id;
    const counts = { '201 booked': r.json.booked, ...Object.fromEntries(Object.entries(r.json.rejected).map(([k, v]) => ['409 ' + k, v])) };
    showStampedeResult(r.json.booked, counts, r.json.inventory, `${n} processes · slowest waited ${r.json.slowest_ms} ms on the lock`);
    await loadEvents();
  },

  async 'wl-join'() { requireAttendee(); await call('POST', `/events/${requireEvent().id}/waitlist`, { actor: S.actor }); },
  async 'wl-leave'() { requireAttendee(); await call('DELETE', `/events/${requireEvent().id}/waitlist`, { actor: S.actor }); },
  async 'wl-free'() {
    const e = requireEvent();
    for (const other of ['attendee19', 'attendee20', 'attendee1', 'attendee2']) {
      if (other === S.actor) continue;
      const list = await call('GET', '/bookings', { actor: other, log: false });
      const b = list.json?.data?.find((x) => x.event_id === e.id && ['held', 'confirmed'].includes(x.status));
      if (b) { await call('POST', `/bookings/${b.id}/cancel`, { actor: other, note: 'frees seats → waitlist job' }); return; }
    }
    alert('No other attendee holds a booking on this event.');
  },

  async 'ev-create'() {
    const starts = new Date(Date.now() + (+$('#ev-days').value) * 864e5); starts.setHours(19, 0, 0, 0);
    const r = await call('POST', '/events', { actor: 'organiser1', body: {
      title: $('#ev-title').value, venue: 'Demo Hall', starts_at: starts.toISOString(),
      total_seats: +$('#ev-seats').value, price_paise: Math.round(+$('#ev-price').value * 100),
    } });
    if (r.status === 201) { S.selected = r.json.data.id; S.ownEvents.push(r.json.data); }
  },
  async 'ev-publish'() { await call('POST', `/events/${requireEvent().id}/publish`, { actor: 'organiser1' }); },
  async 'ev-save'() {
    const e = requireEvent();
    const body = editedFields(e);
    if (!Object.keys(body).length) { alert('Nothing changed: edit a field first.'); return; }
    const r = await call('PATCH', `/events/${e.id}`, { actor: 'organiser1', body, note: 'changed: ' + Object.keys(body).join(', ') });
    if (r.status === 200) { S.editFor = undefined; await loadEvents(); }
  },
  async 'ev-reload'() { fillEditForm(selectedEvent()); },
  async 'ev-hijack'() {
    await tokenFor('organiser1');
    const me = S.users.organiser1.id;
    const target = S.events.find((e) => e.organiser && e.organiser.id !== me);
    if (!target) { alert('No event from another organiser is listed.'); return; }
    await call('PATCH', `/events/${target.id}`, { actor: 'organiser1', body: { title: 'Hijacked!' }, note: `event #${target.id} belongs to ${target.organiser.name}` });
  },
  async 'ev-poster'() {
    const file = $('#ev-poster').files[0];
    if (!file) { alert('Choose an image first.'); return; }
    await uploadPoster(file);
  },
  async 'ev-poster-fake'() {
    await uploadPoster(new File(['<?php echo "not an image"; ?>'], 'poster.png', { type: 'image/png' }), 'PHP code renamed to poster.png with an image/png MIME type');
  },

  async stats() { showStats((await call('GET', '/admin/stats', { actor: 'admin' })).json?.data); },
  async 'stats-event'() { showStats((await call('GET', `/admin/stats?event_id=${requireEvent().id}`, { actor: 'admin' })).json?.data); },
  async report() {
    const e = requireEvent();
    const r = await call('POST', `/admin/events/${e.id}/reports`, { actor: 'admin', note: 'queued; the worker writes the CSV with chunkById(500)' });
    if (r.status !== 202) return;
    const id = r.json.data.id;
    $('#report-out').innerHTML = `<div class="result neutral">Report #${id}: waiting for the queue worker…</div>`;
    for (let i = 0; i < 30; i++) {
      await new Promise((ok) => setTimeout(ok, 1000));
      const s = await call('GET', `/admin/reports/${id}`, { actor: 'admin', log: false });
      if (s.json?.data?.status === 'ready') {
        const file = await fetch(API + `/admin/reports/${id}/download`, { headers: { Authorization: 'Bearer ' + S.tokens.admin } });
        const csv = await file.text();
        addLog({ method: 'GET', path: `/admin/reports/${id}/download`, actor: 'admin', status: file.status, note: `${csv.trim().split('\n').length - 1} rows`, json: { preview: csv.split('\n').slice(0, 4) } });
        const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
        $('#report-out').innerHTML = `<div class="result good">Report #${id} ready · <a href="${url}" download="sales-event-${e.id}.csv">Download CSV</a></div><pre class="csv">${esc(csv.split('\n').slice(0, 8).join('\n'))}</pre>`;
        return;
      }
      if (s.json?.data?.status === 'failed') { $('#report-out').innerHTML = `<div class="result bad">Report failed.</div>`; return; }
    }
    $('#report-out').innerHTML = '<div class="result bad">Still pending: is <code>make worker</code> running?</div>';
  },

  async 'sec-idor'() {
    const list = await call('GET', '/bookings', { actor: 'attendee1', log: false });
    const b = list.json?.data?.[0];
    if (!b) { alert('Attendee 1 has no bookings yet: hold some seats as Attendee 1 first.'); return; }
    await call('GET', `/bookings/${b.id}`, { actor: 'attendee2', note: `booking #${b.id} belongs to attendee1` });
  },
  async 'sec-role'() { await call('POST', '/events', { actor: 'attendee1', body: { title: 'Nope', venue: 'x', starts_at: new Date(Date.now() + 864e6).toISOString(), total_seats: 5, price_paise: 100 } }); },
  async 'sec-register'() {
    const email = `eve.${Date.now()}@example.test`;
    await call('POST', '/register', { body: { name: 'Eve', email, password: 'secret-pass-1', password_confirmation: 'secret-pass-1', role: 'admin' }, note: 'asks for admin' });
  },
  async 'sec-webhook'() {
    const t = Math.floor(Date.now() / 1000);
    const sig = `t=${t},v1=${'0'.repeat(64)}`;
    await call('POST', '/webhooks/payments', { headers: { 'X-Signature': sig }, body: { id: 'evt_forged', transaction_id: 'txn_x', reference: 'x', amount_paise: 1, currency: 'INR', status: 'succeeded' }, note: 'attacker without the HMAC secret' });
  },
  async 'sec-noauth'() { await call('GET', '/bookings'); },
};

async function webhook(paymentId, mode, status) {
  const r = await call('POST', `/demo/payments/${paymentId}/webhook`, { body: { mode, ...(status ? { status } : {}) }, note: `demo helper: provider ${mode.replace('_', ' ')}`, log: true });
  for (const d of r.json?.deliveries ?? []) {
    addLog({ method: 'POST', path: '/webhooks/payments', actor: 'payment provider', status: d.status, json: d.body,
      note: mode === 'tamper' ? 'body changed after signing' : mode === 'wrong_amount' ? 'validly signed, wrong amount' : mode === 'replay' ? `delivery ${d.delivery} of 2` : 'signed delivery' });
  }
}

async function uploadPoster(file, note) {
  const e = requireEvent();
  const form = new FormData();
  form.append('poster', file);
  const r = await call('POST', `/events/${e.id}/poster`, { actor: 'organiser1', form, note: note ?? file.name });
  if (r.status === 200 && r.json.data.poster_url) {
    const url = r.json.data.poster_url;
    const tampered = url.replace(/signature=[^&]+/, 'signature=forged');
    $('#poster-out').innerHTML = `<div class="result good">Stored privately; served through a 15-minute signed URL.
      <a href="${esc(url)}" target="_blank" rel="noopener">Signed URL</a> · <a href="${esc(tampered)}" target="_blank" rel="noopener">Same URL, forged signature (403)</a></div>
      <img class="poster" src="${esc(url)}" alt="poster">`;
  }
}

function showStampedeResult(booked, counts, inv, detail) {
  const good = inv?.consistent && inv.available >= 0;
  const breakdown = Object.entries(counts).map(([k, v]) => `${v} × ${esc(k)}`).join(' · ');
  $('#st-result').innerHTML = `<div class="result ${good ? 'good' : 'bad'}">
    <b>${booked} booked</b> for ${inv.total_seats} seats · ${breakdown}<br>
    Inventory: ${inv.available} available + ${inv.occupied} held/sold = ${inv.total_seats} total · ${good ? '✔ no overselling' : '✘ INCONSISTENT'}<br>
    <span class="muted">${esc(detail)}</span></div>`;
}

function showStats(d) {
  if (!d) return;
  $('#stats-out').innerHTML = `<div class="stats">
    <div class="stat"><span class="muted">Tickets sold</span><b>${d.tickets_sold}</b></div>
    <div class="stat"><span class="muted">Revenue</span><b>${esc(d.revenue.formatted)}</b></div>
    <div class="stat"><span class="muted">Refunded</span><b>${esc(d.refunded.formatted)}</b></div>
  </div><div class="muted">${d.event_id ? 'Event #' + d.event_id : 'All events'} · generated ${new Date(d.generated_at).toLocaleTimeString()} (served from Redis until a booking changes)</div>`;
}

// ---------------------------------------------------------------- wiring
document.addEventListener('click', async (ev) => {
  const t = ev.target.closest('[data-actor],[data-tab],[data-event],[data-act]');
  if (!t) return;
  if (t.dataset.actor) {
    S.actor = t.dataset.actor;
    renderActors();
    await tokenFor(S.actor);
    await refresh();
  } else if (t.dataset.tab) {
    S.tab = t.dataset.tab; renderTabs(); await loadEvents();
  } else if (t.dataset.event) {
    S.selected = +t.dataset.event; renderEvents();
  } else if (t.dataset.act && actions[t.dataset.act]) {
    t.disabled = true;
    try { await actions[t.dataset.act](t); } catch (e) { console.warn(e); } finally { t.disabled = false; }
    await refresh();
  }
});
$('#new-key').addEventListener('click', () => { $('#idem-key').value = newKey(); });
$('#clear-log').addEventListener('click', () => { $('#log').innerHTML = ''; });

(async function init() {
  $('#idem-key').value = newKey();
  renderActors(); renderTabs();
  await tokenFor(S.actor);
  await refresh();
  setInterval(loadEvents, 3000);
  setInterval(loadBookings, 2000);
  setInterval(tickCountdowns, 1000);
})();
@endverbatim
</script>
</body>
</html>
