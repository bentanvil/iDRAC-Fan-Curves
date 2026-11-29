/* iDRAC Fan Curves for Unraid - the Settings -> iDRAC Fan Curves page. */
(function () {
"use strict";
const root = document.getElementById("ifc");
const esc = v => String(v).replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
const $ = s => root.querySelector(s);
const $$ = s => root.querySelectorAll(s);
const SENS = {cpu:"CPU", inlet:"Inlet", exhaust:"Exhaust", gpu:"GPU"};
const COL = s => getComputedStyle(root).getPropertyValue("--"+s).trim();
let cfg = null, saved = null, status = null, tab = "cpu";

// GET ?action=x for reads; POST (with Unraid's csrf_token) for changes
async function api(action, params = {}) {
  const r = await fetch(IFC.api + "?" + new URLSearchParams({action, ...params}), {cache: "no-store"});
  return reply(r);
}
async function post(action, fields = {}) {
  const body = new URLSearchParams({action, csrf_token: IFC.csrf, ...fields});
  return reply(await fetch(IFC.api, {method: "POST", body}));
}
async function reply(r) {
  const t = await r.text();
  let d; try { d = JSON.parse(t); } catch { throw new Error(r.ok ? "Bad reply" : (t.replace(/<[^>]+>/g, " ").trim() || "HTTP " + r.status)); }
  if (!r.ok) throw new Error(typeof d.detail === "string" ? d.detail : (d.detail || []).map(e => e.msg).join("; "));
  return d;
}
const save = data => post("save", {data: JSON.stringify(data)});
const clone = o => JSON.parse(JSON.stringify(o));
const fmt = v => v == null ? "–" : Math.round(v) + "°";

// ---------- status ----------
async function refresh() {
  try { status = await api("status"); } catch (e) { $("#err").textContent = "⚠ Can't reach iDRAC Fan Curves: " + e.message; return; }
  const s = status, r = s.readings || {};
  drawService();
  if (s.calibrating) {
    $("#pct").textContent = s.calibrating.pct;
    $("#pctlbl").textContent = `% · calibrating step ${s.calibrating.step} of ${s.calibrating.of}`;
  } else if (s.applied_pct == null && s.est_pct != null) {
    $("#pct").textContent = "≈" + s.est_pct;
    $("#pctlbl").textContent = "% fan speed · set by Dell" + (s.est_learned ? "" : " (rough – calibrate in Settings)");
  } else {
    $("#pct").textContent = s.applied_pct ?? "–";
    $("#pctlbl").textContent = s.applied_pct == null ? "Dell in control" : "% fan speed";
  }
  drawCalStatus();
  const b = $("#badge");
  b.className = "badge" + (s.failsafe ? " warn" : "");
  b.textContent = s.failsafe ? "FAILSAFE – Dell auto" : {auto:"Dell auto", fixed:"Fixed", curve:"Curve"}[s.mode] + (s.driver && s.mode==="curve" ? ` · ${SENS[s.driver]} leads` : "");
  const fans = Object.values(r.fans || {});
  $("#rpm").textContent = fans.length ? `${Math.round(fans.reduce((a,b)=>a+b,0)/fans.length)} rpm avg · ${fans.length} fans` : "";
  const t = [];
  (r.cpus || []).forEach((v,i) => t.push([`CPU ${i+1}`, v]));
  t.push(["Inlet", r.inlet], ["Exhaust", r.exhaust]);
  if (r.gpu != null) t.push(["GPU", r.gpu]);
  $("#temps").innerHTML = t.map(([n,v]) => `<div class="t"><small>${n}</small><b>${fmt(v)}</b></div>`).join("");
  const fl = Object.entries(r.fans || {}), avg = fans.length ? fans.reduce((a,b)=>a+b,0)/fans.length : 0;
  $("#fans").innerHTML = fl.map(([n,v]) => `<div class="${v < avg*0.9 ? "low" : ""}" title="${esc(n)}">Fan ${esc(n.replace(/^Fan/i,""))}<b>${(v/1000).toFixed(1)}k</b></div>`).join("");
  $("#err").textContent = !s.running ? (s.enabled ? "⚠ iDRAC Fan Curves isn't running – the watchdog will restart it within a minute." : "iDRAC Fan Curves is switched off – the iDRAC is controlling the fans.")
    : s.stale ? "⚠ No fresh readings from the iDRAC – check the log below." : s.error ? "⚠ " + s.error : "";
  if (cfg) drawCurve();
}
let hRange = "6h";
try { hRange = localStorage.getItem("idrac-fan-curves.range") || "6h"; } catch {}
async function history() {
  $$("#ranges button").forEach(b => b.classList.toggle("on", b.dataset.r === hRange));
  try { drawHistory(await api("history", {range: hRange})); } catch {}
}
$$("#ranges button").forEach(b => b.onclick = () => {
  hRange = b.dataset.r; try { localStorage.setItem("idrac-fan-curves.range", hRange); } catch {}
  $("#tip").style.display = "none"; history();
});

// ---------- mode / fixed ----------
function showMode() {
  $$("#modes button").forEach(b => b.classList.toggle("on", b.dataset.m === saved.mode));
  $("#fixedrow").style.display = saved.mode === "fixed" ? "" : "none";
  $("#fixed").value = $("#fixedn").value = saved.fixed_pct;
  $("#modehint").textContent = {
    auto: "The iDRAC controls the fans itself (loud on an R730XD with extra PCIe cards).",
    fixed: "All fans held at one speed. Failsafe still hands back to Dell if a CPU gets too hot.",
    curve: "Speed follows the enabled curves below."}[saved.mode];
}
async function push(data) {
  saved = await save(data);
  showMode(); setTimeout(refresh, 600);
}
$$("#modes button").forEach(b => b.onclick = () => push({mode: b.dataset.m}));
let ft;
function fixedChange(v) {
  $("#fixed").value = $("#fixedn").value = v;
  clearTimeout(ft); ft = setTimeout(() => push({fixed_pct: +v}), 400);
}
$("#fixed").oninput = e => fixedChange(e.target.value);
$("#fixedn").onchange = e => fixedChange(Math.max(0, Math.min(100, +e.target.value)));

// ---------- curve editor (bar style) ----------
const N = 12;
const RANGE = {cpu:[30,85], inlet:[16,38], exhaust:[25,58], gpu:[30,85]};
const PRESETS = {
  silent:   [10,10,10,10,12,15,20,28,40,60,85,100],
  balanced: [10,10,12,15,20,25,32,42,55,70,90,100],
  cool:     [15,18,22,28,35,42,50,60,72,85,100,100],
};
const G = {l:34, r:8, t:26, b:30, w:480, h:300};
const colW = (G.w - G.l - G.r) / N;
const temps = s => { const [lo,hi] = RANGE[s]; return [...Array(N)].map((_,i) => +(lo + i*(hi-lo)/(N-1)).toFixed(1)); };
const curve = () => cfg.curves.find(c => c.sensor === tab);
const vals = {};            // sensor -> 12 bar values
let undoStack = [], saveT = null;

function interp(pts, t) {
  if (t <= pts[0][0]) return pts[0][1];
  for (let i = 1; i < pts.length; i++) if (t <= pts[i][0]) {
    const [t1,p1] = pts[i-1], [t2,p2] = pts[i];
    return t2 === t1 ? p1 : p1 + (p2-p1)*(t-t1)/(t2-t1);
  }
  return pts[pts.length-1][1];
}
function loadVals() {
  cfg.curves.forEach(c => vals[c.sensor] = temps(c.sensor).map(t => Math.round(interp(c.points, t))));
}
function writeBack() {
  cfg.curves.forEach(c => { const T = temps(c.sensor); c.points = T.map((t,i) => [t, vals[c.sensor][i]]); });
}
const barCol = v => `hsl(${200 - v*1.9},85%,${55 - v*0.08}%)`;

function drawTabs() {
  $("#tabs").innerHTML = cfg.curves.map(c =>
    `<button data-s="${c.sensor}" class="${c.sensor===tab?"on":""} ${c.enabled?"":"off"}" style="${c.sensor===tab?"color:"+COL(c.sensor):""}">
      <i style="background:${COL(c.sensor)}"></i>${SENS[c.sensor]}${c.enabled?"":" (off)"}</button>`).join("");
  $$("#tabs button").forEach(b => b.onclick = () => { tab = b.dataset.s; render(); });
  $("#cen").checked = curve().enabled;
  $("#enlbl").textContent = `Use the ${SENS[tab]} curve`;
}
$("#cen").onchange = e => { snapshot(); curve().enabled = e.target.checked; queueSave(); render(); };

function drawCurve() {
  const v = vals[tab], T = temps(tab), c = curve(), H = G.h - G.t - G.b;
  const y = p => G.t + (1 - p/100) * H;
  let g = "";
  for (let p = 0; p <= 100; p += 25)
    g += `<line x1="${G.l}" x2="${G.w-G.r}" y1="${y(p)}" y2="${y(p)}" stroke="var(--line)"/><text x="${G.l-6}" y="${y(p)+4}" fill="var(--mut)" font-size="11" text-anchor="end">${p}%</text>`;
  g += `<rect x="${G.l}" y="${y(cfg.min_pct)}" width="${G.w-G.l-G.r}" height="${y(0)-y(cfg.min_pct)}" fill="var(--band)"/>`;
  v.forEach((p,i) => {
    const x = G.l + i*colW, shown = Math.max(p, cfg.min_pct);
    g += `<rect x="${x+3}" y="${G.t}" width="${colW-6}" height="${H}" rx="6" fill="var(--well)"/>`;
    g += `<rect x="${x+3}" y="${y(shown)}" width="${colW-6}" height="${Math.max(3, y(0)-y(shown))}" rx="6" fill="${barCol(shown)}" opacity="${c.enabled?1:.35}"/>`;
    g += `<text x="${x+colW/2}" y="${y(shown)-6}" fill="var(--txt)" font-size="11" font-weight="600" text-anchor="middle">${shown}</text>`;
    g += `<text x="${x+colW/2}" y="${G.h-10}" fill="var(--mut)" font-size="11" text-anchor="middle">${Math.round(T[i])}°</text>`;
  });
  if (tab === "cpu" && cfg.failsafe_c <= T[N-1] + 2) {
    const fx = G.l + ((cfg.failsafe_c - T[0]) / (T[N-1]-T[0]) * (N-1) + .5) * colW;
    if (fx < G.w - G.r) g += `<line x1="${fx}" x2="${fx}" y1="${G.t}" y2="${y(0)}" stroke="var(--warn)" stroke-dasharray="4 4"/>`;
  }
  const live = status?.smoothed?.[tab] ?? status?.readings?.[tab];
  if (live != null) {
    const pts = T.map((t,i) => [t, v[i]]), p = Math.max(cfg.min_pct, interp(pts, live));
    const fx = Math.max(G.l+2, Math.min(G.w-G.r-2, G.l + ((live - T[0]) / (T[N-1]-T[0]) * (N-1) + .5) * colW));
    g += `<line x1="${fx}" x2="${fx}" y1="${G.t-4}" y2="${y(0)}" stroke="var(--ink)" stroke-width="2" opacity=".8"/>
      <text x="${fx}" y="${G.t-10}" fill="var(--ink)" font-size="12" font-weight="700" text-anchor="${fx > G.w*0.7 ? "end" : fx < G.w*0.3 ? "start" : "middle"}">now ${Math.round(live)}° → ${Math.round(p)}%</text>`;
  }
  $("#plot").innerHTML = g;
  drawSummary();
}

function drawSummary() {
  const v = vals[tab].map(p => Math.max(p, cfg.min_pct)), T = temps(tab), name = SENS[tab];
  if (!curve().enabled) { $("#summary").innerHTML = `The ${name} curve is <b>off</b>. Switch it on to let ${name} temperature drive the fans.`; return; }
  const base = v[0];
  const rise = v.findIndex(p => p > base);
  const half = v.findIndex(p => p >= 50), full = v.findIndex(p => p >= 100);
  let s = `Fans sit at <b>${base}%</b>` + (rise > 0 ? ` up to <b>${Math.round(T[rise-1])}°C</b>` : "");
  if (half >= 0 && half !== full) s += `, reach <b>50%</b> at <b>${Math.round(T[half])}°C</b>`;
  s += full >= 0 ? ` and hit <b>full speed</b> at <b>${Math.round(T[full])}°C</b>.` : `, topping out at <b>${v[N-1]}%</b>.`;
  if (tab === "cpu") s += ` <span style="color:var(--warn)">Dell takes over at ${cfg.failsafe_c}°C</span> (red dashed line).`;
  $("#summary").innerHTML = s;
}

function setBar(i, p) {
  const v = vals[tab];
  p = Math.max(0, Math.min(100, Math.round(p / 5) * 5));
  v[i] = p;
  for (let j = i+1; j < N; j++) v[j] = Math.max(v[j], p);
  for (let j = 0; j < i; j++) v[j] = Math.min(v[j], p);
}
// Screen -> SVG coordinates. Uses the SVG's own transform so it stays right when a chart is
// height-capped (landscape) and the drawing is centred inside a wider box.
function toSvg(svg, e) {
  const m = svg.getScreenCTM(); if (!m) return [0, 0];
  const p = new DOMPoint(e.clientX, e.clientY).matrixTransform(m.inverse());
  return [p.x, p.y];
}
const svgPt = e => toSvg($("#plot"), e);
function paint(e) {
  const [x, yy] = svgPt(e), H = G.h - G.t - G.b;
  const i = Math.floor((x - G.l) / colW);
  if (i < 0 || i >= N) return;
  setBar(i, (1 - (yy - G.t) / H) * 100);
  drawCurve();
}
let painting = false;
$("#plot").addEventListener("pointerdown", e => { painting = true; snapshot(); $("#plot").setPointerCapture(e.pointerId); paint(e); });
$("#plot").addEventListener("pointermove", e => { if (painting) paint(e); });
const endPaint = () => { if (painting) { painting = false; queueSave(); } };
$("#plot").addEventListener("pointerup", endPaint);
$("#plot").addEventListener("pointercancel", endPaint);

$$("#presets button").forEach(b => b.onclick = () => {
  snapshot(); vals[tab] = [...PRESETS[b.dataset.p]]; queueSave(); render();
  $("#cmsg").textContent = `${b.textContent.trim()} applied to ${SENS[tab]}`;
});
// ---------- my curves: tap to load, press and hold to save ----------
const HOLD_MS = 600;
function drawSlots() {
  const slots = saved?.custom_curves || [null, null];
  $$("#mine button").forEach(b => {
    const v = slots[+b.dataset.slot];
    b.classList.toggle("empty", !v);
    b.innerHTML = `★ Custom ${+b.dataset.slot + 1}<small>${v ? "tap to load · hold to save" : "empty · hold to save"}</small>`;
  });
}
$$("#mine button").forEach(b => {
  const i = +b.dataset.slot;
  let timer = null, held = false;
  const cancel = () => { clearTimeout(timer); timer = null; b.classList.remove("holding"); };
  b.addEventListener("contextmenu", e => e.preventDefault());       // no long-press menu on phones
  b.addEventListener("pointerdown", e => {
    if (e.button > 0) return;
    held = false; b.classList.add("holding");
    timer = setTimeout(async () => {
      timer = null; held = true; b.classList.remove("holding");
      try { navigator.vibrate?.(40); } catch {}
      const slots = [...(saved.custom_curves || [null, null])];
      slots[i] = [...vals[tab]];
      try {
        saved = await save({custom_curves: slots});
        cfg.custom_curves = saved.custom_curves;
        $("#cmsg").textContent = `${SENS[tab]} curve saved to Custom ${i + 1}`;
        b.classList.add("flash"); setTimeout(() => b.classList.remove("flash"), 700);
      } catch (err) { $("#cmsg").textContent = "Not saved: " + err.message.slice(0, 140); }
      drawSlots();
    }, HOLD_MS);
  });
  b.addEventListener("pointerup", () => {
    if (!timer) return;            // the hold already saved, or it was cancelled
    cancel();
    const v = saved.custom_curves?.[i];
    if (!v) { $("#cmsg").textContent = `Custom ${i + 1} is empty – press and hold to save the current curve there`; return; }
    snapshot(); vals[tab] = [...v]; queueSave(); render();
    $("#cmsg").textContent = `Custom ${i + 1} applied to ${SENS[tab]}`;
  });
  b.addEventListener("pointerleave", cancel);
  b.addEventListener("pointercancel", cancel);
});

function nudge(d) { snapshot(); vals[tab] = vals[tab].map(p => Math.max(0, Math.min(100, p + d))); queueSave(); render(); }
$("#quieter").onclick = () => nudge(-5);
$("#cooler").onclick = () => nudge(5);

function snapshot() {
  undoStack.push(JSON.stringify({vals, en: cfg.curves.map(c => c.enabled)}));
  if (undoStack.length > 30) undoStack.shift();
  $("#undo").disabled = false;
}
$("#undo").onclick = () => {
  const s = undoStack.pop(); if (!s) return;
  const o = JSON.parse(s); Object.assign(vals, o.vals); cfg.curves.forEach((c,i) => c.enabled = o.en[i]);
  $("#undo").disabled = !undoStack.length; queueSave(); render();
};
function queueSave() {
  $("#cmsg").textContent = "Saving…";
  clearTimeout(saveT);
  saveT = setTimeout(async () => {
    writeBack();
    try { saved = await save({curves: cfg.curves});
          $("#cmsg").textContent = "Saved ✓ applied"; setTimeout(refresh, 400); }
    catch (e) { $("#cmsg").textContent = "Not saved: " + e.message.slice(0,140); }
  }, 600);
}
function render() { drawTabs(); drawCurve(); }

// ---------- settings (Unraid native form) ----------
const form = $("#ifc-form");
function fillForm() {
  for (const el of form.elements) {
    if (!el.name || !(el.name in saved)) continue;
    const v = saved[el.name];
    el.value = typeof v === "boolean" ? (v ? 1 : 0) : v;
  }
  $("#ifc-apply").disabled = true;
}
form.addEventListener("input", () => { $("#ifc-apply").disabled = false; $("#smsg").textContent = ""; });
form.addEventListener("change", () => { $("#ifc-apply").disabled = false; });
$("#ifc-apply").onclick = async () => {
  const d = {};
  for (const el of form.elements) {
    if (!el.name) continue;
    el.classList.remove("ifc-bad");
    d[el.name] = el.tagName === "SELECT" ? el.value === "1" : el.type === "number" ? +el.value : el.value;
  }
  $("#smsg").textContent = "Saving…";
  try {
    saved = await save(d);
    ["min_pct","max_pct","failsafe_c","custom_curves"].forEach(k => cfg[k] = saved[k]);
    fillForm(); render(); $("#smsg").textContent = "Saved ✓ applied";
    setTimeout(refresh, 800); setTimeout(refresh, 2500);
  } catch (e) {
    $("#smsg").textContent = "Not saved: " + e.message;
    (e.message.match(/\b[a-z_]+(?= must)/g) || []).forEach(k => form.elements[k]?.classList.add("ifc-bad"));
  }
};
function drawService() {
  const s = status, el = $("#svc"), st = $("#ifc-svcstate");
  const on = s?.running, txt = on ? (s.stale ? "Running · no readings" : "Running") : (s?.enabled ? "Not running" : "Stopped");
  el.textContent = "● " + txt; el.className = "svc " + (on && !s.stale ? "on" : "off");
  st.textContent = txt; st.style.color = on && !s.stale ? "var(--gpu)" : "var(--warn)";
  $("#ifc-target").textContent = (s?.target || "") + (s?.version ? ` · iDRAC Fan Curves ${s.version}` : "");
  const hw = s?.hardware, gen = hw?.generation ? ` (${hw.generation}th generation)` : "";
  $("#ifc-hw").textContent = hw?.model ? `${hw.model}${gen}` + ({supported: " · supported", untested: " · untested", idrac9: " · iDRAC 9: firmware 3.30.30.30 or older only", blade: " · blade/modular: not supported", "not-dell": " · not supported"}[hw.status] || "") : "Unknown";
}
async function checks() {
  let list = [];
  try { list = await api("checks"); } catch {}
  $("#ifc-checks").innerHTML = list.map((c, i) => `<div class="ifc-check ${c.level}"><span>${c.msg}</span>${c.id === "container"
    ? `<input type="button" data-retire="${esc(c.name)}" value="Stop it and turn off its autostart">` : ""}</div>`).join("");
  $$("[data-retire]").forEach(b => b.onclick = async () => {
    b.disabled = true; b.value = "Stopping…";
    try { const r = await post("retire", {name: b.dataset.retire}); b.closest(".ifc-check").querySelector("span").textContent = r.msg; b.remove(); }
    catch (e) { b.value = "Failed: " + e.message; }
    setTimeout(checks, 3000);
  });
}
$("#ifc-logbtn").onclick = async () => {
  const pre = $("#ifc-log");
  if (pre.style.display !== "none") { pre.style.display = "none"; $("#ifc-logbtn").value = "Show log"; return; }
  try { pre.textContent = (await api("log")).log || "(empty)"; } catch (e) { pre.textContent = e.message; }
  pre.style.display = ""; pre.scrollTop = pre.scrollHeight; $("#ifc-logbtn").value = "Hide log";
};
let calInfo = null;
async function loadCal() { try { calInfo = await api("calibration"); } catch {} drawCalStatus(); }
function drawCalStatus() {
  const btn = $("#calbtn"), info = $("#calinfo");
  if (!btn) return;
  if (status?.calibrating) {
    btn.disabled = true; btn.value = `Calibrating ${status.calibrating.step}/${status.calibrating.of}…`;
    info.textContent = ""; calWasRunning = true; return;
  }
  if (calWasRunning) { calWasRunning = false; loadCal(); }
  btn.disabled = !status?.running; btn.value = calInfo?.measured_at ? "Re-calibrate" : "Calibrate";
  if (!calInfo) return;
  const n = Object.keys(calInfo.points || {}).length;
  info.textContent = calInfo.measured_at
    ? `Last calibrated ${new Date(calInfo.measured_at * 1000).toLocaleString()}.`
    : n ? `Learned ${n} speed${n > 1 ? "s" : ""} so far, not yet calibrated.` : "Not calibrated yet.";
}
let calWasRunning = false;
$("#calbtn").onclick = async () => {
  if (!confirmCal()) return;
  try { await post("calibrate"); $("#calbtn").disabled = true; $("#calbtn").value = "Starting…"; setTimeout(refresh, 1500); }
  catch (e) { $("#calinfo").textContent = "Couldn't start: " + e.message.slice(0, 100); }
};
function confirmCal() {
  const b = $("#calbtn");
  if (b.dataset.arm) { delete b.dataset.arm; return true; }
  b.dataset.arm = 1; b.value = "Click again to start";
  setTimeout(() => { if (b.dataset.arm) { delete b.dataset.arm; drawCalStatus(); } }, 4000);
  return false;
}

// ---------- history ----------
let HG = null;   // geometry of the last drawn history chart, for the tooltip
let lastHist = null, resizeT = null;
window.addEventListener("resize", () => { clearTimeout(resizeT); resizeT = setTimeout(() => { if (lastHist) drawHistory(lastHist); if (cfg) render(); }, 150); });
function drawHistory(q) {
  lastHist = q;
  // draw to the chart's real shape so it fills its box (the CSS sets the height from the screen size)
  const svg = $("#hist"), box = svg.getBoundingClientRect();
  // 1 drawing unit = 1 screen pixel, so labels stay the same size whatever the card's size
  const W = box.width > 0 ? Math.max(280, Math.round(box.width)) : 640, H = box.height > 0 ? Math.max(200, Math.round(box.height)) : 420;
  const l = 34, r = 38, t = 10, b = 26, h = q.points;
  svg.setAttribute("viewBox", `0 0 ${W} ${H}`);
  if (!h.length) { HG = null; svg.innerHTML = `<text x="${W/2}" y="${H/2}" fill="var(--mut)" text-anchor="middle">No data for this range yet</text>`; return; }
  const t0 = q.since, t1 = q.until;
  const xs = ts => l + (ts - t0) / (t1 - t0) * (W - l - r);
  const temps = h.flatMap(p => [p.cpu, p.inlet, p.exhaust, p.gpu]).filter(v => v != null);
  const lo = Math.floor((Math.min(...temps) - 3) / 10) * 10, hi = Math.ceil((Math.max(...temps) + 3) / 10) * 10;
  const yt = v => t + (1 - (v - lo) / (hi - lo)) * (H - t - b), yp = v => t + (1 - v / 100) * (H - t - b);
  let g = "";
  for (let v = lo; v <= hi; v += 10) g += `<line x1="${l}" x2="${W-r}" y1="${yt(v)}" y2="${yt(v)}" stroke="var(--line)"/><text x="${l-6}" y="${yt(v)+4}" fill="var(--mut)" font-size="11" text-anchor="end">${v}°</text>`;
  for (let v = 0; v <= 100; v += 25) g += `<text x="${W-r+6}" y="${yp(v)+4}" fill="var(--mut)" font-size="11">${v}%</text>`;
  // time ticks
  const span = t1 - t0, day = span > 2 * 86400;
  const maxTicks = Math.max(2, Math.floor((W - l - r) / (day ? 60 : 75)));   // ~75 px per time label
  const step = [600, 1200, 1800, 3600, 2 * 3600, 3 * 3600, 6 * 3600, 12 * 3600, 86400, 2 * 86400, 5 * 86400, 7 * 86400].find(s => span / s <= maxTicks) || 7 * 86400;
  const tz = new Date().getTimezoneOffset() * 60;
  for (let ts = Math.ceil((t0 - tz) / step) * step + tz; ts < t1; ts += step) {
    const d = new Date(ts * 1000), x = xs(ts);
    const lbl = day ? d.toLocaleDateString([], {day: "numeric", month: "short"}) : d.toLocaleTimeString([], {hour: "2-digit", minute: "2-digit"});
    g += `<line x1="${x}" x2="${x}" y1="${t}" y2="${H-b}" stroke="var(--line)" opacity=".5"/><text x="${x}" y="${H-8}" fill="var(--mut)" font-size="11" text-anchor="middle">${lbl}</text>`;
  }
  const gap = q.bucket_s * 3;   // break lines where the service was off
  const line = (k, y, col, extra = "") => {
    let d = "", prev = null;
    h.forEach(p => {
      if (p[k] == null) { prev = null; return; }
      d += `${prev && p.ts - prev <= gap ? "L" : "M"}${xs(p.ts).toFixed(1)},${y(p[k]).toFixed(1)}`; prev = p.ts;
    });
    return d ? `<path d="${d}" fill="none" stroke="${col}" stroke-width="2" stroke-linejoin="round" ${extra}/>` : "";
  };
  const fanStyle = h.length > 200 && q.bucket_s > 60 ? 'opacity=".55"' : 'stroke-dasharray="5 4"';
  g += line("pct", yp, COL("fan"), fanStyle) + line("inlet", yt, COL("inlet")) + line("exhaust", yt, COL("exhaust")) + line("gpu", yt, COL("gpu")) + line("cpu", yt, COL("cpu"));
  g += `<line id="hx" x1="0" x2="0" y1="${t}" y2="${H-b}" stroke="var(--ink)" opacity="0"/>`;
  svg.innerHTML = g;
  HG = {q, xs, W, l, r, day};
}
function showTip(e) {
  if (!HG) return;
  const svg = $("#hist"), box = svg.parentElement.getBoundingClientRect(), [x] = toSvg(svg, e);
  if (x < HG.l || x > HG.W - HG.r) return hideTip();
  const h = HG.q.points;
  let best = h[0];
  for (const p of h) if (Math.abs(HG.xs(p.ts) - x) < Math.abs(HG.xs(best.ts) - x)) best = p;
  const px = HG.xs(best.ts), hx = $("#hx");
  hx.setAttribute("x1", px); hx.setAttribute("x2", px); hx.setAttribute("opacity", ".5");
  const d = new Date(best.ts * 1000);
  const when = d.toLocaleString([], HG.day ? {weekday: "short", day: "numeric", month: "short", hour: "2-digit", minute: "2-digit"} : {hour: "2-digit", minute: "2-digit"});
  const row = (k, n, u) => best[k] == null ? "" : `<div><i style="background:${COL(k === "pct" ? "fan" : k)}"></i>${n} <b>${Math.round(best[k])}${u}</b></div>`;
  const tip = $("#tip");
  tip.innerHTML = `<div style="color:var(--mut)">${when}${HG.q.bucket_s > 60 ? " (avg)" : ""}</div>` + row("pct", "Fan", "%") + row("cpu", "CPU", "°") +
    (best.cpu_max != null && HG.q.bucket_s > 60 ? `<div style="color:var(--mut);padding-left:13px">peak ${Math.round(best.cpu_max)}°</div>` : "") +
    row("exhaust", "Exhaust", "°") + row("inlet", "Inlet", "°") + row("gpu", "GPU", "°") + (best.rpm ? `<div style="color:var(--mut);padding-left:13px">${Math.round(best.rpm)} rpm</div>` : "");
  tip.style.display = "block";
  const m = svg.getScreenCTM(), left = m.a * px + m.e - box.left;
  tip.style.left = (left > box.width / 2 ? left - tip.offsetWidth - 10 : left + 10) + "px";
}
function hideTip() { $("#tip").style.display = "none"; const hx = $("#hx"); if (hx) hx.setAttribute("opacity", "0"); }
$("#hist").addEventListener("pointermove", showTip);
$("#hist").addEventListener("pointerdown", showTip);
$("#hist").addEventListener("pointerleave", e => { if (e.pointerType === "mouse") hideTip(); });

(async function init() {
  try { saved = await api("config"); } catch (e) { $("#err").textContent = "⚠ " + e.message; return; }
  cfg = clone(saved); loadVals();
  showMode(); fillForm(); drawSlots(); loadCal(); checks(); await refresh(); render(); history();
  setInterval(refresh, 5000); setInterval(history, 30000); setInterval(checks, 60000);
})();

})();
