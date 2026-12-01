#!/usr/bin/env node
/**
 * 用 CDP 驱动 headless Chromium，带 Basic Auth 看真实 Nextcloud 页面。
 *
 * 为什么不用网页登录：
 *   - Nextcloud 网页登录密码未知（NAS 的 SSH 走密钥登录，与 Nextcloud 账号无关）
 *   - app password 不能用于网页登录表单
 *   - 但 app password 的 Basic Auth 对页面和 API 都有效（curl 实测 200）
 *
 * 所以：给所有请求注入 Authorization 头，页面和它的 fetch 都会带上凭据，
 * 这样看到的就是真实渲染，不再是「加载失败: Failed to fetch」。
 *
 * 用法：node shoot2.js <baseUrl> <user> <appPass> <path> <out.png> [W] [H]
 */
const { spawn } = require('child_process');
const http = require('http');
const fs = require('fs');

const [baseUrl, user, pass, pagePath, out, W = '1440', H = '900'] = process.argv.slice(2);
const PORT = 9344;
const AUTH = 'Basic ' + Buffer.from(`${user}:${pass}`).toString('base64');

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function getJson(path) {
  return new Promise((resolve, reject) => {
    http
      .get({ host: '127.0.0.1', port: PORT, path }, (res) => {
        let b = '';
        res.on('data', (c) => (b += c));
        res.on('end', () => {
          try {
            resolve(JSON.parse(b));
          } catch (e) {
            reject(e);
          }
        });
      })
      .on('error', reject);
  });
}

class CDP {
  constructor(ws) {
    this.ws = ws;
    this.id = 0;
    this.pending = new Map();
    ws.addEventListener('message', (ev) => {
      const m = JSON.parse(ev.data);
      if (m.id && this.pending.has(m.id)) {
        const { resolve, reject } = this.pending.get(m.id);
        this.pending.delete(m.id);
        m.error ? reject(new Error(JSON.stringify(m.error))) : resolve(m.result);
      }
    });
  }
  send(method, params = {}) {
    const id = ++this.id;
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
      setTimeout(() => {
        if (this.pending.has(id)) {
          this.pending.delete(id);
          reject(new Error('timeout ' + method));
        }
      }, 40000);
    });
  }
  async eval(expression) {
    const r = await this.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.text);
    return r.result && r.result.value;
  }
}

(async () => {
  const chrome = spawn(
    '/usr/bin/chromium',
    [
      '--headless=new', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage',
      '--disable-crash-reporter', '--disable-breakpad', '--no-first-run', '--hide-scrollbars',
      '--ignore-certificate-errors', '--allow-insecure-localhost',
      `--window-size=${W},${H}`, `--remote-debugging-port=${PORT}`,
      '--remote-allow-origins=*', '--user-data-dir=/tmp/cdp2-' + Date.now(), 'about:blank',
    ],
    { stdio: 'ignore' }
  );

  let ok = false;
  try {
    let ver = null;
    for (let i = 0; i < 40; i++) {
      try { ver = await getJson('/json/version'); break; } catch (e) { await sleep(250); }
    }
    if (!ver) throw new Error('CDP 未就绪');

    const tabs = await getJson('/json/list');
    const target = tabs.find((t) => t.type === 'page') || tabs[0];
    const ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((r, j) => { ws.addEventListener('open', r); ws.addEventListener('error', j); });
    const cdp = new CDP(ws);

    await cdp.send('Page.enable');
    await cdp.send('Runtime.enable');
    await cdp.send('Network.enable');
    // 关键：所有请求都带 Basic Auth
    await cdp.send('Network.setExtraHTTPHeaders', { headers: { Authorization: AUTH } });
    await cdp.send('Emulation.setDeviceMetricsOverride', {
      width: +W, height: +H, deviceScaleFactor: 1, mobile: false,
    });

    const errors = [];
    ws.addEventListener('message', (ev) => {
      const m = JSON.parse(ev.data);
      if (m.method === 'Runtime.exceptionThrown') {
        errors.push((m.params.exceptionDetails.exception?.description || '').slice(0, 200));
      }
    });

    await cdp.send('Page.navigate', { url: baseUrl + pagePath });
    await sleep(6000);

    const diag = await cdp.eval(`
      (function () {
        var d = {}, q = function (s) { return document.querySelector(s); };
        d.url = location.pathname; d.title = document.title;
        var nav = q('.mrf-nav');
        if (nav) {
          var r = nav.getBoundingClientRect(), cs = getComputedStyle(nav);
          d.nav = { w: Math.round(r.width), bg: cs.backgroundColor, pad: cs.padding };
        }
        var main = q('.mrf-main');
        if (main) { var mr = main.getBoundingClientRect(); d.main = { w: Math.round(mr.width) }; }
        var link = q('.mrf-nav-link');
        if (link) {
          var lr = link.getBoundingClientRect(), lcs = getComputedStyle(link);
          d.link = { h: Math.round(lr.height), font: lcs.fontSize, color: lcs.color, pad: lcs.padding, gap: lcs.gap };
        }
        var act = q('.mrf-nav-link.is-active');
        if (act) d.active = { bg: getComputedStyle(act).backgroundColor, color: getComputedStyle(act).color };
        var scroll = q('.mrf-scroll');
        if (scroll) d.scrollBg = getComputedStyle(scroll).backgroundColor;
        d.hasToolbar = !!q('.mrf-toolbar');
        d.bodyBgImage = getComputedStyle(document.body).backgroundImage.slice(0, 60);
        d.viewText = (q('#mrf-view') ? q('#mrf-view').innerText : '').replace(/\\s+/g, ' ').slice(0, 120);
        var box = function (sel) {
          var e = q(sel); if (!e) return null;
          var r = e.getBoundingClientRect();
          return { top: Math.round(r.top), h: Math.round(r.height), bottom: Math.round(r.bottom) };
        };
        d.heights = {
          vh: window.innerHeight,
          html: box('html'), body: box('body'), content: box('#content'),
          scroll: box('.mrf-scroll'), mrf: box('.mrf'), nav: box('.mrf-nav')
        };
        d.bodyHeightVar = getComputedStyle(document.documentElement).getPropertyValue('--body-height').trim();
        d.headerHeightVar = getComputedStyle(document.documentElement).getPropertyValue('--header-height').trim();
        d.contentCss = (function () {
          var e = q('#content'); if (!e) return null;
          var cs = getComputedStyle(e);
          return { h: cs.height, mt: cs.marginTop, pos: cs.position, overflow: cs.overflow };
        })();
        return d;
      })()
    `);
    console.log(JSON.stringify(diag, null, 2));
    if (errors.length) console.log('JS 错误:', errors.slice(0, 3));

    const shot = await cdp.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    fs.writeFileSync(out, Buffer.from(shot.data, 'base64'));
    console.log('截图:', out, fs.statSync(out).size);
    ok = true;
    ws.close();
  } catch (e) {
    console.error('失败:', e.message);
  } finally {
    chrome.kill('SIGKILL');
    process.exit(ok ? 0 : 1);
  }
})();
