/*
 * Teleconsultation call screen, shared by the three entry points (provider portal, member portal, public /visio/<token>
 * link): built-in peer-to-peer video (WebRTC) + text chat, signalling by short polling of the site's API
 * (src/core/Teleconsultations.php: hello / offer / answer / candidate / bye / chat).
 *
 *   const call = TeleconsultCall.mount(element, {
 *     signalUrl,            // GET ?init=1 | ?after=N, POST {kind, payload}
 *     role,                 // 'prestataire' (caller: makes the offers) | 'adherent' (callee: answers)
 *     csrf,                 // X-CSRF-TOKEN value or function (portals); none for the public link
 *     peerLabel, selfLabel, // names shown in the status and the chat
 *     lienExterne,          // external meeting link: shown instead of the built-in video (the chat stays)
 *     showLeave, leaveLabel, onLeave(), onEtat(etat), onEnded(etat), onState(state)
 *   });
 *   call.destroy();         // leaves (bye), stops the camera and the microphone, removes the screen
 *   call.finish();          // the host ended it on the server: same without the bye
 *
 * Negotiation: strict roles. Each page has a random sid; a page that arrives says hello. The provider answers a member's
 * hello with an offer addressed to that sid; the member answers a provider's hello with a hello (so a refresh on either
 * side renegotiates), and an offer with an answer. ICE candidates are batched (fewer posts: the server limits them) and
 * the remote ones are buffered until the remote description is set. A failed connection is restarted by the provider
 * (ICE restart, then a new connection with a new sid); the member asks for it with a hello. Camera refused or absent:
 * audio only, else receive-only, with a French explanation; the chat works without any camera. Polling slows down when
 * the tab is hidden or the call is connected, and backs off on errors. Tracks are stopped when leaving or unloading.
 * No innerHTML with data: every text goes through textContent.
 */
