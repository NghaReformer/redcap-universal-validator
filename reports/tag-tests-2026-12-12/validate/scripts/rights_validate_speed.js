/* Times for tests/rights_validate_serve.py pages: load this file in the page, then await uvSpeed(). */
window.uvSpeed = async function (field, rounds) {
  const wait = ms => new Promise(r => setTimeout(r, ms)), long = [];
  new PerformanceObserver(l => l.getEntries().forEach(e => long.push(Math.round(e.duration)))).observe({ entryTypes: ['longtask'] });
  const med = a => { const s = a.slice().sort((x, y) => x - y); return [s[Math.floor(s.length / 2)], s[Math.min(s.length - 1, Math.floor(s.length * .95))]].map(x => +x.toFixed(2)); };
  const put = async (el, v, ev) => { const t = performance.now(); el.value = v; el.dispatchEvent(new Event(ev, { bubbles: true })); const a = performance.now() - t; document.body.offsetHeight; return [a, performance.now() - t]; };
  const el = document.getElementsByName(field)[0], out = { fields: document.querySelectorAll('[data-qrid-bound]').length, bytes: (document.getElementById('inspire-validator-config') || { textContent: '' }).textContent.length, t: window.__t };
  const inp = [], chg = [], blur = [];
  for (let i = 0; i < (rounds || 30); i++) {
    el.focus(); inp.push((await put(el, i % 2 ? 'FC1-0589C' : 'FC1-0589D', 'input'))[1]);
    chg.push((await put(el, el.value, 'change'))[1]);
    const t = performance.now(); el.blur(); document.body.offsetHeight; blur.push(performance.now() - t);
  }
  out.input = med(inp); out.change = med(chg); out.blur = med(blur); await wait(700); out.longTasks = long.slice(); long.length = 0;
  return out;
};
window.uvOne = async function (field, value) {
  const el = document.getElementsByName(field)[0], wait = ms => new Promise(r => setTimeout(r, ms)), long = [];
  const o = new PerformanceObserver(l => l.getEntries().forEach(e => long.push(Math.round(e.duration)))); o.observe({ entryTypes: ['longtask'] });
  const a = [];
  for (let i = 0; i < 5; i++) { el.value = ''; el.dispatchEvent(new Event('input', { bubbles: true })); await wait(50); el.focus(); const t = performance.now(); el.value = value; const s = performance.now() - t; el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); el.blur(); document.body.offsetHeight; a.push(performance.now() - t - s); await wait(600); }
  a.sort((x, y) => x - y); const m = document.getElementById('uvalidate-msg-' + field);
  return { length: value.length, ms: +a[2].toFixed(1), max: +a[4].toFixed(1), longTasks: long, chips: m ? m.querySelectorAll('span').length : 0, text: m ? m.innerText.slice(0, 160) : null, nodes: m ? m.getElementsByTagName('*').length : 0, height: m ? m.offsetHeight : 0 };
};
