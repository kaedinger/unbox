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
  var openRun = {};   // command lines whose details the user opened
  var cmdsLoaded = '';   // the custom commands as last loaded into the editor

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
  // Buttons that show one thing at a time below them; a click on the one shown hides it.
  // choices: [{ label, load: () => node or a promise of one, bad }]. lead: a node before
  // the buttons (a member's line).
  function viewer(choices, lead) {
    var box = el('div', 'viewer'), bar = el('div', 'viewer-bar'), out = el('div', 'viewer-out'), cur = null;
    out.hidden = true;
    if (lead) bar.appendChild(lead);
    function show(b) {
      bar.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
      cur = b;
      out.hidden = !b;
      if (!b) out.replaceChildren();
    }
    choices.forEach(function (c) {
      var b = el('button', 'small' + (c.bad ? ' warn' : ''), c.label);
      b.type = 'button';
      b.addEventListener('click', function () {
        if (cur === b) { show(null); return; }
        show(b);
        out.replaceChildren(el('p', 'muted', 'Loading\u2026'));
        Promise.resolve().then(c.load).then(function (node) {
          if (cur === b) out.replaceChildren(node || el('p', 'muted', '(not kept)'));
        }, function (e) {
          if (cur === b) out.replaceChildren(el('p', 'muted', 'Couldn\'t load it: ' + e.message));
        });
      });
      bar.appendChild(b);
    });
    box.appendChild(bar);
    box.appendChild(out);
    return box;
  }

  // One thing of a decided declaration, fetched on the first click (get: from the item).
  function lazy(label, item, get) {
    return viewer([{ label: label, load: function () { return loadFull(item).then(get); } }]);
  }

  function lineCount(text) { var n = text.split('\n').length; return text.slice(-1) === '\n' ? n - 1 : n; }
  function linesLabel(n) { return n === null || n === undefined ? '' : ' (' + plural(n, 'line') + ')'; }

  function card(item, pending) {
    var st = item.state || {};
    // a pending card shows nothing to approve until all of it is here
    var src = pending ? fullOf(item) : item;
    var req = (src || item).request || {}, view = req.view || {};
    var flags = { tokens: 0, bidi: 0, list: [], stop: false };
    var c = el('article', 'card' + (pending ? ' card-pending' : ''));
    c.dataset.id = item.id;
    var head = el('div', 'card-head');
    head.appendChild(el('span', 'badge', req.type || st.state));
    head.appendChild(el('span', 'card-id', item.id));
    head.appendChild(el('span', 'card-time', when(st.at)));
    if (!pending) head.appendChild(el('span', 'card-state st-' + st.state, stateLine(item)));
    c.appendChild(head);
    var flagBox = el('div', 'flags');
    c.appendChild(flagBox);

    if (st.batch) {
      var bl = el('p', 'batchline', 'Part ' + st.n + ' of ' + st.of + ' of a batch: each part is decided on its own.');
      // the batch's reason goes in the head line, unless the part has a reason of its own
      if (req.batch_why && req.why) {
        bl.appendChild(document.createTextNode(' Claude\'s reason for the batch: '));
        bl.appendChild(textBlock('why-text', req.batch_why, flags));
      }
      c.appendChild(bl);
    }
    if (st.auto) c.appendChild(el('p', 'autoline', st.auto === 'custom'
      ? 'Approved in advance: your custom command says "auto".' : 'Approved in advance: you approved exactly this for good.'));
    if (st.state === 'invalid') { c.appendChild(el('p', 'msg', st.message)); return c; }
    if (pending && !src) { c.appendChild(el('p', 'muted', 'Loading the declaration\u2026')); return c; }

    // Claude's reason: in the head line, right-aligned (before the state of a decided one)
    // (a batch part without one of its own: the batch's)
    var why = req.why || (st.batch && req.batch_why) || '';
    var reason = el('span', 'reason' + (why ? '' : ' muted'), why ? null : '(no reason given)');
    if (why) {
      var v = vis(why);
      reason.appendChild(v[0]);
      flags.tokens += v[1];
      flags.bidi += v[2];
    }
    reason.title = req.why || !why ? 'Claude\'s reason for the command' : 'Claude\'s reason for the batch';
    head.insertBefore(reason, head.querySelector('.card-state'));

    var bodyOf = { put: putBody, get: getBody, cmd: cmdBody }[req.type] || runBody;
    c.appendChild(bodyOf(item, req, view, pending, flags));

    if (flags.tokens) flags.list.unshift(plural(flags.tokens, 'character') + ' outside plain ASCII'
      + (flags.bidi ? ', ' + flags.bidi + ' of them changing the text direction' : '') + ': shown as \u27E6tokens\u27E7.');
    flags.list.forEach(function (f) { flagBox.appendChild(el('div', 'flag', f)); });

    if (pending) c.appendChild(actions(item, flags.list.length > 0, flags.stop, req));
    else c.appendChild(outcome(item));
    return c;
  }

  // The card's main line as the summary of its details, which open with a click on it.
  // Whether the user opened or closed them is kept across redraws; until then they're
  // closed, unless call open() (a warning comes from inside them).
  function collapsible(item, part, line) {
    var det = el('details', 'rundet'), key = item.id + ':' + part, sum = el('summary', 'mainline');
    sum.appendChild(line);
    det.appendChild(sum);
    sum.title = 'Click for the details';
    det.open = openRun[key] === true;
    det.addEventListener('toggle', function () { openRun[key] = det.open; });
    det.warn = function () { if (!(key in openRun)) det.open = true; };
    return det;
  }

  // A details element inside a card's details: closed at first; red when a warning comes
  // from inside it.
  function inner(cls, summary, bad) {
    var d = el('details', cls);
    d.appendChild(el('summary', bad ? 'bad' : '', summary));
    return d;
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

  // A custom command: what it's for, the call as Claude made it; a click on it shows the
  // checked values and every step expanded as a run shows it.
  function cmdBody(item, req, view, pending, flags) {
    var outer = el('div', 'run'), box = outer;
    var head = el('div', 'label');
    head.appendChild(mixed([req.about || ''])[0]);
    head.title = 'Custom command: ' + req.name;
    box.appendChild(head);
    if (view.held) box.appendChild(el('p', 'msg bad', 'It has "auto", but asks: a save of the custom commands failed. '
      + 'Save them or press Reload to end that.'));
    var args = req.args || {};
    var call = [req.name].concat(Object.keys(args).map(function (k) { return quote(k + '=' + args[k]); })).join(' ');
    var det = collapsible(item, 'cmd', textBlock('cmdline', call));
    box.appendChild(det);
    box = det;
    var facts = factList(), warned = flags.list.length;
    Object.keys(req.values || {}).forEach(function (k) {
      var v = vis(req.values[k]);
      flags.tokens += v[1];
      flags.bidi += v[2];
      facts.add(k, req.values[k], v[1] > 0);
    });
    if (!Object.keys(req.values || {}).length) facts.add('values', '(none)');
    box.appendChild(facts);
    (req.steps || []).forEach(function (s, i) {
      var sb = el('div', 'step');
      sb.appendChild(el('div', 'step-head', 'Step ' + (i + 1) + ' of ' + req.steps.length
        + (s.continue ? ' (the next one runs even if this fails)' : '')));
      sb.appendChild(runBody(item, s, (view.steps || [])[i] || {}, pending, flags, i));
      box.appendChild(sb);
    });
    if (flags.list.length > warned) det.warn();
    return outer;
  }

  // step: the step of a custom command this is (its script is found there)
  function runBody(item, req, view, pending, flags, step) {
    var run = el('div', 'run');
    var argv = req.argv || [];
    var det = collapsible(item, step === undefined ? 'run' : 'step' + step, textBlock('cmdline', argv.map(quote).join(' ')));
    run.appendChild(det);
    var facts = factList();
    if (view.path) facts.add('program', view.real && view.real !== view.path ? [view.path, ARROW, view.real] : view.path);
    else { facts.add('program', argv[0] + ' - not found on the server', true); flags.list.push('The program doesn\'t exist on the server.'); }
    facts.add('folder', req.cwd + (view.cwd_ok === false ? ' - doesn\'t exist' : ''), view.cwd_ok === false);
    if (view.cwd_ok === false) flags.list.push('The folder doesn\'t exist.');
    facts.add('timeout', (req.timeout || 300) + ' s');
    facts.add('environment', 'PATH (standard), HOME=/root, LANG=C.UTF-8; no shell, stdin empty');
    det.appendChild(facts);
    if (!view.path || view.cwd_ok === false) det.warn();

    // arguments with characters outside ASCII: the summary is red (the main line shows them too)
    var odd = argv.some(function (a) { return vis(a)[1] > 0; });
    var args = inner('args', 'Arguments one by one (' + argv.length + ')', odd);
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
    det.appendChild(args);

    if (pending && view.script) {
      var sv = vis(view.script);
      var sc = el('details', 'script');
      sc.open = true;
      sc.appendChild(el('summary', sv[1] ? 'bad' : '', 'The program is a script: ' + view.real + ' ('
        + plural(view.script.split('\n').length, 'line') + ')'));
      sc.appendChild(textBlock('script-text', view.script, flags));
      run.appendChild(sc);
    } else if (!pending && view.real) {
      run.appendChild(lazy('view program, if it was a script', item, function (it) {
        var v = (it.request || {}).view || {};
        if (step !== undefined) v = (v.steps || [])[step] || {};
        var s = v.script;
        return s ? textBlock('script-text', s) : el('p', 'muted', 'Not a script.');
      }));
    }
    return run;
  }

  function putBody(item, req, view, pending, flags) {
    var put = el('div', 'run');
    var old = view.old || {}, mode = String(view.mode_new || '');
    put.appendChild(el('div', 'label', old.exists || old.link || old.dir ? 'Changes an existing file' : 'Writes a new file'));
    var line = el('pre', 'cmdline' + (view.error ? ' bad' : ''));
    var m = mixed([req.src, '  (sandbox)' + ARROW, req.dst]);
    line.appendChild(m[0]);
    flags.tokens += m[1];
    flags.bidi += m[2];
    var det = collapsible(item, 'put', line);
    put.appendChild(det);

    // what the file itself has that needs a look (shown in red where it is)
    var special = mode.length === 4 && /^[1-7]/.test(mode);
    var fileBad = !!(view.nonascii || view.long_lines || view.binary && !view.archive || view.too_big);
    var archBad = !!(view.archive && (view.archive.error || view.archive.flagged || view.archive.note || membersBad(view.archive.members)));
    var facts = factList();
    // the path written to, when a link in a folder of dst leads elsewhere
    if (view.target && view.target !== req.dst) facts.add('to', [req.dst, ARROW, view.target]);
    (view.creates || []).forEach(function (d) { facts.add('creates folder', d); });
    facts.add('file', bytes(view.size) + ', ' + view.kind + (view.binary ? '' : ', ' + plural(view.nonascii, 'character') + ' outside ASCII')
      + (view.long_lines ? ', ' + plural(view.long_lines, 'line') + ' longer than 300 characters' : ''), fileBad || archBad);
    facts.add('sha256', view.sha256);
    if (old.link) facts.add('there now', 'a symlink to ' + old.link, true);
    else if (old.dir) facts.add('there now', 'a folder', true);
    else if (old.exists) facts.add('there now', bytes(old.size) + ', mode ' + old.mode + ', owner ' + old.owner
      + (view.same ? ' - the same content' : ', replaced (no backup)'));
    else facts.add('there now', 'nothing: a new file');
    facts.add('mode', mode + (old.exists && old.mode && old.mode !== mode ? '  (now ' + old.mode + ')' : ''), special);
    facts.add('owner', view.owner_new + (old.exists && old.owner && old.owner !== view.owner_new ? '  (now ' + old.owner + ')' : '')
      + (view.owner_ok === false ? ' - unknown on the server' : ''), view.owner_ok === false);
    det.appendChild(facts);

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
      var urls = inner('urls-box', 'Downloads when installed (' + plural(view.plg_urls.length, 'file') + ')', true);
      urls.appendChild(ul);
      det.appendChild(urls);
    }
    if (view.archive) archiveFlags(view.archive, flags);
    if (view.too_big) flags.list.push('Too big to show (' + bytes(view.size) + '): check it some other way, or refuse.');
    if (special) flags.list.push('Mode ' + mode + ' sets setuid, setgid or sticky.');
    if (view.owner_ok === false) flags.list.push('The owner ' + view.owner_new + ' doesn\'t exist on the server.');

    if (view.same) det.appendChild(el('p', 'muted', 'The content is the same as the file there now.'));
    else if (view.binary && str(view.kind).slice(-8) === ' archive') {
      // the archive is written as it is; what's in it, compared with the server
      if (pending) det.appendChild(archiveBlock(view.archive));
      else det.appendChild(lazy('view what\'s in the archive', item, function (it) {
        return archiveBlock(((it.request || {}).view || {}).archive);
      }));
    } else {
      // the changes against the file there now, the new file, the file as it is now
      var kept = function (k, show) {
        return function () { return loadFull(item).then(function (it) { var x = ((it.request || {}).view || {})[k]; return x ? show(x) : null; }); };
      };
      var choices = [], oldText = old.exists && old.text && !old.link && !old.dir;
      if (!view.binary && !view.too_big && !view.same) {
        if (pending ? view.diff : oldText) choices.push({ label: 'view changes', load: kept('diff', diffBlock), bad: fileBad });
        choices.push({ label: 'view new file' + (pending && view.text ? linesLabel(lineCount(view.text)) : ''),
                       load: kept('text', function (t) { return textBlock('script-text', t); }), bad: fileBad });
      }
      if (old.exists && !old.link && !old.dir) choices = choices.concat(serverFile(view.target || req.dst, 'file', old.lines));
      if (choices.length) det.appendChild(viewer(choices));
    }
    if (fileBad || archBad || special || view.owner_ok === false || old.link || old.dir || view.plg_urls && view.plg_urls.length) det.warn();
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
    var det = collapsible(item, 'get', line);
    get.appendChild(det);

    var sens = view.sensitive || [];
    var facts = factList();
    if (view.real && view.real !== req.src) facts.add('reads', [req.src, ARROW, view.real]);
    facts.add('what', (view.dir ? 'a folder, ' + plural(view.count, 'entry', 'entries') + ', ' + bytes(view.size)
      : 'a file, ' + bytes(view.size)) + (sens.length ? ', ' + plural(sens.length, 'path') + ' that may hold secrets' : ''), sens.length > 0);
    facts.add('arrives as', 'Claude\'s own user, without setuid bits');
    det.appendChild(facts);

    if (sens.length) flags.list.push('This copies ' + plural(sens.length, 'path') + ' that may hold secrets or the server\'s '
      + 'configuration; they\'re marked below.');
    if (view.members) membersFlags(view.members, flags);

    if (pending) det.appendChild(getContent(view));
    else det.appendChild(lazy('view what was copied', item, function (it) { return getContent((it.request || {}).view || {}); }));
    if (sens.length || membersBad(view.members)) det.warn();
    return get;
  }

  function getContent(view) {
    var box = el('div', 'content');
    if (view.dir) box.appendChild(entriesBlock(view.entries || [], view.sensitive || []));
    box.appendChild(membersBlock(view.members || [], view.sensitive || []));
    return box;
  }

  // ---- archives and folders ----

  // what makes a member worth a warning: characters outside ASCII, binary, too big to show
  function memberBad(m) { return !!(m.nonascii || m.hidden || m.kind && m.kind !== 'text' && m.kind !== 'link'); }
  function membersBad(members) { return (members || []).some(memberBad); }
  // an entry ("unbox/customs.json") is one of the sensitive paths ("/boot/.../unbox/customs.json")
  function sensitive(sens, name) {
    var n = '/' + String(name).replace(/\/$/, '');
    return sens.some(function (p) { return p === n || p.slice(-n.length) === n; });
  }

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
      + '(absolute paths, "..", special files, hard links out, setuid/setgid, writable by the group or everyone): marked in the listing.');
    if (a.note) flags.list.push(a.note);
    if (a.members) membersFlags(a.members, flags);
  }

  function archiveBlock(a) {
    if (!a) return el('p', 'muted', '(not kept)');
    var box = el('div', 'content');
    if (a.error) { box.appendChild(el('p', 'muted', a.error)); return box; }
    box.appendChild(el('div', 'label', 'What\'s in the archive: ' + plural(a.count, 'entry', 'entries')
      + ', ' + bytes(a.size) + ' unpacked. It\'s written as it is, not unpacked; its files are compared with the same path under /, '
      + 'where installpkg unpacks a package.'));
    box.appendChild(entriesBlock(a.entries || [], []));
    if (a.members) box.appendChild(membersBlock(a.members, []));
    return box;
  }

  // The raw listing: type and mode, size, name, link target; entries with flags, or among
  // the sensitive paths, in red (and then the summary too). Closed at first.
  function entriesBlock(entries, sens) {
    var bad = 0, pre = el('pre', 'entries');
    entries.forEach(function (e) {
      var why = (e.flags || []).concat(sensitive(sens, e.name) ? ['may hold secrets'] : []);
      if (why.length) bad++;
      var s = el('span', why.length ? 'e-bad' : '');
      s.appendChild(document.createTextNode(e.mode + ' ' + String(e.size).padStart(10) + '  '));
      s.appendChild(mixed(e.link !== null && e.link !== undefined
        ? [e.name, e.type === 'h' ? '  (hard link to)  ' : ARROW, e.link] : [e.name])[0]);
      if (why.length) s.appendChild(document.createTextNode('   \u2190 ' + why.join(', ')));
      pre.appendChild(s);
      pre.appendChild(document.createTextNode('\n'));
    });
    return viewer([{ label: 'view listing (' + plural(entries.length, 'entry', 'entries')
      + (bad ? ', ' + bad + ' marked' : '') + ')', load: function () { return pre; }, bad: bad > 0 }]);
  }

  // Every file, one line each (in red when it has something to look at, or is sensitive),
  // with buttons for its changes against the server, its text, the server's file now.
  function membersBlock(members, sens) {
    var box = el('div', 'members');
    members.forEach(function (m) {
      var what = m.kind === 'link' ? 'a link' : m.same ? 'the same as on the server'
        : m.diff ? 'changes a file on the server' : m.old && m.old.exists ? 'replaces a file on the server'
        : m.server && m.old ? 'new on the server' : bytes(m.size);
      if (m.kind && m.kind !== 'text' && m.kind !== 'link') what += ' \u00b7 ' + m.kind + ', ' + bytes(m.size) + ', sha256 ' + m.sha256;
      if (m.doinst) what = 'runs as root when the package is installed';
      if (memberBad(m)) what += m.nonascii ? ' · ' + plural(m.nonascii, 'character') + ' outside ASCII'
        : m.hidden ? ' · too big to show' : '';
      if (sensitive(sens, m.path)) what += ' · may hold secrets';
      var line = el('span', 'member-line' + (m.doinst ? ' m-doinst' : memberBad(m) || sensitive(sens, m.path) ? ' bad' : ''));
      line.appendChild(mixed(m.kind === 'link' ? [m.path, ARROW, m.link] : [m.path])[0]);
      line.appendChild(document.createTextNode('  \u00b7 ' + what));
      var choices = [];
      if (m.diff) choices.push({ label: 'view changes', load: function () { return diffBlock(m.diff); } });
      if (m.text !== null && m.text !== undefined) {
        var n = lineCount(m.text);
        choices.push({ label: 'view file' + linesLabel(n), load: function () { return textBlock('script-text', m.text); } });
        if (n > 100) choices.push({ label: 'view last 100 lines', load: function () {
          return textBlock('script-text', m.text.replace(/\n$/, '').split('\n').slice(-100).join('\n') + '\n');
        } });
      }
      // the file on the server now (its own last lines only when there's no copy here to show them)
      if (m.server && m.old && m.old.exists && !m.old.dir)
        choices = choices.concat(serverFile(m.server, 'file', m.old.lines).slice(0, m.text !== null && m.text !== undefined ? 1 : 2));
      box.appendChild(viewer(choices, line));
    });
    return box;
  }

  // A path on the server, as it is now (fetched on click): the whole file, its last 100
  // lines when it has more, or a folder's listing.
  function serverFile(path, what, lines) {
    function load(tail) {
      return post({ action: 'customs_file', path: path, tail: tail || 0 }).then(function (r) {
        if (!r.ok) throw new Error(r.message);
        var s = r.state || {}, info = [];
        if (s.link) info.push('a link to ' + s.link + (r.real ? ' (' + r.real + ')' : ' (to nothing)'));
        if (r.size !== undefined) info.push(bytes(r.size) + ', ' + r.kind + linesLabel(r.lines) + ', sha256 ' + r.sha256);
        if (s.mode) info.push('mode ' + s.mode + ', owner ' + s.owner);
        var box = el('div', 'fileview');
        box.appendChild(el('p', 'muted', info.join(' \u00b7 ')));
        if (r.listing) box.appendChild(textBlock('script-text', r.listing));
        else if (r.text !== null && r.text !== undefined) box.appendChild(textBlock('script-text', r.text));
        else if (r.kind === 'text') box.appendChild(el('p', 'muted', 'Too big to show here; the last 100 lines are.'));
        return box;
      });
    }
    var choices = [{ label: 'view ' + what + ' on server' + linesLabel(lines), load: function () { return load(0); } }];
    if (what !== 'folder' && lines > 100)
      choices.push({ label: 'view last 100 lines', load: function () { return load(100); } });
    return choices;
  }

  function fileLink(f) {
    return viewer(serverFile(f.path, f.type, f.lines));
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

  function stateLine(item) {
    var a = item.state.auto;
    return stateText(item) + (a === 'custom' ? ' · auto' : a === 'always' ? ' · always approved' : '');
  }

  function actions(item, flagged, stop, req) {
    var box = el('div', 'actions');
    var note = el('input', 'note');
    note.type = 'text';
    note.placeholder = 'Why not?';
    note.title = 'A short reason, sent with a refusal, helps Claude adjust instead of retrying.';
    note.dataset.id = item.id;
    var ok = el('button', 'approve', 'Approve'), no = el('button', 'refuse', 'Refuse');
    var always = el('button', 'always', 'Always approve');
    always.title = 'Approve, and from now on run exactly this without asking: the same arguments, folder and program, '
      + 'and every file it names unchanged.';
    var armed = !flagged, armedAlways = !flagged;
    ok.addEventListener('click', function () {
      if (!armed) { armed = true; ok.textContent = 'Approve anyway'; ok.classList.add('armed'); return; }
      decide(item.id, 'approve', '', box);
    });
    always.addEventListener('click', function () {
      if (!armedAlways) { armedAlways = true; always.textContent = 'Always approve anyway'; always.classList.add('armed'); return; }
      var files = (req.view || {}).files || [];
      if (!files.length) { decide(item.id, 'always', '', box); return; }
      box.appendChild(alwaysChoice(item, req, files, box));
      always.disabled = true;
    });
    // A custom command: approve, and set "auto" for it (every value its parameters allow)
    var auto = el('button', 'always', 'Always approve this command');
    auto.title = 'Approve, and set "auto": true for ' + req.name + ' in the custom commands: '
      + 'it then runs without asking, with any values its parameters allow.';
    auto.addEventListener('click', function () {
      if (!armedAlways) { armedAlways = true; auto.textContent = 'Always approve anyway'; auto.classList.add('armed'); return; }
      if (document.getElementById('cu-cmds-text').value !== cmdsLoaded) {
        alert('The custom commands have unsaved changes. Save or reload them first.');
        return;
      }
      if (!confirm('Set "auto": true for ' + req.name + '?\n\nFrom now on it runs without asking, with any values '
        + 'its parameters allow, in every sandbox it\'s for. Remove "auto" in Custom commands to undo.')) return;
      decide(item.id, 'auto', '', box);
    });
    no.addEventListener('click', function () { decide(item.id, 'refuse', note.value, box); });
    var row = el('div', 'buttons');
    if (!stop) row.appendChild(ok);
    if (!stop && req.type === 'run') row.appendChild(always);
    if (!stop && req.type === 'cmd' && req.name && !req.auto) row.appendChild(auto);
    var right = el('div', 'refusing');
    right.appendChild(note);
    right.appendChild(no);
    row.appendChild(right);
    box.appendChild(row);
    return box;
  }

  // Always approve, when the command names files: exactly these files, or a custom command.
  function alwaysChoice(item, req, files, box) {
    var q = el('div', 'choice');
    var p = el('p', '', 'This command names ' + plural(files.length, 'path') + ': ');
    p.appendChild(mixed([files.map(function (f) { return f.path; }).join(', ')])[0]);
    q.appendChild(p);
    var exact = el('button', 'approve', 'Exactly this, with these files as they are now');
    exact.title = 'Runs without asking as long as the command, the program and these files are unchanged. '
      + 'If a file changes, Customs asks again. Folders are pinned by their path only.';
    var custom = el('button', 'refuse', 'A custom command that allows changing contents');
    custom.title = 'Opens a custom command made from this one (the paths as parameters) to edit and save. '
      + 'This declaration stays waiting.';
    var cancel = el('button', 'refuse', 'Cancel');
    exact.addEventListener('click', function () { decide(item.id, 'always', '', box); });
    custom.addEventListener('click', function () { addCommand(commandFromRun(req, files), 'my-command'); q.remove(); });
    cancel.addEventListener('click', function () { q.remove(); box.querySelector('.always').disabled = false; });
    q.appendChild(el('p', 'muted', 'Files a program reads without them being named (its own config, a Makefile) aren\'t pinned.'));
    var row = el('div', 'buttons');
    row.appendChild(exact);
    row.appendChild(custom);
    row.appendChild(cancel);
    q.appendChild(row);
    return q;
  }

  // A custom command from a run: every named path becomes a parameter.
  function commandFromRun(req, files) {
    var params = {}, argv = (req.argv || []).slice();
    files.forEach(function (f, n) {
      var pn = 'path' + (n + 1), dir = f.path.replace(/\/[^\/]*$/, '') || '/';
      params[pn] = f.type === 'folder' ? { type: 'path', prefixes: [f.path] } : { type: 'file', dir: dir };
      argv[f.i] = '{' + pn + '}';
    });
    var step = req.cwd && req.cwd !== '/root' ? { argv: argv, cwd: req.cwd } : argv;
    return { about: req.why || 'Made from: ' + (req.argv || []).join(' '), params: params, steps: [step], auto: false, sandboxes: [NAME] };
  }

  function outcome(item) {
    var box = el('div', 'outcome'), r = item.result, st = item.state;
    if (st.note) { box.appendChild(el('div', 'label', 'Your note')); box.appendChild(el('pre', 'note-text', st.note)); }
    if (st.state === 'error' && r) box.appendChild(el('p', 'msg bad', r.message));
    if (r && r.status === 'done') {
      box.appendChild(el('p', 'muted', 'took ' + r.seconds + ' s' + (r.truncated ? '; output cut at 1 MB' : '')));
      ['stdout', 'stderr'].forEach(function (k) {
        if (!r[k + '_bytes']) return;
        box.appendChild(lazy('view ' + k + ' (' + bytes(r[k + '_bytes']) + ')', item, function (it) {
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
    sum.appendChild(el('span', 'card-state st-' + st.state, stateLine(item)));
    sum.appendChild(el('span', 'badge', req.type || ''));
    var what = el('span', 'hist-what');
    what.appendChild(mixed(st.state === 'invalid' ? [st.message || '']
      : req.type === 'put' || req.type === 'get' ? [req.src, ARROW, req.dst]
      : req.type === 'cmd' ? [req.name + ' ' + Object.keys(req.values || {}).map(function (k) { return k + '=' + req.values[k]; }).join(' ')]
      : [(req.argv || []).map(quote).join(' ')])[0]);
    sum.appendChild(what);
    sum.appendChild(el('span', 'card-time', when(st.at)));
    var rm = el('button', 'small icon');
    rm.type = 'button';
    rm.appendChild(trashIcon());
    rm.setAttribute('aria-label', 'Remove');
    rm.title = 'Remove: from this window; /var/log/unbox-customs.log keeps the record.';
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

  // The state column of the decided list is as wide as its longest entry, so the rest lines up.
  function fitStates() {
    var D = document.getElementById('cu-done'), w = 0;
    D.style.removeProperty('--state-w');
    D.querySelectorAll('.hist-line > .card-state').forEach(function (s) { w = Math.max(w, s.offsetWidth); });
    if (w) D.style.setProperty('--state-w', Math.ceil(w) + 'px');
  }

  // a small trash can (drawn, so it looks the same everywhere)
  function trashIcon() {
    var ns = 'http://www.w3.org/2000/svg', svg = document.createElementNS(ns, 'svg'), p = document.createElementNS(ns, 'path');
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('width', '14');
    svg.setAttribute('height', '14');
    svg.setAttribute('aria-hidden', 'true');
    p.setAttribute('d', 'M2.5 4h11M6 4V2.5h4V4M4 4l.7 9.5h6.6L12 4M6.8 6.5v5M9.2 6.5v5');
    p.setAttribute('fill', 'none');
    p.setAttribute('stroke', 'currentColor');
    p.setAttribute('stroke-width', '1.3');
    p.setAttribute('stroke-linecap', 'round');
    p.setAttribute('stroke-linejoin', 'round');
    svg.appendChild(p);
    return svg;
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
        if (decision === 'always') loadAlways();
        if (decision === 'auto') loadCmds();
        window.scrollTo(0, 0);   // the next declaration waits at the top
      });
  }

  // Loads the waiting declarations not loaded yet (one request each at a time); each one
  // replaces its own "Loading" card when it arrives, nothing else is redrawn.
  function loadPending(d) {
    d.items.forEach(function (i) {
      if (i.state.state !== 'pending' || fullOf(i) || loading[i.id + ':' + i.state.state]) return;
      loadFull(i).then(function () {
        var old = document.querySelector('#cu-pending > .card[data-id="' + i.id + '"]');
        if (old) old.replaceWith(card(i, true));
      }, function () {});
    });
  }

  // A chime when a new declaration waits (sound off by default). Browsers allow sound only
  // after a click or key press in this window.
  var soundOn = false, audio = null, seenPending = null;
  function chime() {
    if (!soundOn || !audio || audio.state !== 'running') return;
    var t = audio.currentTime;
    [880, 1320].forEach(function (f, n) {
      var o = audio.createOscillator(), g = audio.createGain(), at = t + n * 0.15;
      o.type = 'sine';
      o.frequency.value = f;
      g.gain.setValueAtTime(0.0001, at);
      g.gain.exponentialRampToValueAtTime(0.25, at + 0.01);
      g.gain.exponentialRampToValueAtTime(0.0001, at + 0.4);
      o.connect(g);
      g.connect(audio.destination);
      o.start(at);
      o.stop(at + 0.45);
    });
  }
  function soundNote() {
    document.getElementById('cu-sound-note').hidden = !soundOn || (audio !== null && audio.state === 'running');
  }
  function soundUnlock() {
    if (!soundOn) return Promise.resolve();
    if (!audio) {
      var AC = window.AudioContext || window.webkitAudioContext;
      if (!AC) return Promise.resolve();
      audio = new AC();
    }
    soundNote();
    return (audio.state === 'running' ? Promise.resolve() : audio.resume()).then(soundNote, soundNote);
  }
  function newPending(pend) {
    var ids = {}, fresh = false;
    pend.forEach(function (i) { ids[i.id] = true; if (seenPending && !seenPending[i.id]) fresh = true; });
    seenPending = ids;
    if (fresh) chime();
  }

  // Draws the window from the list; loads nothing.
  function render(d) {
    var pend = d.items.filter(function (i) { return i.state.state === 'pending'; });
    newPending(pend);
    var done = d.items.filter(function (i) { return i.state.state !== 'pending'; }).reverse();
    var status = document.getElementById('cu-status');
    status.textContent = (d.open ? 'Open' : 'Closed') + ' \u00B7 '
      + (pend.length ? pend.length + ' to declare' : 'nothing to declare');
    status.className = d.open ? 'open' : 'closed';
    document.getElementById('cu-cmds-held').hidden = !d.held;
    document.title = 'Unbox Customs - ' + NAME + ': ' + (pend.length ? pend.length + ' to declare' : 'nothing to declare');

    var sig = JSON.stringify(d.items.map(function (i) { return [i.id, i.state.state, i.state.answered]; })) + d.open;
    if (sig === lastSig) return;
    lastSig = sig;
    // keep notes being typed
    var notes = {};
    document.querySelectorAll('input.note').forEach(function (t) { if (t.value) notes[t.dataset.id] = t.value; });
    var P = document.getElementById('cu-pending'), D = document.getElementById('cu-done');
    P.replaceChildren();
    D.replaceChildren();
    if (!pend.length) P.appendChild(el('p', 'empty', d.open ? 'Nothing to declare.' : 'Customs is closed. Open it in Unbox.'));
    // an offer goes where its batch's cards were, among the waiting ones (oldest first)
    var offers = batchOffers(d.items);
    pend.forEach(function (i) {
      while (offers.length && offers[0].at <= i.state.at) P.appendChild(offers.shift().node);
      P.appendChild(card(i, true));
    });
    offers.forEach(function (o) { P.appendChild(o.node); });
    done.forEach(function (i) { D.appendChild(historyRow(i)); });
    document.getElementById('cu-history').hidden = !done.length;
    fitStates();
    document.getElementById('cu-done-head').textContent = 'Decided (' + done.length + ')';
    document.querySelectorAll('input.note').forEach(function (t) { if (notes[t.dataset.id]) t.value = notes[t.dataset.id]; });
  }

  // A batch of runs, all approved and done: an offer to make it a custom command, with
  // the time of the batch. [{at, node}], oldest first.
  function batchOffers(items) {
    var batches = {}, out = [];
    items.forEach(function (i) { var b = i.state.batch; if (b) (batches[b] = batches[b] || []).push(i); });
    Object.keys(batches).forEach(function (b) {
      var m = batches[b].sort(function (x, y) { return x.state.n - y.state.n; });
      if (m.length !== m[0].state.of || localStorage.getItem('unbox-customs-offer-' + b)) return;
      if (!m.every(function (i) { return i.state.state === 'done' && (i.request || {}).type === 'run'; })) return;
      var box = el('div', 'offer');
      box.appendChild(el('span', '', 'A batch of ' + m.length + ' commands, all approved. If Claude will need it again: '));
      var make = el('button', 'small', 'Make a custom command of this');
      var not = el('button', 'small', 'Not now');
      function done() { localStorage.setItem('unbox-customs-offer-' + b, '1'); box.remove(); }
      make.addEventListener('click', function () {
        var req0 = m[0].request || {};
        addCommand({ about: req0.batch_why || 'Made from a batch', steps: m.map(function (i) {
          var r = i.request || {};
          return r.cwd && r.cwd !== '/root' ? { argv: r.argv, cwd: r.cwd } : r.argv;
        }), auto: false, sandboxes: [NAME] }, 'my-batch');
        done();
      });
      not.addEventListener('click', done);
      box.appendChild(make);
      box.appendChild(not);
      out.push({ at: m[0].state.at, node: box });
    });
    return out.sort(function (x, y) { return x.at - y.at; });
  }

  // ---- custom commands and the always-approved list ----

  function cmdsMsg(text, bad) {
    var m = document.getElementById('cu-cmds-msg');
    m.textContent = text;
    m.className = bad ? 'bad' : 'muted';
    m.hidden = !text;
  }

  // After every change of the editor's text: "not saved" next to the heading while it
  // differs from the saved file, the command list, the help highlight.
  // Save is filled only while there's something to save.
  function cmdsChanged() {
    var same = document.getElementById('cu-cmds-text').value === cmdsLoaded, save = document.getElementById('cu-cmds-save');
    document.getElementById('cu-cmds-unsaved').hidden = same;
    save.classList.toggle('approve', !same);
    save.classList.toggle('plain', same);
    markRange(null);
    renderNav();
    helpHere(true);
  }

  // A highlight behind the editor's text (the editor's background is transparent, the
  // layer below has the same text and font, invisible): marks [from, to) without selecting
  // it, so typing can't replace it. Cleared when the text changes.
  function markRange(r) {
    var back = document.getElementById('cu-cmds-back'), ta = document.getElementById('cu-cmds-text');
    back.replaceChildren();
    if (!r) return;
    var t = ta.value;
    back.appendChild(document.createTextNode(t.slice(0, r[0])));
    back.appendChild(el('mark', '', t.slice(r[0], r[1])));
    back.appendChild(document.createTextNode(t.slice(r[1]) + '\n '));
    syncBack();
  }
  function syncBack() {
    var back = document.getElementById('cu-cmds-back'), ta = document.getElementById('cu-cmds-text');
    back.scrollTop = ta.scrollTop;
    back.scrollLeft = ta.scrollLeft;
  }

  // A forgiving pass over JSON that may be broken while it's typed: the containers open at
  // `stop` (each with its start, current key or index) and the string `stop` is in.
  // onKey(stack, key, at) is called for every object key on the way.
  function scanJson(text, stop, onKey) {
    var st = [], i = 0, end = stop == null ? text.length : stop, str = null;
    while (i < text.length && i < end) {
      var c = text[i], top = st[st.length - 1];
      if (c === '"') {
        var j = i + 1;
        while (j < text.length && text[j] !== '"' && text[j] !== '\n') j += text[j] === '\\' ? 2 : 1;
        var s = text.slice(i + 1, j), isKey = !!(top && top.t === 'o' && top.expect);
        if (isKey) { top.key = s; if (onKey) onKey(st, s, i); }
        if (stop != null && stop > i && stop <= j) { str = { text: s, key: isKey }; break; }
        i = j + 1;
        continue;
      }
      if (c === '{' || c === '[') st.push({ t: c === '{' ? 'o' : 'a', at: i, key: null, expect: c === '{', idx: 0 });
      else if (c === '}' || c === ']') st.pop();
      else if (c === ':' && top && top.t === 'o') top.expect = false;
      else if (c === ',' && top) { if (top.t === 'o') { top.expect = true; top.key = null; } else top.idx++; }
      i++;
    }
    return { stack: st, str: str };
  }

  // where the container opening at `at` closes (or the end of the text)
  function closeOf(text, at) {
    var d = 0, i = at;
    for (; i < text.length; i++) {
      var c = text[i];
      if (c === '"') { i++; while (i < text.length && text[i] !== '"' && text[i] !== '\n') i += text[i] === '\\' ? 2 : 1; }
      else if (c === '{' || c === '[') d++;
      else if ((c === '}' || c === ']') && --d === 0) break;
    }
    return Math.min(i, text.length - 1);
  }

  // the "type" of the parameter object starting at `at`
  function paramType(text, at) {
    var m = /"type"\s*:\s*"([a-z]+)"/.exec(text.slice(at, closeOf(text, at) + 1));
    return m ? m[1] : null;
  }

  var CMD_KEYS = ['about', 'params', 'steps', 'auto', 'sandboxes', 'timeout'];
  var STEP_KEYS = ['argv', 'cwd', 'timeout', 'continue'];

  // The help rows (data-h) for the cursor at `pos`: most specific first.
  // Levels: 0 the file, 1 "commands", 2 a command, 3 its params/steps, 4 a parameter/step.
  function helpKeys(text, pos) {
    var r = scanJson(text, pos), st = r.stack, L = st.length;
    var k = function (d) { return st[d].t === 'o' ? st[d].key : st[d].idx; };
    if (L === 0) return ['sec.file'];
    if (k(0) !== 'commands') return ['sec.top'];
    if (L === 1) return ['top.commands'];
    if (L === 2) return ['top.names'];
    var area = k(2);
    if (L === 3) return CMD_KEYS.indexOf(area) >= 0 ? ['cmd.' + area] : ['sec.cmd'];
    if (area === 'params') {
      if (L === 4) return ['cmd.params', 'sec.param'];
      var out = [], pk = k(4), ty = paramType(text, st[4].at);
      if (['type', 'about', 'default'].indexOf(pk) >= 0) out.push('param.' + pk);
      if (ty) out.push('type.' + ty);
      if (!out.length) out.push('sec.param');
      return out;
    }
    if (area === 'steps') {
      if (L === 4) return ['cmd.steps', 'sec.step'];
      if (st[4].t === 'a' || k(4) === 'argv') {
        return r.str && /\{[a-z][a-z0-9_]*\}/.test(r.str.text) ? ['ph', 'step.argv'] : ['step.argv'];
      }
      return STEP_KEYS.indexOf(k(4)) >= 0 ? ['step.' + k(4)] : ['sec.step'];
    }
    return CMD_KEYS.indexOf(area) >= 0 ? ['cmd.' + area] : ['sec.cmd'];
  }

  // Highlights the help rows for where the cursor is (only while the help is shown) and
  // scrolls the first of them into view inside the help column.
  var helpSig = '';
  function helpHere(force) {
    var help = document.getElementById('cu-help'), ta = document.getElementById('cu-cmds-text');
    if (help.hidden) return;
    var keys = helpKeys(ta.value, ta.selectionStart), sig = keys.join(' ');
    if (sig === helpSig && !force) return;
    helpSig = sig;
    help.querySelectorAll('.hl').forEach(function (e) { e.classList.remove('hl'); });
    var first = null;
    keys.forEach(function (key) {
      var e = help.querySelector('[data-h="' + key + '"]');
      if (e) { e.classList.add('hl'); first = first || e; }
    });
    if (!first) return;
    var top = first.getBoundingClientRect().top - help.getBoundingClientRect().top + help.scrollTop;
    if (top < help.scrollTop || top + first.offsetHeight > help.scrollTop + help.clientHeight)
      help.scrollTop = Math.max(0, top - help.clientHeight / 3);
  }

  function setHelp(on) {
    var help = document.getElementById('cu-help');
    help.hidden = !on;
    document.getElementById('cu-cmds-grid').classList.toggle('with-help', on);
    document.getElementById('cu-help-toggle').setAttribute('aria-expanded', on ? 'true' : 'false');
    try { localStorage.setItem('unbox-customs-help', on ? '1' : '0'); } catch (e) {}
    helpHere(true);
  }

  // The command list right of the editor, sorted by name; a click selects the name in
  // the editor. Names come from the forgiving scan, so the list works while the JSON is
  // broken; the marks need valid JSON.
  function renderNav() {
    var ta = document.getElementById('cu-cmds-text'), ul = document.getElementById('cu-cmds-list'), text = ta.value;
    var names = [], cmds = null;
    scanJson(text, null, function (st, key, at) {
      if (st.length === 2 && st[0].key === 'commands') names.push({ name: key, at: at });
    });
    try { cmds = JSON.parse(text).commands; } catch (e) {}
    if (!cmds || typeof cmds !== 'object') cmds = {};
    names.sort(function (a, b) { return a.name < b.name ? -1 : a.name > b.name ? 1 : a.at - b.at; });
    ul.replaceChildren();
    if (!names.length) ul.appendChild(el('li', 'none', 'None yet.'));
    names.forEach(function (c) {
      var info = Object.prototype.hasOwnProperty.call(cmds, c.name) ? cmds[c.name] : null;
      var b = el('button');
      b.type = 'button';
      b.appendChild(el('span', '', c.name));
      if (info && info.auto === true) b.appendChild(el('span', 'auto', 'auto'));
      var tip = [];
      if (info && Array.isArray(info.sandboxes) && info.sandboxes.length) tip.push('Limited to: ' + info.sandboxes.join(', '));
      if (info && Array.isArray(info.steps) && info.steps.length > 1) tip.push(info.steps.length + ' steps');
      if (tip.length) b.title = tip.join('\n');
      b.addEventListener('click', function () { jumpTo(c.at, c.name); });
      var li = el('li');
      li.appendChild(b);
      ul.appendChild(li);
    });
  }

  // Puts the cursor on the name at `at` (its opening quote), marks the whole command from
  // its name to its closing brace and scrolls it near the top of the editor.
  function jumpTo(at, name) {
    var ta = document.getElementById('cu-cmds-text'), t = ta.value;
    var line = t.slice(0, at).split('\n').length - 1;
    var lh = parseFloat(getComputedStyle(ta).lineHeight) || 18;
    var open = t.slice(at).search(/[{[]/);
    ta.focus({ preventScroll: true });
    ta.setSelectionRange(at + 1, at + 1);
    ta.scrollTop = Math.max(0, (line - 2) * lh);
    ta.scrollLeft = 0;
    markRange([at, open < 0 ? at + name.length + 2 : closeOf(t, at + open) + 1]);
    helpHere();
  }

  // release: Reload, which also ends a hold on "auto" left by a failed save
  function loadCmds(release) {
    return post({ action: 'customs_cmds', release: release === true ? '1' : '' }).then(function (r) {
      document.getElementById('cu-cmds-text').value = cmdsLoaded = r.text;
      document.getElementById('cu-cmds-held').hidden = !r.held;
      cmdsChanged();
      document.getElementById('cu-cmds-file').textContent = r.file + (r.saved ? '' : ' (not saved yet: these are the defaults)');
      cmdsMsg(r.errors.length ? 'The saved file has errors, so no custom command works:\n' + r.errors.join('\n') : '', r.errors.length > 0);
    }).catch(function (e) { cmdsMsg('Couldn\'t load them: ' + e.message, true); });
  }

  function saveCmds() {
    post({ action: 'customs_cmds_save', text: document.getElementById('cu-cmds-text').value })
      .then(function (r) {
        if (!r.ok) {
          cmdsMsg('Not saved: ' + r.message, true);
          document.getElementById('cu-cmds-held').hidden = false;
          return;
        }
        loadCmds().then(function () { if (document.getElementById('cu-cmds-msg').hidden) cmdsMsg(r.message, false); });
      })
      .catch(function (e) { cmdsMsg('That didn\'t work: ' + e.message, true); });
  }

  // Adds a prefilled command to the editor for the user to name, check and save.
  function addCommand(obj, base) {
    var ta = document.getElementById('cu-cmds-text'), j;
    try { j = JSON.parse(ta.value || '{"commands": {}}'); } catch (e) {
      alert('The custom commands aren\'t valid JSON at the moment; fix them first.');
      return;
    }
    j.commands = j.commands || {};
    var name = base, n = 2;
    while (j.commands[name]) name = base + '-' + n++;
    j.commands[name] = obj;
    ta.value = JSON.stringify(j, null, 2);
    cmdsChanged();
    var det = document.getElementById('cu-cmds');
    det.open = true;
    cmdsMsg('Added "' + name + '": rename it, check it, then save.', false);
    det.scrollIntoView();
    var at = ta.value.indexOf('"' + name + '"');
    ta.focus();
    if (at >= 0) ta.setSelectionRange(at + 1, at + 1 + name.length);
  }

  function loadAlways() {
    post({ action: 'customs_approved' }).then(function (r) {
      var L = document.getElementById('cu-always-list'), es = r.entries || [];
      document.getElementById('cu-always-n').textContent = es.length;
      L.replaceChildren();
      if (!es.length) L.appendChild(el('p', 'muted', 'None. "Always approve" on a run card adds one.'));
      // alphabetical by command line
      var line = function (e) { return e.argv.map(quote).join(' '); };
      es.sort(function (a, b) { return line(a) < line(b) ? -1 : line(a) > line(b) ? 1 : 0; });
      es.forEach(function (e) {
        var row = el('div', 'always-row'), head = el('div', 'always-head');
        var what = el('pre', 'cmdline');
        what.appendChild(mixed([e.argv.map(quote).join(' ')])[0]);
        head.appendChild(what);
        var rm = el('button', 'small icon');
        rm.type = 'button';
        rm.appendChild(trashIcon());
        rm.setAttribute('aria-label', 'Remove');
        rm.title = 'Remove automatic approval';
        rm.addEventListener('click', function () {
          post({ action: 'customs_approved_remove', key: e.key }).then(function (x) { if (!x.ok) alert(x.message); loadAlways(); });
        });
        head.appendChild(rm);
        row.appendChild(head);
        var facts = factList();
        facts.add('program', e.program + ', sha256 ' + e.sha256);
        facts.add('folder', e.cwd);
        e.files.forEach(function (f) { facts.add('pinned', f.path + (f.sha256 ? ', sha256 ' + f.sha256 : ' (path only)')); });
        facts.add('since', when(e.added));
        row.appendChild(facts);
        L.appendChild(row);
      });
    }).catch(function () {});
  }

  function refresh() {
    if (busy) return;
    busy = true;
    post({ action: 'customs_list' })
      .then(function (d) {
        if (!d.ok) { document.getElementById('cu-status').textContent = d.message; return; }
        render(d);
        loadPending(d);
      })
      .catch(function (e) { document.getElementById('cu-status').textContent = 'No connection to the server (' + e.message + ')'; })
      .then(function () { busy = false; });
  }

  document.getElementById('cu-forget-all').addEventListener('click', function (e) {
    e.preventDefault();
    e.stopPropagation();
    if (confirm('Remove all decided declarations from this window? The log keeps them.')) forget({ all: '1' });
  });
  document.getElementById('cu-cmds-save').addEventListener('click', saveCmds);
  document.getElementById('cu-cmds-reload').addEventListener('click', function () {
    loadCmds(true).then(function () { lastSig = ''; refresh(); });
  });
  var cmdsText = document.getElementById('cu-cmds-text');
  cmdsText.addEventListener('input', cmdsChanged);
  cmdsText.addEventListener('scroll', syncBack);
  ['keyup', 'mouseup', 'focus'].forEach(function (ev) { cmdsText.addEventListener(ev, function () { helpHere(); }); });
  document.addEventListener('selectionchange', function () { if (document.activeElement === cmdsText) helpHere(); });
  document.getElementById('cu-help-toggle').addEventListener('click', function () {
    setHelp(document.getElementById('cu-help').hidden);
  });
  try { setHelp(localStorage.getItem('unbox-customs-help') === '1'); } catch (e) { setHelp(false); }
  var soundBox = document.getElementById('cu-sound-on');
  try { soundOn = localStorage.getItem('unbox-customs-sound') === '1'; } catch (e) { soundOn = false; }
  soundBox.checked = soundOn;
  soundBox.addEventListener('change', function () {
    soundOn = soundBox.checked;
    try { localStorage.setItem('unbox-customs-sound', soundOn ? '1' : '0'); } catch (e) {}
    soundUnlock().then(function () { soundNote(); chime(); });   // switched on: a chime to hear it
  });
  ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, soundUnlock, true); });
  soundUnlock();
  document.getElementById('cu-always').addEventListener('toggle', loadAlways);
  document.getElementById('cu-history').addEventListener('toggle', function (e) { if (e.target === this) fitStates(); });
  loadCmds();
  loadAlways();
  refresh();
  setInterval(function () { if (!document.hidden) refresh(); }, 2000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
})();
