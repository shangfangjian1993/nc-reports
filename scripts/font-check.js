#!/usr/bin/env node
/**
 * 读真实 Nextcloud 页面里各元素的 computed 字体与关键尺寸。
 * 用法：node font_probe.js <uid> <appPass>
 */
const { spawn } = require('child_process');
const http = require('http');

const [uid, pass] = process.argv.slice(2);
const PORT = 9366;
const AUTH = 'Basic ' + Buffer.from(`${uid}:${pass}`).toString('base64');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function getJson(p) {
  return new Promise((res, rej) => {
    http.get({ host: '127.0.0.1', port: PORT, path: p }, (r) => {
      let b = '';
      r.on('data', (c) => (b += c));
      r.on('end', () => { try { res(JSON.parse(b)); } catch (e) { rej(e); } });
    }).on('error', rej);
  });
}

(async () => {
  const chrome = spawn('/usr/bin/chromium', [
    '--headless=new', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage',
    '--ignore-certificate-errors', '--no-first-run', '--hide-scrollbars',
    '--window-size=1440,900', `--remote-debugging-port=${PORT}`,
    '--remote-allow-origins=*', '--user-data-dir=/tmp/cdpf' + Date.now(), 'about:blank',
  ], { stdio: 'ignore' });

  try {
    for (let i = 0; i < 40; i++) { try { await getJson('/json/version'); break; } catch (e) { await sleep(250); } }
    const tabs = await getJson('/json/list');
    const ws = new WebSocket((tabs.find((t) => t.type === 'page') || tabs[0]).webSocketDebuggerUrl);
    await new Promise((r, j) => { ws.addEventListener('open', r); ws.addEventListener('error', j); });

    let id = 0;
    const pending = new Map();
    ws.addEventListener('message', (ev) => {
      const m = JSON.parse(ev.data);
      if (m.id && pending.has(m.id)) { const { resolve } = pending.get(m.id); pending.delete(m.id); resolve(m.result); }
    });
    const send = (method, params = {}) => new Promise((resolve) => {
      const i = ++id; pending.set(i, { resolve }); ws.send(JSON.stringify({ id: i, method, params }));
    });
    const evalJs = async (expression) => {
      const r = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
      if (r.exceptionDetails) throw new Error(r.exceptionDetails.text);
      return r.result.value;
    };

    await send('Network.enable');
    await send('Network.setExtraHTTPHeaders', { headers: { Authorization: AUTH } });
    await send('Page.enable');
    await send('Runtime.enable');
    await send('Page.navigate', { url: 'https://10.0.0.8:10443/apps/reports/projects' });
    await sleep(6000);

    const out = await evalJs(`
      (function () {
        var rootCs = getComputedStyle(document.documentElement);
        var bodyCs = getComputedStyle(document.body);
        function probe(sel) {
          var e = document.querySelector(sel);
          if (!e) return null;
          var cs = getComputedStyle(e);
          return {
            fontFamily: cs.fontFamily.slice(0, 200),
            fontSize: cs.fontSize,
            lineHeight: cs.lineHeight,
            fontWeight: cs.fontWeight,
          };
        }
        return {
          vars: {
            fontFace: rootCs.getPropertyValue('--font-face').trim().slice(0, 260),
            defaultFontSize: rootCs.getPropertyValue('--default-font-size').trim(),
            defaultLineHeight: rootCs.getPropertyValue('--default-line-height').trim(),
          },
          body: { fontFamily: bodyCs.fontFamily.slice(0, 200), fontSize: bodyCs.fontSize, lineHeight: bodyCs.lineHeight },
          mrf: probe('.mrf'),
          navLink: probe('.mrf-nav-link'),
          navTitle: probe('.mrf-nav-title'),
          panelHead: probe('.mrf-panel-head h2, .mrf-panel h2, .mrf-panel h3'),
          prowName: probe('.mrf-prow-name'),
          prowDesc: probe('.mrf-prow-desc'),
          btn: probe('.mrf-btn'),
          kpiNum: probe('.mrf-kpi b, .mrf-deptcard-main b'),
          firstBtn: (function () {
            var b = document.querySelector('.mrf-btn');
            if (!b) return null;
            var cs = getComputedStyle(b);
            // 找出所有命中该元素的 font-weight 规则
            var rules = [];
            for (var i = 0; i < document.styleSheets.length; i++) {
              var ss = document.styleSheets[i];
              var rs;
              try { rs = ss.cssRules; } catch (e) { continue; }
              if (!rs) continue;
              for (var j = 0; j < rs.length; j++) {
                var r = rs[j];
                if (!r.selectorText || !r.style || !r.style.fontWeight) continue;
                try {
                  if (b.matches(r.selectorText)) {
                    rules.push(r.selectorText.slice(0, 70) + ' → ' + r.style.fontWeight);
                  }
                } catch (e) {}
              }
            }
            return {
              html: b.outerHTML.slice(0, 120),
              weight: cs.fontWeight,
              matchingRules: rules.slice(0, 8)
            };
          })(),
        };
      })()
    `);
    console.log(JSON.stringify(out, null, 2));
    ws.close();
  } catch (e) {
    console.error('err', e.message);
  } finally {
    chrome.kill('SIGKILL');
    process.exit(0);
  }
})();
