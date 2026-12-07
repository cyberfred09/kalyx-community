/* KALYX · Widget «Asistente» (v3, V3-c). Chat con el asistente de nivel 1: respuestas por trozos
   (SSE) o, si el hosting retiene la salida, en un único JSON. Sin cookies: la conversación vive
   en sessionStorage. El texto del modelo se pinta como Markdown sencillo creando nodos (nunca
   innerHTML). Solo son enlaces los del propio sitio y los de las fuentes que cita esa respuesta (los
   manda el servidor): cualquier otra URL que escriba el modelo (p. ej. por una instrucción escondida
   en un documento) se muestra como texto, para que no pueda llevarse datos con un clic. Las acciones que propone el asistente
   (avisar al departamento, reservar una llamada; V3-c2) salen como una tarjeta con un resumen y
   solo se hacen si el visitante pulsa su botón.
   Nivel 2 (V3-e2, «Mi cuenta → Asistente»): data-field="_csrf" y data-credentials="same-origin"
   (va con la sesión del cliente y su CSRF), y su propio almacén (data-store). */
(function () {
  'use strict';
  // Sin catálogo (sitio en español) i18n.js no se carga: se sustituyen aquí los {parámetros}.
  var t = function (s, p) {
    if (window.KalyxI18n) return window.KalyxI18n.t(s, p);
    return s.replace(/\{(\w+)\}/g, function (m, k) { return p && Object.prototype.hasOwnProperty.call(p, k) ? String(p[k]) : m; });
  };
  var STORE = 'kalyx.assistant';

  // ------------------------------------------------------------------ Markdown seguro
  var INLINE = /(\*\*[^*\n]+\*\*|`[^`\n]+`|\[[^\]\n]+\]\([^)\s]+\)|https?:\/\/[^\s<>()]+[^\s<>().,;:!?])/;
  function safeHref(url) {
    if (/^https?:\/\//i.test(url)) { return url; }
    if (/^\/(?!\/)/.test(url)) { return url; }
    return null;
  }
  function absolute(url) {
    try { return new URL(url, location.href).href; } catch (e) { return null; }
  }
  // Enlace del texto del modelo: del propio sitio o una de las fuentes citadas; si no, null.
  function modelHref(url, allowed) {
    var href = safeHref(url); if (!href) { return null; }
    var abs = absolute(href); if (!abs) { return null; }
    if (abs.indexOf(location.origin + '/') === 0) { return href; }
    return (allowed || []).some(function (s) { return s && s.url && absolute(s.url) === abs; }) ? href : null;
  }
  function inline(parent, text, allowed) {
    var rest = text;
    while (rest !== '') {
      var m = INLINE.exec(rest);
      if (!m) { parent.appendChild(document.createTextNode(rest)); break; }
      if (m.index > 0) { parent.appendChild(document.createTextNode(rest.slice(0, m.index))); }
      var tok = m[0];
      if (tok.slice(0, 2) === '**') {
        var b = document.createElement('strong'); b.textContent = tok.slice(2, -2); parent.appendChild(b);
      } else if (tok[0] === '`') {
        var c = document.createElement('code'); c.textContent = tok.slice(1, -1); parent.appendChild(c);
      } else {
        var label = tok; var url = tok;
        if (tok[0] === '[') { var p = tok.indexOf(']('); label = tok.slice(1, p); url = tok.slice(p + 2, -1); }
        var href = modelHref(url, allowed);
        if (href) {
          var a = document.createElement('a'); a.href = href; a.textContent = label;
          if (/^https?:/i.test(href) && href.indexOf(location.origin + '/') !== 0) { a.target = '_blank'; a.rel = 'noopener nofollow'; }
          parent.appendChild(a);
        } else { parent.appendChild(document.createTextNode(label === url ? url : label + ' (' + url + ')')); }
      }
      rest = rest.slice(m.index + tok.length);
    }
  }
  function markdown(target, text, allowed) {
    while (target.firstChild) { target.removeChild(target.firstChild); }
    var list = null; var para = null;
    text.split('\n').forEach(function (raw) {
      var line = raw.replace(/\s+$/, '');
      var item = /^\s*(?:[-*•]|\d+[.)])\s+(.*)$/.exec(line);
      var head = /^#{1,6}\s+(.*)$/.exec(line);
      if (line === '') { list = null; para = null; return; }
      if (item) {
        var ordered = /^\s*\d/.test(line);
        if (!list || (list.tagName === 'OL') !== ordered) { list = document.createElement(ordered ? 'ol' : 'ul'); target.appendChild(list); }
        var li = document.createElement('li'); inline(li, item[1], allowed); list.appendChild(li); para = null; return;
      }
      list = null;
      if (head) { var h = document.createElement('p'); var s = document.createElement('strong'); inline(s, head[1], allowed); h.appendChild(s); target.appendChild(h); para = null; return; }
      if (para) { para.appendChild(document.createElement('br')); } else { para = document.createElement('p'); target.appendChild(para); }
      inline(para, line, allowed);
    });
  }
  window.KalyxMarkdown = markdown;

  // Tarjeta de una acción propuesta. onDecide(card, confirm, done) la confirma o cancela;
  // sin onDecide (prueba del panel) se muestra sin botones.
  function actionCard(card, onDecide) {
    var box = document.createElement('div'); box.className = 'k-assistant-action';
    var h = document.createElement('p'); var st = document.createElement('strong'); st.textContent = card.title; h.appendChild(st); box.appendChild(h);
    var ul = document.createElement('ul');
    (card.lines || []).forEach(function (l) { var li = document.createElement('li'); li.textContent = l; ul.appendChild(li); });
    box.appendChild(ul);
    var foot = document.createElement('p'); foot.className = 'k-assistant-action-foot';
    function result(text, ok, link) {
      foot.textContent = ''; var s = document.createElement('span'); s.className = ok ? 'is-ok' : 'is-muted'; s.textContent = text; foot.appendChild(s);
      var href = link ? safeHref(link) : null;
      if (href) { var a = document.createElement('a'); a.href = href; a.textContent = t('Ver el ticket'); foot.appendChild(document.createTextNode(' ')); foot.appendChild(a); }
    }
    if (card.status && card.status !== 'proposed') {
      result(card.result || '', card.status === 'done', card.link);
    } else if (onDecide) {
      var note = document.createElement('p'); note.className = 'k-assistant-action-note'; note.textContent = card.note || ''; box.appendChild(note);
      var yes = document.createElement('button'); yes.type = 'button'; yes.className = 'k-assistant-action-yes'; yes.textContent = card.button;
      var no = document.createElement('button'); no.type = 'button'; no.className = 'k-assistant-action-no'; no.textContent = t('Cancelar');
      [[yes, true], [no, false]].forEach(function (b) {
        b[0].addEventListener('click', function () {
          yes.disabled = true; no.disabled = true;
          onDecide(card, b[1], function (out) {
            if (out.retryable) { yes.disabled = false; no.disabled = false; }
            else { note.remove(); }
            result(out.message || '', out.ok, out.link);
          });
        });
      });
      foot.appendChild(yes); foot.appendChild(document.createTextNode(' ')); foot.appendChild(no);
    } else {
      result(t('(Prueba: aquí el visitante vería los botones «{boton}» y «Cancelar».)', { boton: card.button }), false);
    }
    box.appendChild(foot);
    return box;
  }
  window.KalyxAssistantCard = actionCard;

  // ------------------------------------------------------------------ widget
  function load(key) { try { return JSON.parse(sessionStorage.getItem(key) || 'null') || { conversation: '', log: [] }; } catch (e) { return { conversation: '', log: [] }; } }
  function store(key, state) { try { sessionStorage.setItem(key, JSON.stringify({ conversation: state.conversation, log: state.log.slice(-40) })); } catch (e) { /* sin almacenamiento: sigue funcionando */ } }

  document.querySelectorAll('[data-k-assistant]').forEach(function (box) {
    var toggle = box.querySelector('.k-assistant-toggle');
    var panel = box.querySelector('.k-assistant-panel');
    var logBox = box.querySelector('.k-assistant-log');
    var form = box.querySelector('.k-assistant-form');
    var input = form.querySelector('textarea');
    var send = form.querySelector('button[type=submit]');
    var token = box.dataset.token || '';
    var field = box.dataset.field === '_csrf' ? '_csrf' : '_gt';
    var creds = box.dataset.credentials === 'same-origin' ? 'same-origin' : 'omit';
    var key = STORE + (box.dataset.store ? '.' + box.dataset.store : '');
    var save = function (st) { store(key, st); };
    var state = load(key);
    var busy = false;
    var rated = false;
    var inlineMode = box.dataset.position === 'inline';

    function bubble(role, text, sources) {
      var el = document.createElement('div');
      el.className = 'k-assistant-msg ' + (role === 'user' ? 'k-assistant-user' : 'k-assistant-bot');
      if (role === 'user') { el.textContent = text; } else { markdown(el, text, sources); }
      if (sources && sources.length) { addSources(el, sources); }
      if (role !== 'user' && text !== '…') { addListen(el); }
      logBox.appendChild(el);
      logBox.scrollTop = logBox.scrollHeight;
      return el;
    }
    // «Escuchar» (V4-d2): la voz del navegador lee la respuesta (sin fuentes ni botones).
    var voice = window.KalyxVoice;
    var lang = box.dataset.locale || document.documentElement.lang || '';
    function addListen(el) {
      if (!voice || el.querySelector('[data-k-listen]')) { return; }
      var b = voice.listenButton(function () {
        var copy = el.cloneNode(true);
        copy.querySelectorAll('.k-assistant-sources, .k-assistant-rate, button').forEach(function (n) { n.remove(); });
        return copy.textContent.trim();
      }, lang, 'k-assistant-listen');
      if (b) { el.appendChild(b); }
    }
    // Dictado (V4-d2): el WAV va al servidor, que lo pasa a texto; el texto se revisa antes de enviar.
    function dictate(blob, retried) {
      var fd = new FormData();
      fd.append(field, token); fd.append('locale', box.dataset.locale || ''); fd.append('audio', blob, 'dictado.wav');
      return fetch(box.dataset.voice, { method: 'POST', body: fd, credentials: creds, headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
        .then(function (d) {
          if (d.retry && d.token && !retried) { token = d.token; return dictate(blob, true); }
          return d;
        });
    }
    if (voice && box.dataset.voice) {
      voice.mic(form.querySelector('.k-assistant-mic'), input, function (blob) { return dictate(blob, false); }, box.querySelector('.k-assistant-voice-status'));
    }
    function addSources(el, sources) {
      var wrap = document.createElement('p'); wrap.className = 'k-assistant-sources';
      wrap.appendChild(document.createTextNode(t('Fuentes:') + ' '));
      sources.forEach(function (s, i) {
        var href = safeHref(s.url); if (!href) { return; }
        if (i > 0) { wrap.appendChild(document.createTextNode(' · ')); }
        var a = document.createElement('a'); a.href = href; a.textContent = s.title || s.url; wrap.appendChild(a);
      });
      el.appendChild(wrap);
    }
    function rating(after) {
      if (rated || !state.conversation) { return; }
      var row = document.createElement('p'); row.className = 'k-assistant-rate';
      row.appendChild(document.createTextNode(t('¿Te ha sido útil?') + ' '));
      [['up', '👍', t('Sí')], ['down', '👎', t('No')]].forEach(function (r) {
        var b = document.createElement('button'); b.type = 'button'; b.textContent = r[1]; b.setAttribute('aria-label', r[2]);
        b.addEventListener('click', function () {
          var fd = new FormData(); fd.append(field, token); fd.append('conversation', state.conversation); fd.append('rating', r[0]);
          fetch(box.dataset.rate, { method: 'POST', body: fd, credentials: creds, headers: { Accept: 'application/json' } })
            .then(function (res) { return res.json(); }).then(function (d) { if (d.retry && d.token) { token = d.token; } }).catch(function () {});
          rated = true; row.textContent = t('¡Gracias!');
        });
        row.appendChild(b);
      });
      after.appendChild(row);
    }
    function open(show) {
      panel.hidden = !show;
      toggle.setAttribute('aria-expanded', show ? 'true' : 'false');
      box.classList.toggle('is-open', show);
      if (show) { input.focus(); logBox.scrollTop = logBox.scrollHeight; } else if (!inlineMode) { toggle.focus(); }
    }

    function decide(card, confirm, done) {
      var send = function (retried) {
        var fd = new FormData(); fd.append(field, token); fd.append('conversation', state.conversation);
        fd.append('action', String(card.id)); fd.append('decision', confirm ? 'confirm' : 'cancel');
        return fetch(box.dataset.action, { method: 'POST', body: fd, credentials: creds, headers: { Accept: 'application/json' } })
          .then(function (r) {
            return r.json().then(function (d) {
              if (d.retry && d.token && !retried) { token = d.token; return send(true); } // token caducado
              d.http = r.status; return d;
            });
          });
      };
      send(false).catch(function () { return { ok: false, message: t('No hay conexión. Inténtalo de nuevo.'), retryable: true }; }).then(function (out) {
        // 429/503: aún se puede intentar más tarde; lo demás ya es definitivo.
        out.retryable = out.retryable || ((out.http === 429 || out.http === 503) && out.status === 'proposed');
        state.log.forEach(function (m) { if (m.role === 'action' && m.card.id === card.id && !out.retryable) { m.card.status = out.status || 'failed'; m.card.result = out.message || ''; m.card.link = out.link || ''; } });
        save(state);
        done(out);
      });
    }
    function addAction(card) {
      var el = actionCard(card, decide);
      logBox.appendChild(el); logBox.scrollTop = logBox.scrollHeight;
    }

    state.log.forEach(function (m) { if (m.role === 'action') { addAction(m.card); } else { bubble(m.role, m.text, m.sources); } });
    if (inlineMode) { panel.hidden = false; box.querySelector('.k-assistant-close').hidden = true; } else { toggle.hidden = false; }
    toggle.addEventListener('click', function () { open(panel.hidden); });
    box.querySelector('.k-assistant-close').addEventListener('click', function () { open(false); });
    box.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !inlineMode && !panel.hidden) { open(false); } });
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });

    async function post(message, retried) {
      var fd = new FormData();
      fd.append(field, token); fd.append('message', message); fd.append('conversation', state.conversation);
      fd.append('locale', box.dataset.locale || ''); fd.append('page', box.dataset.page || location.pathname);
      return fetch(box.dataset.endpoint, { method: 'POST', body: fd, credentials: creds, headers: { Accept: 'text/event-stream, application/json' } })
        .then(function (r) {
          if (r.ok) { return r; }
          // Error: siempre JSON. Si el token caducó (la página lleva horas abierta), trae uno nuevo y
          // se repite una vez. Se mira el cuerpo y no el código: hay proxies que cambian los códigos.
          return r.json().catch(function () { return { ok: false }; }).then(function (d) {
            if (d.retry && d.token && !retried) { token = d.token; return post(message, true); }
            return { failed: d };
          });
        });
    }

    async function readStream(res, el) {
      var reader = res.body.getReader(); var dec = new TextDecoder(); var buf = ''; var text = ''; var end = null;
      for (;;) {
        var chunk = await reader.read();
        if (chunk.done) { break; }
        buf += dec.decode(chunk.value, { stream: true });
        var parts = buf.split('\n\n'); buf = parts.pop();
        parts.forEach(function (block) {
          var ev = /^event: (\w+)$/m.exec(block); var data = /^data: (.*)$/m.exec(block);
          if (!ev || !data) { return; }
          var d = JSON.parse(data[1]);
          if (ev[1] === 'start') { state.conversation = d.conversation || state.conversation; }
          if (ev[1] === 'delta') { text += d.text; markdown(el, text); logBox.scrollTop = logBox.scrollHeight; }
          if (ev[1] === 'reset') { text = ''; markdown(el, '…'); } // era narración antes de usar una herramienta
          if (ev[1] === 'done' || ev[1] === 'error') { end = d; }
        });
      }
      return end || { ok: false, message: t('Se ha cortado la conexión. Inténtalo de nuevo.') };
    }

    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      var message = input.value.trim();
      if (!message || busy) { return; }
      busy = true; send.disabled = true; input.value = '';
      bubble('user', message);
      state.log.push({ role: 'user', text: message });
      var el = bubble('bot', '…'); el.classList.add('is-busy');
      var out;
      try {
        var res = await post(message, false);
        out = res.failed ? res.failed
          : (res.headers.get('Content-Type') || '').indexOf('text/event-stream') === 0 && res.body
          ? await readStream(res, el)
          : await res.json().catch(function () { return { ok: false }; });
        if (out.conversation) { state.conversation = out.conversation; }
      } catch (err) {
        out = { ok: false, message: t('No hay conexión. Inténtalo de nuevo.') };
      }
      el.classList.remove('is-busy');
      if (out.ok) {
        markdown(el, out.text || '', out.sources || []);
        if (out.sources && out.sources.length) { addSources(el, out.sources); }
        addListen(el);
        state.log.push({ role: 'bot', text: out.text || '', sources: out.sources || [] });
        (out.actions || []).forEach(function (card) { if (card.id) { state.log.push({ role: 'action', card: card }); addAction(card); } });
        rating(el);
      } else {
        el.classList.add('is-error');
        el.textContent = out.message || t('El asistente no ha podido responder. Inténtalo de nuevo en unos minutos.');
        if (out.restart) { state.conversation = ''; state.log = []; }
      }
      save(state);
      busy = false; send.disabled = false; input.focus();
    });
  });
}());