(function () {
  'use strict';
  if (window.TeleconsultCall) return;

  var NS = 'http://www.w3.org/2000/svg';
  var ICONS = {
    mic: 'M12 14a3 3 0 0 0 3-3V5a3 3 0 1 0-6 0v6a3 3 0 0 0 3 3zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.92V21h2v-3.08A7 7 0 0 0 19 11h-2z',
    micOff: 'M19 11h-2a5 5 0 0 1-.78 2.68l1.45 1.45A6.96 6.96 0 0 0 19 11zM15 11.17V5a3 3 0 0 0-5.94-.6L15 10.34zM4.27 3 3 4.27l6 6V11a3 3 0 0 0 4.52 2.59l1.48 1.48A5 5 0 0 1 7 11H5a7 7 0 0 0 6 6.92V21h2v-3.08a6.9 6.9 0 0 0 2.98-1.06L19.73 21 21 19.73 4.27 3z',
    cam: 'M17 10.5V7a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-3.5l4 4v-11l-4 4z',
    camOff: 'M21 6.5l-4 4V7a1 1 0 0 0-1-1H9.82L21 17.18V6.5zM3.27 2 2 3.27 4.73 6H4a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h12c.21 0 .39-.08.55-.18L19.73 21 21 19.73 3.27 2z',
    hangup: 'M12 9c-1.6 0-3.15.25-4.6.72v3.1c0 .39-.23.74-.56.9-.98.49-1.87 1.12-2.66 1.85-.18.18-.43.28-.7.28-.28 0-.53-.11-.71-.29L.29 13.08a1 1 0 0 1 0-1.41C3.34 8.78 7.46 7 12 7s8.66 1.78 11.71 4.67a1 1 0 0 1 0 1.41l-2.48 2.48c-.18.18-.43.29-.71.29-.27 0-.52-.1-.7-.28-.79-.74-1.69-1.36-2.67-1.85a1 1 0 0 1-.56-.9v-3.1C15.15 9.25 13.6 9 12 9z',
    send: 'M2.01 21 23 12 2.01 3 2 10l15 2-15 2z',
    link: 'M3.9 12a3.1 3.1 0 0 1 3.1-3.1h4V7H7a5 5 0 0 0 0 10h4v-1.9H7A3.1 3.1 0 0 1 3.9 12zM8 13h8v-2H8v2zm9-6h-4v1.9h4a3.1 3.1 0 0 1 0 6.2h-4V17h4a5 5 0 0 0 0-10z'
  };
  var CSS = [
    '.tlc{color:#1a2a2a;font-size:14px;line-height:1.4}',
    '.tlc *{box-sizing:border-box}',
    '.tlc-grid{display:grid;grid-template-columns:minmax(0,2fr) minmax(250px,1fr);gap:12px;align-items:start}',
    '@media (max-width:760px){.tlc-grid{grid-template-columns:minmax(0,1fr)}}',
    '.tlc-stage{position:relative;background:#0f1c1c;border-radius:12px;overflow:hidden;aspect-ratio:16/10;min-height:200px;width:100%}',
    '@media (max-width:760px){.tlc-stage{aspect-ratio:4/3}}',
    '.tlc-remote{width:100%;height:100%;object-fit:contain;background:#0f1c1c;display:block}',
    '.tlc-local{position:absolute;right:10px;bottom:10px;width:28%;max-width:190px;min-width:90px;aspect-ratio:4/3;object-fit:cover;border-radius:8px;border:2px solid rgba(255,255,255,.75);background:#203030;transform:scaleX(-1)}',
    '.tlc-local[hidden]{display:none}',
    '.tlc-overlay{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;color:#eef5f4;text-align:center;padding:16px 16px 40px;font-size:15px;background:rgba(15,28,28,.6)}',
    '.tlc-overlay[hidden]{display:none}',
    '.tlc-badge{position:absolute;left:10px;top:10px;background:rgba(0,0,0,.55);color:#fff;font-size:12px;padding:3px 10px;border-radius:999px}',
    '.tlc-badge.ok:before{content:"";display:inline-block;width:8px;height:8px;border-radius:50%;background:#2ecc71;margin-right:6px;vertical-align:1px}',
    '.tlc-controls{display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin-top:10px}',
    '.tlc-btn{display:inline-flex;align-items:center;gap:6px;border:1px solid #d5dbe0;background:#fff;color:#1a3a3a;border-radius:999px;padding:8px 14px;font:inherit;font-size:14px;cursor:pointer;line-height:1.2}',
    '.tlc-btn svg{width:18px;height:18px;fill:currentColor;flex-shrink:0}',
    '.tlc-btn[aria-pressed="true"]{background:#fdecea;border-color:#f5c2bd;color:#b3261e}',
    '.tlc-btn.tlc-danger{background:#d93025;border-color:#d93025;color:#fff}',
    '.tlc-btn.tlc-primary{background:var(--primary-dark,#25b890);border-color:var(--primary-dark,#25b890);color:#fff;text-decoration:none}',
    '.tlc-btn:disabled{opacity:.5;cursor:not-allowed}',
    '.tlc-btn:focus-visible{outline:3px solid var(--primary,#2dd4a8);outline-offset:2px}',
    '.tlc-notice{margin-top:10px;padding:10px 12px;border-radius:10px;background:#fff3e0;color:#7a4b00;font-size:13px}',
    '.tlc-notice.tlc-err{background:#fce4ec;color:#9f1d1d}',
    '.tlc-notice[hidden]{display:none}',
    '.tlc-external{background:#f3f8f7;border:1px dashed #b8d8cf;border-radius:12px;padding:24px 16px;text-align:center}',
    '.tlc-external p{margin:0 0 12px}',
    '.tlc-chat{display:flex;flex-direction:column;border:1px solid #e3e7ea;border-radius:12px;background:#fff;color:#1a2a2a;height:420px;max-height:70vh}',
    '@media (max-width:760px){.tlc-chat{height:320px}}',
    '.tlc-chat-title{padding:10px 12px;border-bottom:1px solid #eef1f3;font-weight:600;color:#1a3a3a;display:flex;justify-content:space-between;gap:8px}',
    '.tlc-chat-title .tlc-new{color:var(--primary-dark,#25b890);font-weight:600;font-size:12px}',
    '.tlc-msgs{flex:1;overflow-y:auto;padding:10px 12px;display:flex;flex-direction:column;gap:8px}',
    '.tlc-msg{max-width:88%;padding:7px 10px;border-radius:12px;white-space:pre-wrap;overflow-wrap:anywhere;background:#f1f4f6;align-self:flex-start}',
    '.tlc-msg.tlc-mine{align-self:flex-end;background:#e3f6ee}',
    '.tlc-msg.tlc-pending{opacity:.7}',
    '.tlc-msg.tlc-failed{background:#fce4ec}',
    '.tlc-meta{display:block;font-size:11px;color:#5f6f6f;margin-bottom:2px}',
    '.tlc-empty{color:#6b7b7b;font-size:13px;text-align:center;margin:auto;padding:8px}',
    '.tlc-form{display:flex;gap:6px;padding:8px;border-top:1px solid #eef1f3;align-items:flex-end}',
    '.tlc-form textarea{flex:1;resize:none;border:1px solid #d5dbe0;border-radius:10px;padding:8px 10px;font:inherit;min-height:40px;max-height:110px;background:#fff;color:#1a2a2a}',
    '.tlc-form textarea:disabled{background:#f4f6f7}',
    '.tlc-form .tlc-btn{padding:9px 12px}',
    '.tlc-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
  ].join('\n');

  function ensureStyle() {
    if (document.getElementById('tlc-style')) return;
    var s = document.createElement('style');
    s.id = 'tlc-style';
    s.textContent = CSS;
    (document.head || document.documentElement).appendChild(s);
  }

  /** Element with properties (class, text, attrs, on*) and children (no HTML parsing). */
  function h(tag, props) {
    var el = document.createElement(tag);
    props = props || {};
    Object.keys(props).forEach(function (k) {
      var v = props[k];
      if (k === 'class') el.className = v;
      else if (k === 'text') el.textContent = v;
      else if (k === 'attrs') Object.keys(v).forEach(function (a) { el.setAttribute(a, v[a]); });
      else if (k.indexOf('on') === 0 && typeof v === 'function') el.addEventListener(k.slice(2), v);
      else el[k] = v;
    });
    for (var i = 2; i < arguments.length; i++) {
      var c = arguments[i];
      if (c == null || c === false) continue;
      (Array.isArray(c) ? c : [c]).forEach(function (x) { if (x != null) el.appendChild(typeof x === 'string' ? document.createTextNode(x) : x); });
    }
    return el;
  }

  function icon(name) {
    var svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    var p = document.createElementNS(NS, 'path');
    p.setAttribute('d', ICONS[name] || '');
    svg.appendChild(p);
    return svg;
  }

  function setButton(btn, iconName, label) {
    btn.textContent = '';
    btn.appendChild(icon(iconName));
    btn.appendChild(h('span', { text: label }));
  }

  function randomId() {
    var a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }

  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  function hhmm(date) {
    return ('0' + date.getHours()).slice(-2) + ':' + ('0' + date.getMinutes()).slice(-2);
  }

  /** French explanation of a getUserMedia failure (or of a browser without video). */
  function mediaErrorMessage(err) {
    var name = (err && err.name) || '';
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError' || name === 'SecurityError') {
      return "Accès à la caméra et au micro refusé. Pour vous montrer, autorisez-les dans les réglages du navigateur (icône à gauche de l'adresse) puis rechargez la page. Vous pouvez quand même voir et entendre votre interlocuteur, et écrire dans la messagerie.";
    }
    if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') {
      return "Aucune caméra ni aucun micro n'a été trouvé sur cet appareil. Vous pouvez voir et entendre votre interlocuteur, et échanger par écrit.";
    }
    if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') {
      return "La caméra ou le micro est déjà utilisé par une autre application, ou bloqué par le système. Fermez cette application puis rechargez la page. La messagerie reste disponible.";
    }
    if (name === 'insecure') return "La vidéo demande une connexion sécurisée (adresse commençant par https://). La messagerie reste disponible.";
    if (name === 'unsupported') return "Ce navigateur ne permet pas la vidéo. Utilisez une version récente de Chrome, Safari, Firefox ou Edge. La messagerie reste disponible.";
    return "La caméra et le micro n'ont pas pu être démarrés" + (name ? ' (' + name + ')' : '') + '. La messagerie reste disponible.';
  }

  function Call(root, opts) {
    this.opts = Object.assign({ role: 'adherent', peerLabel: 'votre interlocuteur', selfLabel: 'Vous', showLeave: true, leaveLabel: "Quitter l'appel" }, opts || {});
    if (!this.opts.signalUrl) throw new Error('TeleconsultCall: signalUrl is required');
    this.isCaller = this.opts.role === 'prestataire';
    this.external = typeof this.opts.lienExterne === 'string' && /^https:\/\//i.test(this.opts.lienExterne) ? this.opts.lienExterne : null;
    this.sid = randomId();
    this.generation = 0;
    this.peerSid = null;
    this.pc = null;
    this.localStream = null;
    this.remoteStream = null;
    this.remoteQueue = [];
    this.outCandidates = [];
    this.candTimer = null;
    this.queue = [];
    this.flushing = false;
    this.after = 0;
    this.stopped = false;
    this.left = false;
    this.started = false;
    this.rtc = false;
    this.pollTimer = null;
    this.polling = false;
    this.errors = 0;
    this.iceServers = [];
    this.restarts = 0;
    this.failures = 0;
    this.discTimer = null;
    this.offerAt = 0;
    this.oid = 0;
    this.lastRecover = 0;
    this.chatIds = {};
    this.chatMax = 2000;
    this.state = 'init';
    // Diagnostics for support: localStorage.tlcDebug = '1' logs the negotiation in the browser console (no payloads).
    try { this.debug = !!this.opts.debug || window.localStorage.getItem('tlcDebug') === '1'; } catch (e) { this.debug = !!this.opts.debug; }
    ensureStyle();
    this.build(root);
    var self = this;
    this._onPageHide = function () { self.leave(true); };
    this._onPageShow = function (e) { if (e.persisted && self.left) location.reload(); };
    this._onVisible = function () { if (!document.hidden && !self.stopped) self.schedulePoll(0); };
    window.addEventListener('pagehide', this._onPageHide);
    window.addEventListener('pageshow', this._onPageShow);
    document.addEventListener('visibilitychange', this._onVisible);
    this.start();
  }

  Call.prototype.build = function (root) {
    var self = this;
    this.root = root;
    root.textContent = '';
    this.badge = h('span', { class: 'tlc-badge', text: 'Connexion…' });
    this.remoteVideo = h('video', { class: 'tlc-remote', autoplay: true, attrs: { playsinline: '', 'aria-label': 'Vidéo de ' + this.opts.peerLabel } });
    this.remoteVideo.playsInline = true;
    this.localVideo = h('video', { class: 'tlc-local', autoplay: true, muted: true, hidden: true, attrs: { playsinline: '', muted: '', 'aria-label': 'Votre vidéo' } });
    this.localVideo.muted = true;
    this.localVideo.playsInline = true;
    this.overlayText = h('div', { text: 'Préparation…' });
    this.soundBtn = h('button', { type: 'button', class: 'tlc-btn', hidden: true, onclick: function () { self.playRemote(); } });
    setButton(this.soundBtn, 'mic', 'Activer le son');
    this.skipBtn = h('button', { type: 'button', class: 'tlc-btn', hidden: true, text: 'Continuer sans caméra', onclick: function () { if (self.skipMedia) self.skipMedia(); } });
    this.overlay = h('div', { class: 'tlc-overlay', attrs: { role: 'status' } }, this.overlayText, this.soundBtn, this.skipBtn);
    this.stage = h('div', { class: 'tlc-stage' }, this.remoteVideo, this.localVideo, this.overlay, this.badge);
    this.micBtn = h('button', { type: 'button', class: 'tlc-btn', disabled: true, onclick: function () { self.toggle('audio'); } });
    this.camBtn = h('button', { type: 'button', class: 'tlc-btn', disabled: true, onclick: function () { self.toggle('video'); } });
    this.leaveBtn = this.opts.showLeave ? h('button', { type: 'button', class: 'tlc-btn tlc-danger', onclick: function () { self.leave(false); if (self.opts.onLeave) self.opts.onLeave(); } }) : null;
    if (this.leaveBtn) setButton(this.leaveBtn, 'hangup', this.opts.leaveLabel);
    this.controls = h('div', { class: 'tlc-controls' }, this.micBtn, this.camBtn, this.leaveBtn);
    this.notice = h('div', { class: 'tlc-notice', hidden: true, attrs: { role: 'alert' } });
    this.netNotice = h('div', { class: 'tlc-notice', hidden: true });
    var main;
    if (this.external) {
      var open = h('a', { class: 'tlc-btn tlc-primary', href: this.external, target: '_blank', rel: 'noopener noreferrer' });
      setButton(open, 'link', 'Ouvrir la visioconférence');
      main = h('div', { class: 'tlc-main' },
        h('div', { class: 'tlc-external' },
          h('p', { text: 'Cette téléconsultation se tient sur une visioconférence externe : ouvrez-la dans un nouvel onglet.' }),
          open,
          h('p', { class: 'tlc-meta', text: 'La messagerie ci-contre reste disponible pendant la consultation.', attrs: { style: 'margin:12px 0 0' } })),
        this.leaveBtn ? h('div', { class: 'tlc-controls' }, this.leaveBtn) : null, this.notice, this.netNotice);
    } else {
      main = h('div', { class: 'tlc-main' }, this.stage, this.controls, this.notice, this.netNotice);
    }
    this.msgs = h('div', { class: 'tlc-msgs', attrs: { 'aria-live': 'polite' } });
    this.emptyChat = h('div', { class: 'tlc-empty', text: 'Aucun message. Vous pouvez écrire ici, même sans caméra.' });
    this.msgs.appendChild(this.emptyChat);
    this.newFlag = h('span', { class: 'tlc-new', hidden: true, text: 'Nouveau message' });
    this.input = h('textarea', { rows: 1, maxLength: 2000, placeholder: 'Écrire un message…', attrs: { 'aria-label': 'Message' } });
    this.input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); self.sendChat(); }
    });
    this.input.addEventListener('focus', function () { self.newFlag.hidden = true; });
    this.sendBtn = h('button', { type: 'submit', class: 'tlc-btn tlc-primary', attrs: { 'aria-label': 'Envoyer' } });
    this.sendBtn.appendChild(icon('send'));
    this.form = h('form', { class: 'tlc-form', onsubmit: function (e) { e.preventDefault(); self.sendChat(); } }, this.input, this.sendBtn);
    this.chat = h('div', { class: 'tlc-chat' }, h('div', { class: 'tlc-chat-title' }, h('span', { text: 'Messagerie' }), this.newFlag), this.msgs, this.form);
    this.wrap = h('div', { class: 'tlc', attrs: { 'data-tlc': 'call' } }, h('div', { class: 'tlc-grid' }, main, this.chat));
    root.appendChild(this.wrap);
    this.updateControls();
  };

  // ── Server ─────────────────────────────────────────

  Call.prototype.headers = function (json) {
    var headers = { Accept: 'application/json' };
    if (json) headers['Content-Type'] = 'application/json';
    var c = typeof this.opts.csrf === 'function' ? this.opts.csrf() : this.opts.csrf;
    if (c) headers['X-CSRF-TOKEN'] = c;
    return headers;
  };

  Call.prototype.request = function (method, query, body) {
    var url = this.opts.signalUrl + (query ? (this.opts.signalUrl.indexOf('?') >= 0 ? '&' : '?') + query : '');
    var ctrl = window.AbortController ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 15000) : null;
    return fetch(url, {
      method: method, credentials: 'same-origin', cache: 'no-store', headers: this.headers(method !== 'GET'),
      body: body ? JSON.stringify(body) : undefined, signal: ctrl ? ctrl.signal : undefined
    }).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (data) {
        if (!res.ok) {
          var err = new Error((data && data.error) || ('HTTP ' + res.status));
          err.status = res.status;
          err.data = data;
          throw err;
        }
        return data || {};
      });
    }).finally(function () { if (timer) clearTimeout(timer); });
  };

  /** Queues a message (sent in order; 429 waits, network errors retry with backoff). Resolves when stored. */
  Call.prototype.send = function (kind, data) {
    var self = this;
    if (this.stopped) return Promise.reject(new Error('stopped'));
    return new Promise(function (resolve, reject) {
      self.queue.push({ kind: kind, payload: Object.assign({ sid: self.sid }, data || {}), tries: 0, resolve: resolve, reject: reject });
      self.flush();
    });
  };

  Call.prototype.flush = async function () {
    if (this.flushing) return;
    this.flushing = true;
    try {
      while (this.queue.length && !this.stopped) {
        var item = this.queue[0];
        try {
          var r = await this.request('POST', null, { kind: item.kind, payload: item.payload });
          this.queue.shift();
          item.resolve(r);
        } catch (e) {
          if (e.status === 429) { await sleep(2000); continue; }
          if (e.status === 409) {
            var dropped = this.queue.splice(0);
            dropped.forEach(function (x) { x.reject(e); });
            if (e.data && e.data.etat) this.applyEtat(e.data.etat);
            break;
          }
          if (e.status === 401) { this.queue.splice(0).forEach(function (x) { x.reject(e); }); this.fatal(e); break; }
          if (e.status >= 400 && e.status < 500) { this.queue.shift(); item.reject(e); continue; }
          item.tries++;
          if (item.tries > 6) { this.queue.shift(); item.reject(e); continue; }
          await sleep(Math.min(8000, 500 * Math.pow(2, item.tries)));
        }
      }
    } finally {
      this.flushing = false;
    }
  };

  /** 'bye' that survives the page being closed (fetch keepalive). */
  Call.prototype.beacon = function (kind) {
    try {
      fetch(this.opts.signalUrl, {
        method: 'POST', keepalive: true, credentials: 'same-origin', headers: this.headers(true),
        body: JSON.stringify({ kind: kind, payload: { sid: this.sid } })
      }).catch(function () {});
    } catch (e) { /* page closing */ }
  };

  /** Session expired, access refused, teleconsultation gone: stops for good. */
  Call.prototype.fatal = function (e) {
    var s = e && e.status;
    if (s === 401) { this.end('Votre session a expiré : reconnectez-vous puis rouvrez la téléconsultation.'); return true; }
    if (s === 403 || s === 404) { this.end((e.data && e.data.error) || 'Téléconsultation inaccessible.'); return true; }
    return false;
  };

  Call.prototype.applyEtat = function (etat) {
    if (!etat) return true;
    this.etat = etat;
    try { if (this.opts.onEtat) this.opts.onEtat(etat); } catch (e) { /* host callback */ }
    if (etat.phase !== 'ouvert') {
      this.end(etat.message || 'Téléconsultation close.', etat);
      return false;
    }
    return true;
  };

  // ── Start, polling ─────────────────────────────────

  Call.prototype.start = async function () {
    var init = null;
    for (var attempt = 0; !this.stopped; attempt++) {
      try {
        init = await this.request('GET', 'init=1');
        this.netNotice.hidden = true;
        break;
      } catch (e) {
        if (this.fatal(e)) return;
        this.showNet('Connexion au serveur impossible : nouvel essai…');
        await sleep(Math.min(15000, 1000 * Math.pow(2, Math.min(attempt, 4))));
      }
    }
    if (this.stopped || !init) return;
    if (!this.applyEtat(init.etat)) return;
    this.iceServers = Array.isArray(init.ice_servers) ? init.ice_servers : [];
    this.after = Number(init.last_id) || 0;
    this.chatMax = Number(init.chat_max) || 2000;
    this.input.maxLength = this.chatMax;
    var self = this;
    (init.chat || []).forEach(function (m) { self.renderChat(m, true); });
    // Chat, polling and the end of the teleconsultation work at once, even while the camera prompt is open; the video
    // negotiation starts when the camera question is settled (hello).
    this.started = true;
    this.schedulePoll(0);
    if (!this.external) await this.openMedia();
    if (this.stopped) return;
    this.mediaReady = true;
    this.setState('waiting');
    if (this.rtc && !this.external) this.send('hello').catch(function () {});
  };

  Call.prototype.schedulePoll = function (delay) {
    clearTimeout(this.pollTimer);
    if (this.stopped || !this.started) return;
    if (delay === undefined) {
      delay = this.errors ? Math.min(15000, 1000 * Math.pow(2, Math.min(this.errors, 4)))
        : document.hidden ? 5000 : (this.state === 'connected' ? 2000 : 1000);
    }
    var self = this;
    this.pollTimer = setTimeout(function () { self.poll(); }, delay);
  };

  Call.prototype.poll = async function () {
    if (this.stopped || this.polling) return;
    this.polling = true;
    try {
      var r = await this.request('GET', 'after=' + this.after);
      this.errors = 0;
      this.netNotice.hidden = true;
      if (!this.applyEtat(r.etat)) return;
      var list = Array.isArray(r.messages) ? r.messages : [];
      for (var i = 0; i < list.length && !this.stopped; i++) {
        await this.handle(list[i]);
        this.after = Math.max(this.after, Number(list[i].id) || 0);
      }
      this.after = Math.max(this.after, Number(r.last_id) || 0);
      this.healthCheck();
    } catch (e) {
      if (this.fatal(e)) return;
      this.errors++;
      if (this.errors >= 3) this.showNet('Connexion au serveur instable : nouvel essai…');
    } finally {
      this.polling = false;
      if (!this.stopped) this.schedulePoll();
    }
  };

  Call.prototype.log = function () {
    if (this.debug && window.console) console.debug.apply(console, ['[téléconsultation ' + this.opts.role + ' ' + this.sid.slice(0, 6) + ']'].concat(Array.prototype.slice.call(arguments)));
  };

  Call.prototype.handle = async function (m) {
    var p = (m && m.payload) || {};
    if (!m || typeof m.kind !== 'string' || typeof p.sid !== 'string') return;
    this.log('reçu', m.id, m.kind, 'de', p.sid.slice(0, 6), p.to ? 'pour ' + p.to.slice(0, 6) : '', 'pc', this.pc ? this.pc.signalingState + '/' + this.pc.connectionState : '-');
    if (m.kind === 'chat') { this.renderChat(m, false); return; }
    // Before our own hello (camera question pending) the other side's signalling is not for us yet: our hello restarts it.
    if (!this.rtc || this.external || !this.mediaReady) return;
    try {
      if (this.isCaller) await this.callerHandle(m.kind, p);
      else await this.calleeHandle(m.kind, p);
    } catch (e) {
      if (window.console) console.warn('teleconsultation', m.kind, e);
    }
  };

  // ── Negotiation ────────────────────────────────────

  Call.prototype.callerHandle = async function (kind, p) {
    if (kind === 'hello') {
      var pc = this.pc;
      if (pc && this.peerSid === p.sid && pc.connectionState !== 'failed' && pc.signalingState !== 'closed') {
        if (pc.connectionState === 'connected' || Date.now() - this.offerAt < 10000) return; // already connected or negotiating
      }
      await this.makeOffer(p.sid, false);
    } else if (kind === 'answer') {
      if (p.to !== this.sid || p.sid !== this.peerSid || !this.pc || this.pc.signalingState !== 'have-local-offer') return;
      if (p.oid != null && p.oid !== this.oid) return; // answer to an older offer
      await this.pc.setRemoteDescription(p.sdp);
      await this.flushRemoteCandidates();
    } else if (kind === 'candidate') {
      if (p.to !== this.sid || p.sid !== this.peerSid) return;
      await this.addRemoteCandidates(p.candidates);
    } else if (kind === 'bye') {
      if (p.sid !== this.peerSid) return;
      this.closePeer();
      this.peerSid = null;
      this.setState('peer-left');
    }
  };

  Call.prototype.calleeHandle = async function (kind, p) {
    if (kind === 'hello') {
      if (p.sid === this.peerSid && this.pc && this.pc.connectionState === 'connected') return;
      if (p.sid !== this.peerSid) { this.closePeer(); this.peerSid = p.sid; }
      this.elsewhere = false;
      this.send('hello').catch(function () {});
      this.setState('connecting');
    } else if (kind === 'offer') {
      if (p.to !== this.sid) {
        // The provider now calls another page of the member (phone and computer): this one steps aside.
        if (!this.elsewhere) {
          this.elsewhere = true;
          this.closePeer();
          this.peerSid = p.sid;
          this.setState('elsewhere');
        }
        return;
      }
      this.elsewhere = false;
      var pc = this.pc;
      // Same provider page: renegotiation / ICE restart on the same connection; a new provider sid: a new connection.
      var fresh = !pc || this.peerSid !== p.sid || pc.signalingState === 'closed';
      if (fresh) pc = this.newPeer(p.sid);
      this.log('offre', fresh ? 'nouvelle connexion' : 'même connexion');
      await pc.setRemoteDescription(p.sdp);
      if (fresh && this.localStream) {
        var stream = this.localStream;
        stream.getTracks().forEach(function (t) { pc.addTrack(t, stream); }); // reuses the transceivers of the offer
      }
      await this.flushRemoteCandidates();
      var answer = await pc.createAnswer();
      if (pc !== this.pc) { this.log('réponse abandonnée (connexion remplacée)'); return; }
      await pc.setLocalDescription(answer);
      this.log('réponse envoyée');
      this.send('answer', { to: p.sid, oid: typeof p.oid === 'number' ? p.oid : undefined, sdp: { type: 'answer', sdp: pc.localDescription.sdp } }).catch(function () {});
      this.setState('connecting');
    } else if (kind === 'candidate') {
      if (p.to !== this.sid || p.sid !== this.peerSid) return;
      await this.addRemoteCandidates(p.candidates);
    } else if (kind === 'bye') {
      if (p.sid !== this.peerSid) return;
      this.closePeer();
      this.peerSid = null;
      this.setState('peer-left');
    }
  };

  /** Provider: an offer to the member page `peerSid` (iceRestart: on the same connection; else a new connection). */
  Call.prototype.makeOffer = async function (peerSid, iceRestart) {
    var pc = this.pc;
    if (!iceRestart || !pc || this.peerSid !== peerSid || pc.signalingState === 'closed') {
      // A new connection gets a new sid, so that the member starts a new one too (never mixes two DTLS sessions).
      if (this.generation++ > 0) this.sid = randomId();
      pc = this.newPeer(peerSid);
      var stream = this.localStream;
      var tracks = stream ? stream.getTracks() : [];
      ['audio', 'video'].forEach(function (kind) {
        var track = tracks.filter(function (t) { return t.kind === kind; })[0];
        if (track) pc.addTrack(track, stream);
        else pc.addTransceiver(kind, { direction: 'recvonly' }); // no camera / micro: still receive the member's
      });
    }
    var offer = await pc.createOffer(iceRestart ? { iceRestart: true } : undefined);
    if (pc !== this.pc) return;
    await pc.setLocalDescription(offer);
    this.offerAt = Date.now();
    this.oid++;
    this.send('offer', { to: peerSid, oid: this.oid, sdp: { type: 'offer', sdp: pc.localDescription.sdp } }).catch(function () {});
    this.setState('connecting');
  };

  Call.prototype.newPeer = function (peerSid) {
    var self = this;
    this.closePeer();
    this.peerSid = peerSid;
    var pc = new RTCPeerConnection({ iceServers: this.iceServers });
    this.pc = pc;
    this.remoteQueue = [];
    this.remoteStream = new MediaStream();
    this.remoteVideo.srcObject = this.remoteStream;
    pc.onicecandidate = function (e) {
      if (pc !== self.pc || !e.candidate || !e.candidate.candidate) return;
      self.queueCandidate(typeof e.candidate.toJSON === 'function' ? e.candidate.toJSON()
        : { candidate: e.candidate.candidate, sdpMid: e.candidate.sdpMid, sdpMLineIndex: e.candidate.sdpMLineIndex });
    };
    pc.ontrack = function (e) {
      if (pc !== self.pc || !self.remoteStream) return;
      if (self.remoteStream.getTracks().indexOf(e.track) < 0) self.remoteStream.addTrack(e.track);
      e.track.addEventListener('unmute', function () { self.refreshRemote(); });
      e.track.addEventListener('mute', function () { self.refreshRemote(); });
      e.track.addEventListener('ended', function () { self.refreshRemote(); });
      self.remoteVideo.srcObject = self.remoteStream;
      self.playRemote();
      self.refreshRemote();
    };
    var onState = function () { self.onPeerState(pc); };
    pc.addEventListener('connectionstatechange', onState);
    pc.addEventListener('iceconnectionstatechange', onState);
    return pc;
  };

  Call.prototype.queueCandidate = function (c) {
    var self = this;
    this.outCandidates.push(c);
    if (this.candTimer) return;
    this.candTimer = setTimeout(function flushCandidates() {
      self.candTimer = null;
      if (!self.peerSid || self.stopped) { self.outCandidates = []; return; }
      var batch = self.outCandidates.splice(0, 50);
      if (batch.length) self.send('candidate', { to: self.peerSid, candidates: batch }).catch(function () {});
      if (self.outCandidates.length) self.candTimer = setTimeout(flushCandidates, 250);
    }, 250);
  };

  function candidateInit(c) {
    var out = { candidate: c.candidate };
    if (c.sdpMid != null) out.sdpMid = c.sdpMid;
    if (c.sdpMLineIndex != null) out.sdpMLineIndex = c.sdpMLineIndex;
    if (c.usernameFragment != null) out.usernameFragment = c.usernameFragment;
    if (out.sdpMid == null && out.sdpMLineIndex == null) out.sdpMLineIndex = 0;
    return out;
  }

  Call.prototype.addRemoteCandidates = async function (list) {
    if (!Array.isArray(list)) return;
    for (var i = 0; i < list.length; i++) {
      var c = list[i];
      if (!c || typeof c.candidate !== 'string' || !c.candidate) continue;
      if (!this.pc) return;
      if (!this.pc.remoteDescription) { this.remoteQueue.push(c); continue; } // too early: kept until the description is set
      try { await this.pc.addIceCandidate(candidateInit(c)); } catch (e) { /* candidate of an older ICE generation */ }
    }
  };

  Call.prototype.flushRemoteCandidates = async function () {
    var pc = this.pc;
    var queued = this.remoteQueue;
    this.remoteQueue = [];
    for (var i = 0; i < queued.length && pc && pc === this.pc; i++) {
      try { await pc.addIceCandidate(candidateInit(queued[i])); } catch (e) { /* older generation */ }
    }
  };

  Call.prototype.onPeerState = function (pc) {
    if (pc !== this.pc || this.stopped) return;
    var ice = pc.iceConnectionState;
    var st = pc.connectionState || (ice === 'completed' ? 'connected' : ice === 'checking' ? 'connecting' : ice);
    var self = this;
    if (st === 'connected') {
      this.restarts = 0;
      this.failures = 0;
      clearTimeout(this.discTimer);
      if (this.failNotice) { this.notice.hidden = true; this.failNotice = false; }
      this.setState('connected');
    } else if (st === 'failed') {
      this.setState('reconnecting');
      this.recover();
    } else if (st === 'disconnected') {
      this.setState('reconnecting');
      clearTimeout(this.discTimer);
      this.discTimer = setTimeout(function () {
        var now = pc.connectionState || pc.iceConnectionState;
        if (self.pc === pc && (now === 'disconnected' || now === 'failed')) self.recover();
      }, 5000);
    } else if (st === 'connecting' || st === 'new' || st === 'checking') {
      if (this.state !== 'connected') this.setState('connecting');
    }
  };

  /** Connection lost: the provider restarts ICE (twice), then makes a new connection; the member asks for it (hello). */
  Call.prototype.recover = function () {
    if (this.stopped || !this.peerSid || this.elsewhere || Date.now() - this.lastRecover < 4000) return;
    this.lastRecover = Date.now();
    this.failures++;
    if (this.failures >= 4) {
      this.showNotice("La connexion vidéo n'aboutit pas (réseau trop restrictif ?). Nouvel essai en cours ; vous pouvez continuer par la messagerie.", false);
      this.failNotice = true;
    }
    if (this.isCaller) {
      this.restarts++;
      this.makeOffer(this.peerSid, this.restarts <= 2).catch(function (e) { if (window.console) console.warn('teleconsultation restart', e); });
    } else {
      this.send('hello').catch(function () {});
    }
  };

  /** After each poll: a connection left failed or disconnected (e.g. a lost network that came back) is recovered. */
  Call.prototype.healthCheck = function () {
    var pc = this.pc;
    if (!pc || !this.peerSid) return;
    var st = pc.connectionState || pc.iceConnectionState;
    if ((st === 'failed' || st === 'disconnected') && Date.now() - this.lastRecover > 10000) this.recover();
  };

  Call.prototype.closePeer = function () {
    if (this.pc) {
      var pc = this.pc;
      this.pc = null;
      pc.onicecandidate = null;
      pc.ontrack = null;
      try { pc.close(); } catch (e) { /* already closed */ }
    }
    this.outCandidates = [];
    clearTimeout(this.candTimer);
    this.candTimer = null;
    clearTimeout(this.discTimer);
    this.remoteQueue = [];
    if (this.remoteStream) this.remoteStream.getTracks().forEach(function (t) { t.stop(); });
    this.remoteStream = null;
    if (this.remoteVideo) this.remoteVideo.srcObject = null;
  };

  // ── Media ──────────────────────────────────────────

  Call.prototype.openMedia = async function () {
    if (!window.RTCPeerConnection) {
      this.showNotice(mediaErrorMessage({ name: 'unsupported' }), true);
      return;
    }
    this.rtc = true;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      this.showNotice(mediaErrorMessage({ name: window.isSecureContext === false ? 'insecure' : 'unsupported' }), true);
      this.updateControls();
      return;
    }
    this.setOverlay('Autorisez l\'accès à la caméra et au micro…');
    var md = navigator.mediaDevices;
    var self = this;
    try {
      // The browser's prompt may stay unanswered: "Continuer sans caméra" goes on without (receive-only + chat).
      var asked = md.getUserMedia({ audio: true, video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' } });
      this.skipBtn.hidden = false;
      var outcome = await Promise.race([
        asked.then(function (stream) { return { stream: stream }; }),
        new Promise(function (resolve) { self.skipMedia = function () { resolve({ skipped: true }); }; })
      ]);
      this.skipBtn.hidden = true;
      if (outcome.skipped || this.stopped) {
        if (outcome.stream) outcome.stream.getTracks().forEach(function (t) { t.stop(); });
        asked.then(function (late) { late.getTracks().forEach(function (t) { t.stop(); }); }, function () {});
        if (this.stopped) return; // ended or left while the prompt was open
        this.showNotice('Vous participez sans caméra ni micro : vous voyez et entendez votre interlocuteur, et pouvez lui écrire. Rechargez la page pour activer votre caméra.', false);
        this.updateControls();
        return;
      }
      this.localStream = outcome.stream;
    } catch (e1) {
      this.skipBtn.hidden = true;
      if (this.stopped) return;
      if (e1 && (e1.name === 'NotAllowedError' || e1.name === 'SecurityError' || e1.name === 'PermissionDeniedError')) {
        this.showNotice(mediaErrorMessage(e1), true);
      } else {
        try {
          this.localStream = await md.getUserMedia({ audio: true, video: false });
          var why = { NotFoundError: 'aucune caméra détectée', DevicesNotFoundError: 'aucune caméra détectée', NotReadableError: 'déjà utilisée par une autre application',
            TrackStartError: 'déjà utilisée par une autre application', AbortError: 'déjà utilisée par une autre application', OverconstrainedError: 'format vidéo non pris en charge' }[e1 && e1.name] || 'erreur ' + ((e1 && e1.name) || 'inconnue');
          this.showNotice('Caméra indisponible (' + why + ') : vous participez en audio seulement.', false);
        } catch (e2) {
          this.showNotice(mediaErrorMessage(e2 && e2.name === 'NotFoundError' && e1 ? e1 : e2), true);
        }
      }
    }
    if (this.stopped) { this.stopLocal(); return; }
    if (this.localStream) this.localVideo.srcObject = this.localStream;
    this.updateControls();
  };

  Call.prototype.stopLocal = function () {
    if (this.localStream) this.localStream.getTracks().forEach(function (t) { t.stop(); });
    this.localStream = null;
    if (this.localVideo) this.localVideo.srcObject = null;
  };

  Call.prototype.toggle = function (kind) {
    var s = this.localStream;
    var tracks = s ? (kind === 'audio' ? s.getAudioTracks() : s.getVideoTracks()) : [];
    if (!tracks.length) return;
    var on = !tracks[0].enabled;
    tracks.forEach(function (t) { t.enabled = on; });
    this.updateControls();
  };

  Call.prototype.updateControls = function () {
    var s = this.localStream;
    var a = s ? s.getAudioTracks() : [];
    var v = s ? s.getVideoTracks() : [];
    var off = this.stopped;
    this.micBtn.disabled = off || !a.length;
    this.micBtn.setAttribute('aria-pressed', a.length && !a[0].enabled ? 'true' : 'false');
    setButton(this.micBtn, a.length && a[0].enabled ? 'mic' : 'micOff', !a.length ? 'Pas de micro' : a[0].enabled ? 'Couper le micro' : 'Activer le micro');
    this.camBtn.disabled = off || !v.length;
    this.camBtn.setAttribute('aria-pressed', v.length && !v[0].enabled ? 'true' : 'false');
    setButton(this.camBtn, v.length && v[0].enabled ? 'cam' : 'camOff', !v.length ? 'Pas de caméra' : v[0].enabled ? 'Couper la caméra' : 'Activer la caméra');
    this.localVideo.hidden = off || !v.length || !v[0].enabled;
  };

  Call.prototype.playRemote = function () {
    var v = this.remoteVideo;
    var self = this;
    if (!v || !v.srcObject) return;
    var p = v.play();
    if (p && typeof p.then === 'function') {
      p.then(function () { self.soundBtn.hidden = true; }).catch(function (err) {
        if (err && err.name === 'NotAllowedError') self.soundBtn.hidden = false; // autoplay with sound blocked: one click
      });
    }
  };

  // ── Status, chat ───────────────────────────────────

  var STATE_TEXT = {
    init: function () { return 'Préparation…'; },
    waiting: function (peer) { return 'En attente de ' + peer + '…'; },
    connecting: function (peer) { return 'Connexion avec ' + peer + '…'; },
    connected: function () { return 'Connecté'; },
    reconnecting: function () { return 'Connexion interrompue : reconnexion…'; },
    'peer-left': function (peer) { return peer + " a quitté l'appel. Vous pouvez attendre son retour."; },
    elsewhere: function () { return 'La téléconsultation se poursuit sur un autre de vos appareils. Pour la reprendre ici, rechargez cette page.'; }
  };
  var BADGE_TEXT = { init: 'Préparation', waiting: 'En attente', connecting: 'Connexion…', connected: 'En ligne', reconnecting: 'Reconnexion…', 'peer-left': 'En attente', elsewhere: 'Autre appareil', ended: 'Terminé' };

  Call.prototype.setState = function (state) {
    var before = this.state;
    if (before !== state) this.log('état', before, '→', state);
    this.state = state;
    this.badge.textContent = BADGE_TEXT[state] || state;
    this.badge.classList.toggle('ok', state === 'connected');
    this.refreshRemote();
    if (before !== state) {
      if (state === 'connected' || before === 'connected') this.schedulePoll();
      try { if (this.opts.onState) this.opts.onState(state); } catch (e) { /* host callback */ }
    }
  };

  Call.prototype.setOverlay = function (text) {
    this.overlay.hidden = false;
    this.overlayText.textContent = text;
  };

  Call.prototype.refreshRemote = function () {
    if (this.state === 'ended' || (!this.mediaReady && !this.external)) return;
    var s = this.remoteStream;
    var video = s && s.getVideoTracks().some(function (t) { return t.readyState === 'live' && !t.muted; });
    if (this.state === 'connected') {
      if (video) { this.overlay.hidden = true; return; }
      this.setOverlay('Connecté — sans vidéo de ' + this.opts.peerLabel + ' (audio et messagerie).');
      return;
    }
    var f = STATE_TEXT[this.state];
    this.setOverlay(f ? f(this.opts.peerLabel) : '…');
  };

  Call.prototype.showNotice = function (text, isError) {
    this.notice.textContent = text;
    this.notice.className = 'tlc-notice' + (isError ? ' tlc-err' : '');
    this.notice.hidden = false;
  };

  Call.prototype.showNet = function (text) {
    this.netNotice.textContent = text;
    this.netNotice.hidden = false;
  };

  Call.prototype.renderChat = function (m, history) {
    var p = (m && m.payload) || {};
    if (typeof p.text !== 'string' || !p.text) return null;
    if (m.id) {
      if (this.chatIds[m.id]) return null;
      this.chatIds[m.id] = true;
    }
    if (this.emptyChat && this.emptyChat.parentNode) this.emptyChat.parentNode.removeChild(this.emptyChat);
    var at = typeof m.age === 'number' ? new Date(Date.now() - m.age * 1000) : new Date();
    var who = m.mine ? this.opts.selfLabel : this.opts.peerLabel;
    var el = h('div', { class: 'tlc-msg' + (m.mine ? ' tlc-mine' : '') }, h('span', { class: 'tlc-meta', text: who + ' · ' + hhmm(at) }), document.createTextNode(p.text));
    this.msgs.appendChild(el);
    this.msgs.scrollTop = this.msgs.scrollHeight;
    if (!m.mine && !history && document.activeElement !== this.input) this.newFlag.hidden = false;
    return el;
  };

  Call.prototype.sendChat = function () {
    var text = String(this.input.value || '').replace(/\r\n?/g, '\n').trim();
    if (!text || this.stopped || !this.started) return;
    if (text.length > this.chatMax) { this.showNotice('Message trop long (' + this.chatMax + ' caractères au plus).', true); return; }
    this.input.value = '';
    var el = this.renderChat({ mine: true, payload: { text: text } }, true);
    if (el) el.classList.add('tlc-pending');
    var meta = el ? el.querySelector('.tlc-meta') : null;
    this.send('chat', { text: text }).then(function () {
      if (el) el.classList.remove('tlc-pending');
    }).catch(function () {
      if (el) { el.classList.remove('tlc-pending'); el.classList.add('tlc-failed'); }
      if (meta) meta.textContent += ' — non envoyé';
    });
  };

  // ── End ────────────────────────────────────────────

  /** The teleconsultation is closed (ended, cancelled, expired) or inaccessible: everything stops, the message stays. */
  Call.prototype.end = function (message, etat) {
    if (this.stopped && this.state === 'ended') return;
    this.stopped = true;
    this.teardown();
    this.state = 'ended';
    this.badge.textContent = BADGE_TEXT.ended;
    this.badge.classList.remove('ok');
    this.setOverlay(message);
    this.soundBtn.hidden = true;
    this.skipBtn.hidden = true;
    if (this.skipMedia) this.skipMedia();
    this.input.disabled = true;
    this.sendBtn.disabled = true;
    this.input.placeholder = 'Messagerie fermée';
    if (this.leaveBtn) this.leaveBtn.disabled = true;
    this.showNotice(message, false);
    try { if (this.opts.onEnded) this.opts.onEnded(etat || null); } catch (e) { /* host callback */ }
  };

  Call.prototype.teardown = function () {
    clearTimeout(this.pollTimer);
    this.closePeer();
    this.stopLocal();
    this.queue.splice(0).forEach(function (x) { x.reject(new Error('stopped')); });
    this.updateControls();
  };

  /** Leaves the call (bye to the other side, camera and micro stopped); the teleconsultation itself stays open. */
  Call.prototype.leave = function (unloading) {
    if (this.left) return;
    this.left = true;
    if (!this.stopped && this.started && this.rtc && !this.external) this.beacon('bye');
    var wasStopped = this.stopped;
    this.stopped = true;
    if (this.skipMedia) this.skipMedia();
    this.teardown();
    if (!wasStopped && !unloading) {
      this.state = 'ended';
      this.badge.textContent = 'Hors ligne';
      this.badge.classList.remove('ok');
      this.setOverlay("Vous avez quitté l'appel.");
      this.input.disabled = true;
      this.sendBtn.disabled = true;
      if (this.leaveBtn) this.leaveBtn.disabled = true;
    }
  };

  /** The host ended the teleconsultation on the server: stop without a bye (the server refuses messages now), then remove. */
  Call.prototype.finish = function (message) {
    this.end(message || 'Téléconsultation terminée.', null);
    this.destroy();
  };

  Call.prototype.destroy = function () {
    this.leave(false);
    window.removeEventListener('pagehide', this._onPageHide);
    window.removeEventListener('pageshow', this._onPageShow);
    document.removeEventListener('visibilitychange', this._onVisible);
    if (this.root && this.wrap && this.wrap.parentNode === this.root) this.root.removeChild(this.wrap);
    if (this.root) this.root.__tlc = null;
  };

  function mount(container, opts) {
    if (!container) throw new Error('TeleconsultCall: no container');
    if (container.__tlc) container.__tlc.destroy();
    var call = new Call(container, opts);
    container.__tlc = call;
    return call;
  }

  // ── Public link page (/visio/<token>): "Rejoindre" mounts the call (a click: camera prompt and sound allowed) ──
  function bootPublic() {
    var boxes = document.querySelectorAll('[data-tlc-public]');
    Array.prototype.forEach.call(boxes, function (box) {
      var cfg;
      try { cfg = JSON.parse(box.getAttribute('data-config') || '{}'); } catch (e) { return; }
      var btn = document.querySelector('[data-tlc-join]');
      var go = function () {
        if (btn) { btn.disabled = true; btn.hidden = true; }
        Array.prototype.forEach.call(document.querySelectorAll('[data-tlc-before-join]'), function (el) { el.hidden = true; });
        mount(box, Object.assign({ selfLabel: 'Vous', showLeave: true, leaveLabel: 'Quitter' }, cfg, {
          onLeave: function () {
            var again = h('button', { type: 'button', class: 'tlc-btn tlc-primary', text: 'Rejoindre à nouveau', onclick: function () { location.reload(); } });
            box.insertBefore(h('div', { class: 'tlc-notice', attrs: { style: 'display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:0 0 12px' } },
              h('span', { text: 'Vous avez quitté la téléconsultation.' }), again), box.firstChild);
          }
        }));
      };
      if (btn) btn.addEventListener('click', go);
      else go();
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bootPublic);
  else bootPublic();

  window.TeleconsultCall = { mount: mount, mediaErrorMessage: mediaErrorMessage, version: '1' };
})();
