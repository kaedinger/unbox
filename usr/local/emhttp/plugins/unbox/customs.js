/* Unbox Customs - the window. Everything that comes from the sandbox is inserted as text
 * (textContent), never as HTML. Characters outside printable ASCII are shown as visible
 * tokens and counted, so nothing can hide in what you approve. */
(function () {
  'use strict';
  var body = document.body, NAME = body.dataset.name, CSRF = body.dataset.csrf;
  var EXEC = 'include/exec.php';
  var BIDI = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/;
  var lastSig = '', busy = false;
  // Full declarations (scripts, file contents, diffs, output), by id and state: the 2-second
  // list leaves them out.
  var full = {}, loading = {};
  var openIds = {};   // history lines the user opened

  function post(data) {
    var p = new URLSearchParams(data);
    p.set('name', NAME);
    p.set('csrf_token', CSRF);
    return fetch(EXEC, { method: 'POST', body: p, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error(r.status + ' ' + r.statusText); return r.json(); });
  }

  function loadFull(item) {
    var key = item.id + ':' + item.state.state;
    if (full[key]) return Promise.resolve(full[key]);
    if (!loading[key]) loading[key] = post({ action: 'customs_item', id: item.id })
      .then(function (r) { if (!r.ok) throw new Error(r.message); full[key] = r.item; return r.item; })
      .finally(function () { delete loading[key]; });
    return loading[key];
  }
  function fullOf(item) { return full[item.id + ':' + item.state.state]; }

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

  // Data with the window's own separators between: [data, ours, data, ...]. Only the data
  // goes through vis(); returns [fragment, tokens, bidi].
  function mixed(parts) {
    var frag = document.createDocumentFragment(), n = 0, bidi = 0;
    parts.forEach(function (p, i) {
      if (i % 2) { frag.appendChild(document.createTextNode(p)); return; }
      var v = vis(p);
      frag.appendChild(v[0]);
      n += v[1];
      bidi += v[2];
    });
    return [frag, n, bidi];
  }
  var ARROW = '  →  ';

  // One argument as a shell would need it quoted: for reading only, nothing is run by a shell.
  function quote(a) {
    return /^[A-Za-z0-9_\/.,:=+@%-]+$/.test(a) ? a : "'" + a.replace(/'/g, "'\\''") + "'";
  }

  function when(t) { return t ? new Date(t * 1000).toLocaleString() : ''; }
  function bytes(n) {
    if (n === null || n === undefined) return '';
    return n < 1024 ? n + ' bytes' : n < 1048576 ? (n / 1024).toFixed(1) + ' KB' : (n / 1048576).toFixed(1) + ' MB';
  }
  function plural(n, word, many) { return n + ' ' + (n === 1 ? word : many || word + 's'); }

  // A block of text from the sandbox, counted into flags.
  function textBlock(cls, text, flags) {
    var pre = el('pre', cls), v = vis(text);
    pre.appendChild(v[0]);
    if (flags) { flags.tokens += v[1]; flags.bidi += v[2]; }
    return pre;
  }

  // A unified diff, line by line: removed, added, hunk headers.
  function diffBlock(diff) {
    var pre = el('pre', 'diff');
    diff.replace(/\n$/, '').split('\n').forEach(function (line, i) {
      var cls = /^(\+\+\+|---) /.test(line) && i < 2 ? 'd-file' : line[0] === '+' ? 'd-add'
        : line[0] === '-' ? 'd-del' : line.slice(0, 2) === '@@' ? 'd-hunk' : 'd-ctx';
      var s = el('span', cls);
      s.appendChild(vis(line)[0]);
      pre.appendChild(s);
      pre.appendChild(document.createTextNode('\n'));
    });
    return pre;
  }

  // A folded section whose content is fetched when it's opened.
  function lazy(summary, item, get, open) {
    var d = el('details', 'out');
    d.appendChild(el('summary', '', summary));
    function fill() {
      if (!d.open || d.dataset.filled) return;
      d.dataset.filled = '1';
      var p = el('p', 'muted', 'Loading\u2026');
      d.appendChild(p);
      loadFull(item).then(function (it) {
        var node = get(it);
        p.replaceWith(node || el('p', 'muted', '(not kept)'));
      }).catch(function (e) { p.textContent = 'Couldn\'t load it: ' + e.message; });
    }
    d.addEventListener('toggle', fill);
    if (open) { d.open = true; fill(); }
    return d;
  }

  function card(item, pending) {
    var st = item.state || {};
    // a pending card shows nothing to approve until all of it is here
    var src = pending ? fullOf(item) : item;
    var req = (src || item).request || {}, view = req.view || {};
    var flags = { tokens: 0, bidi: 0, list: [], stop: false };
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
    if (pending && !src) { c.appendChild(el('p', 'muted', 'Loading the declaration\u2026')); return c; }

    var why = el('div', 'why');
    why.appendChild(el('div', 'label', 'Claude says'));
    why.appendChild(req.why ? textBlock('why-text', req.why, flags) : el('p', 'muted', '(no reason given)'));
    c.appendChild(why);

    var bodyOf = { put: putBody, get: getBody }[req.type] || runBody;
    c.appendChild(bodyOf(item, req, view, pending, flags));

    if (flags.tokens) flags.list.unshift(plural(flags.tokens, 'character') + ' outside plain ASCII'
      + (flags.bidi ? ', ' + flags.bidi + ' of them changing the text direction' : '') + ': shown as \u27E6tokens\u27E7.');
    flags.list.forEach(function (f) { flagBox.appendChild(el('div', 'flag', f)); });

    if (pending) c.appendChild(actions(item, flags.list.length > 0, flags.stop));
    else c.appendChild(outcome(item));
    return c;
  }

  function factList() {
    var facts = el('dl', 'facts');
    // v: a text, or [data, ours, data, ...] (see mixed)
    facts.add = function (k, v, bad) {
      facts.appendChild(el('dt', '', k));
      var dd = el('dd', bad ? 'bad' : '');
      dd.appendChild(mixed(Array.isArray(v) ? v : [v])[0]);
      facts.appendChild(dd);
    };
    return facts;
  }

  function runBody(item, req, view, pending, flags) {
    var run = el('div', 'run');
    run.appendChild(el('div', 'label', 'Runs as root on the server'));
    var argv = req.argv || [];
    run.appendChild(textBlock('cmdline', argv.map(quote).join(' ')));
    var facts = factList();
    if (view.path) facts.add('program', view.real && view.real !== view.path ? [view.path, ARROW, view.real] : view.path);
    else { facts.add('program', argv[0] + ' - not found on the server', true); flags.list.push('The program doesn\'t exist on the server.'); }
    facts.add('folder', req.cwd + (view.cwd_ok === false ? ' - doesn\'t exist' : ''), view.cwd_ok === false);
    if (view.cwd_ok === false) flags.list.push('The folder doesn\'t exist.');
    facts.add('timeout', (req.timeout || 300) + ' s');
    facts.add('environment', 'PATH (standard), HOME=/root, LANG=C.UTF-8; no shell, stdin empty');
    run.appendChild(facts);

    var args = el('details', 'args');
    args.appendChild(el('summary', '', 'Arguments one by one (' + argv.length + ')'));
    var ol = el('ol', 'arglist');
    var files = {};
    (view.files || []).forEach(function (f) { files[f.i] = f; });
    argv.forEach(function (a, i) {
      var li = el('li');
      li.appendChild(textBlock('arg', a, flags));
      if (files[i]) li.appendChild(fileLink(files[i]));
      ol.appendChild(li);
    });
    args.appendChild(ol);
    if (argv.some(function (a) { return /[\s'"\\]/.test(a); }) || view.files && view.files.length) args.open = true;
    run.appendChild(args);

    if (pending && view.script) {
      var sc = el('details', 'script');
      sc.open = true;
      sc.appendChild(el('summary', '', 'The program is a script: ' + view.real + ' (' + plural(view.script.split('\n').length, 'line') + ')'));
      sc.appendChild(textBlock('script-text', view.script, flags));
      run.appendChild(sc);
    } else if (!pending && view.real) {
      run.appendChild(lazy('The program, if it was a script', item, function (it) {
        var s = ((it.request || {}).view || {}).script;
        return s ? textBlock('script-text', s) : el('p', 'muted', 'Not a script.');
      }));
    }
    return run;
  }

  function putBody(item, req, view, pending, flags) {
    var put = el('div', 'run');
    put.appendChild(el('div', 'label', 'Writes as root on the server'));
    var line = el('pre', 'cmdline');
    var m = mixed([req.src, '  (sandbox)' + ARROW, req.dst]);
    line.appendChild(m[0]);
    flags.tokens += m[1];
    flags.bidi += m[2];
    put.appendChild(line);

    var old = view.old || {}, mode = String(view.mode_new || ''), facts = factList();
    var special = mode.length === 4 && /^[1-7]/.test(mode);
    facts.add('to', view.target && view.target !== req.dst ? [req.dst, ARROW, view.target] : req.dst);
    (view.creates || []).forEach(function (d) { facts.add('creates folder', d); });
    facts.add('file', bytes(view.size) + ', ' + view.kind + (view.binary ? '' : ', ' + plural(view.nonascii, 'character') + ' outside ASCII'));
    facts.add('sha256', view.sha256);
    if (old.link) facts.add('there now', 'a symlink to ' + old.link, true);
    else if (old.dir) facts.add('there now', 'a folder', true);
    else if (old.exists) facts.add('there now', bytes(old.size) + ', mode ' + old.mode + ', owner ' + old.owner
      + (view.same ? ' - the same content' : ', replaced (no backup)'));
    else facts.add('there now', 'nothing: a new file');
    facts.add('mode', mode + (old.exists && old.mode && old.mode !== mode ? '  (now ' + old.mode + ')' : ''), special);
    facts.add('owner', view.owner_new + (old.exists && old.owner && old.owner !== view.owner_new ? '  (now ' + old.owner + ')' : '')
      + (view.owner_ok === false ? ' - unknown on the server' : ''), view.owner_ok === false);
    put.appendChild(facts);

    if (view.error) { flags.list.push(view.error + ' This can\'t be written.'); flags.stop = true; }
    if (view.nonascii) flags.list.push('The file has ' + plural(view.nonascii, 'character') + ' outside plain ASCII'
      + (view.bidi ? ', ' + view.bidi + ' of them changing the text direction' : '') + ': shown as \u27E6tokens\u27E7.');
    if (view.long_lines) flags.list.push('The file has ' + plural(view.long_lines, 'line') + ' longer than 300 characters.');
    if (view.binary && !view.archive) flags.list.push('A binary file (' + view.kind + '): its content can\'t be shown, only its size and hash.');
    if (view.plg_urls && view.plg_urls.length) {
      flags.list.push('A plugin file: when it\'s installed, the plugin manager downloads ' + plural(view.plg_urls.length, 'file')
        + ' (listed below). Customs doesn\'t check them.');
      var ul = el('ul', 'urls');
      view.plg_urls.forEach(function (u) { var li = el('li'); li.appendChild(vis(u)[0]); ul.appendChild(li); });
      put.appendChild(el('div', 'label', 'Downloads when installed'));
      put.appendChild(ul);
    }
    if (view.archive) archiveFlags(view.archive, flags);
    if (view.too_big) flags.list.push('Too big to show (' + bytes(view.size) + '): check it some other way, or refuse.');
    if (special) flags.list.push('Mode ' + mode + ' sets setuid, setgid or sticky.');
    if (view.owner_ok === false) flags.list.push('The owner ' + view.owner_new + ' doesn\'t exist on the server.');

    if (view.same) put.appendChild(el('p', 'muted', 'The content is the same as the file there now.'));
    else if (view.binary && str(view.kind).slice(-8) === ' archive') {
      // the archive is written as it is; what's in it, compared with the server
      if (pending) put.appendChild(archiveBlock(view.archive));
      else put.appendChild(lazy('What\'s in the archive', item, function (it) {
        return archiveBlock(((it.request || {}).view || {}).archive);
      }));
    } else if (!view.binary && !view.too_big) {
      // the server diffs against an existing text file, else shows the whole file
      var label = old.exists && old.text ? 'Changes against the file there now' : 'The whole file';
      if (pending) {
        var d = el('details', 'content');
        d.open = true;
        if (view.diff) { d.appendChild(el('summary', '', label)); d.appendChild(diffBlock(view.diff)); }
        else if (view.text !== null && view.text !== undefined) {
          d.appendChild(el('summary', '', 'The whole file (' + plural(view.text.split('\n').length, 'line') + ')'));
          d.appendChild(textBlock('script-text', view.text));
        } else d.appendChild(el('summary', '', '(no content to show)'));
        put.appendChild(d);
      } else put.appendChild(lazy(label, item, function (it) {
        var v = (it.request || {}).view || {};
        return v.diff ? diffBlock(v.diff) : v.text !== null && v.text !== undefined ? textBlock('script-text', v.text) : null;
      }));
    }
    return put;
  }

  function getBody(item, req, view, pending, flags) {
    var get = el('div', 'run');
    get.appendChild(el('div', 'label', 'Copies from the server into the sandbox'));
    var line = el('pre', 'cmdline');
    var m = mixed([req.src, '  (server)' + ARROW, req.dst, '  (sandbox)']);
    line.appendChild(m[0]);
    flags.tokens += m[1];
    flags.bidi += m[2];
    get.appendChild(line);

    var facts = factList();
    if (view.real && view.real !== req.src) facts.add('reads', [req.src, ARROW, view.real]);
    facts.add('what', view.dir ? 'a folder, ' + plural(view.count, 'entry', 'entries') + ', ' + bytes(view.size)
      : 'a file, ' + bytes(view.size));
    facts.add('arrives as', 'Claude\'s own user, without setuid bits');
    get.appendChild(facts);

    var sens = view.sensitive || [];
    if (sens.length) flags.list.push('This copies ' + plural(sens.length, 'path') + ' that may hold secrets or the server\'s '
      + 'configuration: ' + sens.slice(0, 5).join(', ') + (sens.length > 5 ? ', \u2026' : '') + '.');
    if (view.members) membersFlags(view.members, flags);

    if (pending) get.appendChild(getContent(view));
    else get.appendChild(lazy('What was copied', item, function (it) { return getContent((it.request || {}).view || {}); }));
    return get;
  }

  function getContent(view) {
    var box = el('div', 'content');
    if (view.dir) box.appendChild(entriesBlock(view.entries || [], false));
    box.appendChild(membersBlock(view.members || [], !view.dir));
    return box;
  }

  // ---- archives and folders ----

  function membersFlags(members, flags) {
    var n = 0, b = 0, hidden = 0, bin = 0;
    members.forEach(function (m) {
      n += m.nonascii || 0; b += m.bidi || 0;
      if (m.hidden) hidden++;
      if (m.kind && m.kind !== 'text' && m.kind !== 'link') bin++;
    });
    if (n) flags.list.push(plural(n, 'character') + ' outside plain ASCII in the files'
      + (b ? ', ' + b + ' of them changing the text direction' : '') + ': shown as \u27e6tokens\u27e7.');
    if (bin) flags.list.push(plural(bin, 'binary file') + ': only their kind, size and hash are shown.');
    if (hidden) flags.list.push(plural(hidden, 'file') + ' too big to show here.');
  }

  function archiveFlags(a, flags) {
    if (a.error) { flags.list.push('The archive: ' + a.error); return; }
    if (a.flagged) flags.list.push(plural(a.flagged, 'entry', 'entries') + ' in the archive need a look '
      + '(absolute paths, "..", special files, hard links out, setuid/setgid): marked in the listing.');
    if (a.note) flags.list.push(a.note);
    if (a.members) membersFlags(a.members, flags);
  }

  function archiveBlock(a) {
    if (!a) return el('p', 'muted', '(not kept)');
    var box = el('div', 'content');
    if (a.error) { box.appendChild(el('p', 'muted', a.error)); return box; }
    box.appendChild(el('div', 'label', 'What\'s in the archive: ' + plural(a.count, 'entry', 'entries')
      + ', ' + bytes(a.size) + ' unpacked. It\'s written as it is; files are compared with the same path on the server.'));
    box.appendChild(entriesBlock(a.entries || [], a.flagged > 0));
    if (a.members) box.appendChild(membersBlock(a.members, a.members.length <= 3));
    return box;
  }

  // The raw listing: type and mode, size, name, link target; entries with flags in red.
  function entriesBlock(entries, open) {
    var d = el('details', 'listing');
    d.open = open;
    d.appendChild(el('summary', '', 'Listing (' + plural(entries.length, 'entry', 'entries') + ')'));
    var pre = el('pre', 'entries');
    entries.forEach(function (e) {
      var s = el('span', e.flags && e.flags.length ? 'e-bad' : '');
      s.appendChild(document.createTextNode(e.mode + ' ' + String(e.size).padStart(10) + '  '));
      s.appendChild(mixed(e.link !== null && e.link !== undefined
        ? [e.name, e.type === 'h' ? '  (hard link to)  ' : ARROW, e.link] : [e.name])[0]);
      if (e.flags && e.flags.length) s.appendChild(document.createTextNode('   \u2190 ' + e.flags.join(', ')));
      pre.appendChild(s);
      pre.appendChild(document.createTextNode('\n'));
    });
    d.appendChild(pre);
    return d;
  }

  // Every file: a diff against the server, its text, or its kind and hash.
  function membersBlock(members, open) {
    var box = el('div', 'members');
    members.forEach(function (m) {
      var d = el('details', 'member');
      var what = m.kind === 'link' ? 'a link' : m.same ? 'the same as on the server'
        : m.diff ? 'changes a file on the server' : m.old && m.old.exists ? 'replaces a file on the server'
        : m.server && m.old ? 'new on the server' : bytes(m.size);
      if (m.kind && m.kind !== 'text' && m.kind !== 'link') what += ' \u00b7 ' + m.kind + ', ' + bytes(m.size) + ', sha256 ' + m.sha256;
      if (m.doinst) what = 'runs as root when the package is installed';
      var sum = el('summary', m.doinst ? 'm-doinst' : '');
      sum.appendChild(mixed(m.kind === 'link' ? [m.path, ARROW, m.link] : [m.path])[0]);
      sum.appendChild(document.createTextNode('  \u00b7 ' + what));
      d.appendChild(sum);
      if (m.diff) d.appendChild(diffBlock(m.diff));
      else if (m.text !== null && m.text !== undefined) d.appendChild(textBlock('script-text', m.text));
      else if (m.hidden) d.appendChild(el('p', 'muted', 'Too big to show here (' + bytes(m.size) + ').'));
      d.open = m.doinst || open && !m.same && (m.diff || m.text);
      box.appendChild(d);
    });
    return box;
  }

  // A server path from a command's arguments: its content as it is now, on request.
  function fileLink(f) {
    var box = el('span', 'filelink');
    var b = el('button', 'small', 'view the ' + f.type + ' as it is now');
    b.type = 'button';
    b.addEventListener('click', function () {
      b.disabled = true;
      post({ action: 'customs_file', path: f.path }).then(function (r) {
        if (!r.ok) throw new Error(r.message);
        var s = r.state || {}, info = [];
        if (s.link) info.push('a link to ' + s.link + (r.real ? ' (' + r.real + ')' : ' (to nothing)'));
        if (r.size !== undefined) info.push(bytes(r.size) + ', ' + r.kind + ', sha256 ' + r.sha256);
        if (s.mode) info.push('mode ' + s.mode + ', owner ' + s.owner);
        var out = el('div', 'fileview');
        out.appendChild(el('p', 'muted', info.join(' \u00b7 ')));
        if (r.listing) out.appendChild(textBlock('script-text', r.listing));
        else if (r.text !== null && r.text !== undefined) out.appendChild(textBlock('script-text', r.text));
        else if (r.kind === 'text') out.appendChild(el('p', 'muted', 'Too big to show here.'));
        box.replaceChildren(out);
      }).catch(function (e) { b.disabled = false; b.textContent = 'couldn\'t load it: ' + e.message; });
    });
    box.appendChild(b);
    return box;
  }

  function str(s) { return s === null || s === undefined ? '' : String(s); }

  function stateText(item) {
    var st = item.state, r = item.result || {}, type = (item.request || {}).type;
    var words = { put: ['written', 'writing\u2026', 'not written'], get: ['copied', 'copying\u2026', 'not copied'] }[type];
    if (st.state === 'done') return words ? words[0] : r.timed_out ? 'stopped after the timeout' : 'ran, exit code ' + r.exit;
    if (st.state === 'refused') return 'refused';
    if (st.state === 'approved' || st.state === 'running') return words ? words[1] : 'running\u2026';
    if (st.state === 'invalid') return 'invalid';
    if (st.state === 'error') return words ? words[2] : 'error';
    return st.state;
  }

  function actions(item, flagged, stop) {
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
    if (!stop) row.appendChild(ok);
    row.appendChild(no);
    box.appendChild(row);
    return box;
  }

  function outcome(item) {
    var box = el('div', 'outcome'), r = item.result, st = item.state;
    if (st.note) { box.appendChild(el('div', 'label', 'Your note')); box.appendChild(el('pre', 'note-text', st.note)); }
    if (st.state === 'error' && r) box.appendChild(el('p', 'msg bad', r.message));
    if (r && r.status === 'done') {
      box.appendChild(el('p', 'muted', 'took ' + r.seconds + ' s' + (r.truncated ? '; output cut at 1 MB' : '')));
      ['stdout', 'stderr'].forEach(function (k) {
        if (!r[k + '_bytes']) return;
        box.appendChild(lazy(k + ' (' + bytes(r[k + '_bytes']) + ')', item, function (it) {
          var t = (it.result || {})[k];
          return t ? textBlock('out-text', t) : null;
        }, (item.request || {}).type === 'put'));
      });
    }
    if (st.answered === 0 && st.state !== 'approved' && st.state !== 'running')
      box.appendChild(el('p', 'msg bad', 'The answer couldn\'t be delivered to the sandbox (see /var/log/unbox-customs.log).'));
    return box;
  }

  // A decided declaration as one line; the card opens below it.
  function historyRow(item) {
    var req = item.request || {}, st = item.state;
    var d = el('details', 'hist');
    var sum = el('summary', 'hist-line');
    sum.appendChild(el('span', 'card-state st-' + st.state, stateText(item)));
    sum.appendChild(el('span', 'badge', req.type || ''));
    var what = el('span', 'hist-what');
    what.appendChild(mixed(st.state === 'invalid' ? [st.message || '']
      : req.type === 'put' ? [req.src, ARROW, req.dst] : [(req.argv || []).map(quote).join(' ')])[0]);
    sum.appendChild(what);
    sum.appendChild(el('span', 'card-time', when(st.at)));
    var rm = el('button', 'small', 'Remove');
    rm.type = 'button';
    rm.title = 'Removes it from this window; /var/log/unbox-customs.log keeps the record.';
    rm.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      forget({ id: item.id });
    });
    sum.appendChild(rm);
    d.appendChild(sum);
    function fill() {
      if (d.open) openIds[item.id] = true; else delete openIds[item.id];
      if (d.open && d.children.length === 1) d.appendChild(card(item, false));
    }
    d.addEventListener('toggle', fill);
    if (openIds[item.id]) { d.open = true; fill(); }
    return d;
  }

  function forget(what) {
    what.action = 'customs_forget';
    post(what)
      .then(function (r) { if (!r.ok) alert(r.message); })
      .catch(function (e) { alert('That didn\'t work: ' + e.message); })
      .then(function () { lastSig = ''; refresh(); });
  }

  function decide(id, decision, note, box) {
    box.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    post({ action: 'customs_decide', id: id, decision: decision, note: note })
      .then(function (r) { if (!r.ok) alert(r.message); })
      .catch(function (e) { alert('That didn\'t work: ' + e.message); })
      .then(function () {
        lastSig = '';
        refresh();
        window.scrollTo(0, 0);   // the next declaration waits at the top
      });
  }

  function render(d) {
    var pend = d.items.filter(function (i) { return i.state.state === 'pending'; });
    var done = d.items.filter(function (i) { return i.state.state !== 'pending'; }).reverse();
    var status = document.getElementById('cu-status');
    status.textContent = (d.open ? 'Open' : 'Closed') + ' \u00B7 '
      + (pend.length ? pend.length + ' to declare' : 'nothing to declare');
    status.className = d.open ? 'open' : 'closed';
    document.title = 'Unbox Customs - ' + NAME + ': ' + (pend.length ? pend.length + ' to declare' : 'nothing to declare');

    pend.forEach(function (i) {
      if (!fullOf(i)) loadFull(i).then(function () { lastSig = ''; render(d); }, function () {});
    });
    var sig = JSON.stringify(d.items.map(function (i) { return [i.id, i.state.state, i.state.answered, !!fullOf(i)]; })) + d.open;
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
    done.forEach(function (i) { D.appendChild(historyRow(i)); });
    document.getElementById('cu-history').hidden = !done.length;
    document.getElementById('cu-done-head').textContent = 'Decided (' + done.length + ')';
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

  document.getElementById('cu-forget-all').addEventListener('click', function (e) {
    e.preventDefault();
    e.stopPropagation();
    if (confirm('Remove all decided declarations from this window? The log keeps them.')) forget({ all: '1' });
  });
  refresh();
  setInterval(function () { if (!document.hidden) refresh(); }, 2000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
})();
