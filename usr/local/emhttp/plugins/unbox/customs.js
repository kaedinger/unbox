/* Unbox Customs - the window. Everything that comes from the sandbox is inserted as text
 * (textContent), never as HTML. Characters outside printable ASCII are shown as visible
 * tokens and counted, so nothing can hide in what you approve. */
(function () {
  'use strict';
  var body = document.body, NAME = body.dataset.name, CSRF = body.dataset.csrf;
  var EXEC = 'include/exec.php';
  var BIDI = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/;
  var lastSig = '', busy = false;

  function post(data) {
    var p = new URLSearchParams(data);
    p.set('name', NAME);
    p.set('csrf_token', CSRF);
    return fetch(EXEC, { method: 'POST', body: p, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error(r.status + ' ' + r.statusText); return r.json(); });
  }

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined && text !== null) e.textContent = String(text);
    return e;
  }

  // Text with every character outside printable ASCII (tab and newline aside) as a token.
  // Returns [fragment, number of tokens, number of bidi controls].
  function vis(text) {
    var frag = document.createDocumentFragment(), plain = '', n = 0, bidi = 0;
    function flush() { if (plain) { frag.appendChild(document.createTextNode(plain)); plain = ''; } }
    for (var ch of String(text)) {
      var cp = ch.codePointAt(0);
      if (cp === 9 || cp === 10 || (cp >= 32 && cp < 127)) { plain += ch; continue; }
      flush();
      n++;
      if (BIDI.test(ch)) bidi++;
      var label = cp === 13 ? 'CR' : cp === 27 ? 'ESC' : cp === 0 ? 'NUL'
        : 'U+' + cp.toString(16).toUpperCase().padStart(4, '0');
      var t = el('span', 'tok' + (BIDI.test(ch) ? ' tok-bidi' : ''), '\u27E6' + label + '\u27E7');
      t.title = 'character ' + label + ' (shown as a token, not as itself)';
      frag.appendChild(t);
    }
    flush();
    return [frag, n, bidi];
  }

  // One argument as a shell would need it quoted: for reading only, nothing is run by a shell.
  function quote(a) {
    return /^[A-Za-z0-9_\/.,:=+@%-]+$/.test(a) ? a : "'" + a.replace(/'/g, "'\\''") + "'";
  }

  function when(t) { return t ? new Date(t * 1000).toLocaleString() : ''; }

  // A block of text from the sandbox, counted into flags.
  function textBlock(cls, text, flags) {
    var pre = el('pre', cls), v = vis(text);
    pre.appendChild(v[0]);
    flags.tokens += v[1];
    flags.bidi += v[2];
    return pre;
  }

  function card(item, pending) {
    var req = item.request || {}, view = req.view || {}, st = item.state || {};
    var flags = { tokens: 0, bidi: 0, list: [] };
    var c = el('article', 'card' + (pending ? ' card-pending' : ''));
    var head = el('div', 'card-head');
    head.appendChild(el('span', 'badge', req.type || st.state));
    head.appendChild(el('span', 'card-id', item.id));
    head.appendChild(el('span', 'card-time', when(st.at)));
    if (!pending) head.appendChild(el('span', 'card-state st-' + st.state, stateText(item)));
    c.appendChild(head);
    var flagBox = el('div', 'flags');
    c.appendChild(flagBox);

    if (st.state === 'invalid') { c.appendChild(el('p', 'msg', st.message)); return c; }

    var why = el('div', 'why');
    why.appendChild(el('div', 'label', 'Claude says'));
    why.appendChild(req.why ? textBlock('why-text', req.why, flags) : el('p', 'muted', '(no reason given)'));
    c.appendChild(why);

    var run = el('div', 'run');
    run.appendChild(el('div', 'label', 'Runs as root on the server'));
    var argv = req.argv || [];
    run.appendChild(textBlock('cmdline', argv.map(quote).join(' '), { tokens: 0, bidi: 0 }));
    var facts = el('dl', 'facts');
    function fact(k, v, bad) { facts.appendChild(el('dt', '', k)); var d = el('dd', bad ? 'bad' : '', v); facts.appendChild(d); }
    if (view.path) fact('program', view.path + (view.real && view.real !== view.path ? '  \u2192  ' + view.real : ''));
    else { fact('program', argv[0] + ' - not found on the server', true); flags.list.push('The program doesn\'t exist on the server.'); }
    fact('folder', req.cwd + (view.cwd_ok === false ? ' - doesn\'t exist' : ''), view.cwd_ok === false);
    if (view.cwd_ok === false) flags.list.push('The folder doesn\'t exist.');
    fact('timeout', (req.timeout || 300) + ' s');
    fact('environment', 'PATH (standard), HOME=/root, LANG=C.UTF-8; no shell, stdin empty');
    run.appendChild(facts);

    var args = el('details', 'args');
    args.appendChild(el('summary', '', 'Arguments one by one (' + argv.length + ')'));
    var ol = el('ol', 'arglist');
    argv.forEach(function (a) { var li = el('li'); li.appendChild(textBlock('arg', a, flags)); ol.appendChild(li); });
    args.appendChild(ol);
    if (argv.some(function (a) { return /[\s'"\\]/.test(a); })) args.open = true;
    run.appendChild(args);

    if (view.script) {
      var sc = el('details', 'script');
      sc.open = pending;
      sc.appendChild(el('summary', '', 'The program is a script: ' + view.real + ' (' + view.script.split('\n').length + ' lines)'));
      sc.appendChild(textBlock('script-text', view.script, flags));
      run.appendChild(sc);
    }
    c.appendChild(run);

    if (flags.tokens) flags.list.unshift(flags.tokens + ' character' + (flags.tokens > 1 ? 's' : '') + ' outside plain ASCII'
      + (flags.bidi ? ', ' + flags.bidi + ' of them changing the text direction' : '') + ': shown as \u27E6tokens\u27E7.');
    flags.list.forEach(function (f) { flagBox.appendChild(el('div', 'flag', f)); });

    if (pending) c.appendChild(actions(item, flags.list.length > 0));
    else c.appendChild(outcome(item));
    return c;
  }

  function stateText(item) {
    var st = item.state, r = item.result || {};
    if (st.state === 'done') return r.timed_out ? 'stopped after the timeout' : 'ran, exit code ' + r.exit;
    if (st.state === 'refused') return 'refused';
    if (st.state === 'approved' || st.state === 'running') return 'running…';
    if (st.state === 'invalid') return 'invalid';
    return st.state;
  }

  function actions(item, flagged) {
    var box = el('div', 'actions');
    var note = el('textarea', 'note');
    note.placeholder = 'Why not? A short reason, sent with a refusal, helps Claude adjust instead of retrying.';
    note.rows = 2;
    note.dataset.id = item.id;
    var ok = el('button', 'approve', 'Approve'), no = el('button', 'refuse', 'Refuse');
    var armed = !flagged;
    ok.addEventListener('click', function () {
      if (!armed) { armed = true; ok.textContent = 'Approve anyway'; ok.classList.add('armed'); return; }
      decide(item.id, 'approve', '', box);
    });
    no.addEventListener('click', function () { decide(item.id, 'refuse', note.value, box); });
    box.appendChild(note);
    var row = el('div', 'buttons');
    row.appendChild(ok);
    row.appendChild(no);
    box.appendChild(row);
    return box;
  }

  function outcome(item) {
    var box = el('div', 'outcome'), r = item.result, st = item.state, flags = { tokens: 0, bidi: 0 };
    if (st.note) { box.appendChild(el('div', 'label', 'Your note')); box.appendChild(el('pre', 'note-text', st.note)); }
    if (st.state === 'error' && r) box.appendChild(el('p', 'msg bad', r.message));
    if (r && r.status === 'done') {
      box.appendChild(el('p', 'muted', 'took ' + r.seconds + ' s' + (r.truncated ? '; output cut at 1 MB' : '')));
      [['stdout', r.stdout], ['stderr', r.stderr]].forEach(function (o) {
        if (!o[1]) return;
        var d = el('details', 'out');
        d.appendChild(el('summary', '', o[0] + ' (' + r[o[0] + '_bytes'] + ' bytes)'));
        d.appendChild(textBlock('out-text', o[1], flags));
        box.appendChild(d);
      });
    }
    if (st.answered === 0 && st.state !== 'approved' && st.state !== 'running')
      box.appendChild(el('p', 'msg bad', 'The answer couldn\'t be delivered to the sandbox (see /var/log/unbox-customs.log).'));
    return box;
  }

  function decide(id, decision, note, box) {
    box.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    post({ action: 'customs_decide', id: id, decision: decision, note: note })
      .then(function (r) { if (!r.ok) alert(r.message); })
      .catch(function (e) { alert('That didn\'t work: ' + e.message); })
      .then(function () { lastSig = ''; refresh(); });
  }

  function render(d) {
    var pend = d.items.filter(function (i) { return i.state.state === 'pending'; });
    var done = d.items.filter(function (i) { return i.state.state !== 'pending'; }).reverse();
    var status = document.getElementById('cu-status');
    status.textContent = (d.open ? 'Open' : 'Closed') + ' \u00B7 '
      + (pend.length ? pend.length + ' to declare' : 'nothing to declare');
    status.className = d.open ? 'open' : 'closed';
    document.title = 'Unbox Customs - ' + NAME + ': ' + (pend.length ? pend.length + ' to declare' : 'nothing to declare');

    var sig = JSON.stringify(d.items.map(function (i) { return [i.id, i.state.state, i.state.answered]; })) + d.open;
    if (sig === lastSig) return;
    lastSig = sig;
    // keep notes being typed
    var notes = {};
    document.querySelectorAll('textarea.note').forEach(function (t) { if (t.value) notes[t.dataset.id] = t.value; });
    var P = document.getElementById('cu-pending'), D = document.getElementById('cu-done');
    P.replaceChildren();
    D.replaceChildren();
    if (!pend.length) P.appendChild(el('p', 'empty', d.open ? 'Nothing to declare.' : 'Customs is closed. Open it in Unbox.'));
    pend.forEach(function (i) { P.appendChild(card(i, true)); });
    done.slice(0, 30).forEach(function (i) { D.appendChild(card(i, false)); });
    document.getElementById('cu-done-head').hidden = !done.length;
    document.querySelectorAll('textarea.note').forEach(function (t) { if (notes[t.dataset.id]) t.value = notes[t.dataset.id]; });
  }

  function refresh() {
    if (busy) return;
    busy = true;
    post({ action: 'customs_list' })
      .then(function (d) {
        if (!d.ok) { document.getElementById('cu-status').textContent = d.message; return; }
        render(d);
      })
      .catch(function (e) { document.getElementById('cu-status').textContent = 'No connection to the server (' + e.message + ')'; })
      .then(function () { busy = false; });
  }

  refresh();
  setInterval(function () { if (!document.hidden) refresh(); }, 2000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
})();
