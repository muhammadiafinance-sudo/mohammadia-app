/* ============================================================
   fbm.js — a small stand-in for the Firebase "compat" SDK
   (firebase.auth() + firebase.firestore()) that keeps the data in
   MySQL on your own Hostinger hosting, through api/auth.php and
   api/data.php.

   Only the parts of Firebase that the Mohammadia apps use are here:
   collection/doc references, get, set (merge), update, delete,
   batches, transactions, onSnapshot (documents and collections,
   live through short polling), where(), serverTimestamp,
   FieldValue.delete, Timestamp, and email/password sign-in.

   Writes show up on this device at once (like Firebase), then are
   confirmed by the server. Other devices see a change within a few
   seconds.
   ============================================================ */
(function () {
  'use strict';
  var API = window.FBM_API || 'api/';
  var POLL_MS = 2500, POLL_HIDDEN_MS = 20000;

  /* ---------------- errors and requests ---------------- */
  function FbmError(code, message) { var e = new Error(message || code); e.code = code; e.name = 'FirebaseError'; return e; }
  function post(file, body) {
    return fetch(API + file, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', 'X-App': 'mohammadia' },
      body: JSON.stringify(body || {})
    }).then(function (r) {
      return r.text().then(function (t) {
        var j = null; try { j = t ? JSON.parse(t) : null; } catch (e) {}
        if (r.ok && j && !j.error) return j;
        var code = j && j.error && j.error.code;
        if (!code) code = r.status === 401 ? 'unauthenticated' : r.status === 403 ? 'permission-denied' : r.status === 409 ? 'aborted' : r.status === 404 ? 'not-found' : 'internal';
        var err = FbmError(code, (j && j.error && j.error.message) || ('Server error ' + r.status));
        err.status = r.status;
        throw err;
      });
    }, function () { throw FbmError(file === 'auth.php' ? 'auth/network-request-failed' : 'unavailable', 'No connection to the server'); });
  }

  /* ---------------- values ---------------- */
  function Timestamp(seconds, nanoseconds) { this.seconds = seconds; this.nanoseconds = nanoseconds || 0; }
  Timestamp.fromMillis = function (ms) { ms = Number(ms) || 0; var s = Math.floor(ms / 1000); return new Timestamp(s, Math.round((ms - s * 1000) * 1e6)); };
  Timestamp.fromDate = function (d) { return Timestamp.fromMillis(d.getTime()); };
  Timestamp.now = function () { return Timestamp.fromMillis(Date.now()); };
  Timestamp.prototype.toMillis = function () { return this.seconds * 1000 + Math.floor(this.nanoseconds / 1e6); };
  Timestamp.prototype.toDate = function () { return new Date(this.toMillis()); };
  Timestamp.prototype.isEqual = function (o) { return o instanceof Timestamp && o.toMillis() === this.toMillis(); };
  Timestamp.prototype.valueOf = function () { return String(this.toMillis()).padStart(16, '0'); };
  Timestamp.prototype.toString = function () { return 'Timestamp(seconds=' + this.seconds + ', nanoseconds=' + this.nanoseconds + ')'; };
  Timestamp.prototype.toJSON = function () { return { seconds: this.seconds, nanoseconds: this.nanoseconds }; };

  function Sentinel(kind) { this.__fv = kind; }
  var FieldValue = {
    serverTimestamp: function () { return new Sentinel('serverTimestamp'); },
    delete: function () { return new Sentinel('delete'); }
  };

  function isPlain(v) { return v !== null && typeof v === 'object' && !(v instanceof Timestamp) && !(v instanceof Sentinel) && !(v instanceof Date) && !Array.isArray(v); }
  // app value -> stored JSON (Timestamps become {"__ts":ms}, sentinels {"__fv":kind})
  function enc(v) {
    if (v === undefined) return undefined;
    if (v === null || typeof v !== 'object') return (typeof v === 'number' && !isFinite(v)) ? null : v;
    if (v instanceof Timestamp) return { __ts: v.toMillis() };
    if (v instanceof Date) return { __ts: v.getTime() };
    if (v instanceof Sentinel) return { __fv: v.__fv };
    if (typeof v.toMillis === 'function' && typeof v.seconds === 'number') return { __ts: v.toMillis() };
    if (Array.isArray(v)) return v.map(function (x) { var e = enc(x); return e === undefined ? null : e; });
    if (typeof v.path === 'string' && v.firestore) return v.path;      // a reference: store its path
    var o = {};
    for (var k in v) if (Object.prototype.hasOwnProperty.call(v, k)) { var e = enc(v[k]); if (e !== undefined) o[k] = e; }
    return o;
  }
  // stored JSON -> app value (always a fresh copy, like Firebase's data())
  function dec(v) {
    if (v === null || typeof v !== 'object') return v;
    if (Array.isArray(v)) return v.map(dec);
    if (typeof v.__ts === 'number' && Object.keys(v).length === 1) return Timestamp.fromMillis(v.__ts);
    var o = {};
    for (var k in v) o[k] = dec(v[k]);
    return o;
  }
  function clone(v) { return v === undefined ? undefined : JSON.parse(JSON.stringify(v)); }

  /* Local copy of a write, so this device sees it at once (the server does the same, for real). */
  function resolveFv(v, now) {
    if (v === null || typeof v !== 'object') return v;
    if (Array.isArray(v)) return v.map(function (x) { return resolveFv(x, now); });
    if (v.__fv === 'serverTimestamp') return { __ts: now };
    var o = {};
    for (var k in v) { if (v[k] && v[k].__fv === 'delete') continue; o[k] = resolveFv(v[k], now); }
    return o;
  }
  function isObj(v) { return v !== null && typeof v === 'object' && !Array.isArray(v) && !(typeof v.__ts === 'number' && Object.keys(v).length === 1); }
  function mergeInto(base, patch, now) {
    for (var k in patch) {
      var p = patch[k];
      if (p && p.__fv === 'delete') { delete base[k]; continue; }
      if (p && p.__fv === 'serverTimestamp') { base[k] = { __ts: now }; continue; }
      if (isObj(p) && !p.__fv) { if (!isObj(base[k])) base[k] = {}; mergeInto(base[k], p, now); }
      else base[k] = resolveFv(p, now);
    }
    return base;
  }
  function applyUpdate(base, fields, now) {
    for (var fp in fields) {
      var parts = fp.split('.'), o = base;
      for (var i = 0; i < parts.length - 1; i++) { if (!isObj(o[parts[i]])) o[parts[i]] = {}; o = o[parts[i]]; }
      var last = parts[parts.length - 1], v = fields[fp];
      if (v && v.__fv === 'delete') delete o[last];
      else o[last] = resolveFv(v, now);
    }
    return base;
  }
  function applyWrite(state, w, now) {   // state: {exists, data}
    if (w.o === 'delete') return { exists: false, data: null };
    if (w.o === 'update') { if (!state.exists) return state; return { exists: true, data: applyUpdate(clone(state.data) || {}, w.d, now) }; }
    if (w.m) return { exists: true, data: mergeInto(state.exists ? (clone(state.data) || {}) : {}, w.d, now) };
    return { exists: true, data: resolveFv(w.d, now) };
  }
  function getField(data, fp) {
    if (!data) return undefined;
    var parts = String(fp).split('.'), o = data;
    for (var i = 0; i < parts.length; i++) { if (o === null || typeof o !== 'object') return undefined; o = o[parts[i]]; }
    return o;
  }
  function cmpVal(a, b) {
    if (a && typeof a.__ts === 'number') a = a.__ts;
    if (b && typeof b.__ts === 'number') b = b.__ts;
    if (a === b) return 0;
    if (typeof a === typeof b && (typeof a === 'number' || typeof a === 'string')) return a < b ? -1 : 1;
    return NaN;
  }
  function matches(data, wh) {
    for (var i = 0; i < wh.length; i++) {
      var v = getField(data, wh[i][0]), op = wh[i][1], x = wh[i][2];
      if (v === undefined) return false;
      if (op === 'in') { if (!x.some(function (y) { return cmpVal(v, y) === 0; })) return false; continue; }
      if (op === 'array-contains') { if (!Array.isArray(v) || !v.some(function (y) { return cmpVal(y, x) === 0; })) return false; continue; }
      var c = cmpVal(v, x);
      if (op === '==' && c !== 0) return false;
      if (op === '!=' && c === 0) return false;
      if (op === '>' && !(c > 0)) return false;
      if (op === '>=' && !(c >= 0)) return false;
      if (op === '<' && !(c < 0)) return false;
      if (op === '<=' && !(c <= 0)) return false;
    }
    return true;
  }

  /* ---------------- paths ---------------- */
  function splitPath(p) { return String(p).split('/').filter(function (s) { return s !== ''; }); }
  function parentOf(path) { var s = splitPath(path); s.pop(); return s.join('/'); }
  function lastOf(path) { var s = splitPath(path); return s[s.length - 1]; }
  function autoId() { var c = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', s = '', r = new Uint8Array(20); crypto.getRandomValues(r); for (var i = 0; i < 20; i++) s += c[r[i] % 62]; return s; }

  /* ---------------- the local cache ----------------
     path -> { sExists, sData, sRev (server copy), pend: [write…] (this device's unconfirmed writes) } */
  var cache = new Map();
  function entry(path) { var e = cache.get(path); if (!e) { e = { sExists: false, sData: null, sRev: -1, pend: [], known: false }; cache.set(path, e); } return e; }
  function view(e) {
    var st = { exists: e.sExists, data: e.sData };
    for (var i = 0; i < e.pend.length; i++) st = applyWrite(st, e.pend[i].w, e.pend[i].at);
    return st;
  }
  function serverDoc(path, rev, data) {      // data null = deleted / missing
    var e = entry(path);
    if (rev < e.sRev) return false;
    if (rev === e.sRev && e.known) return false;
    e.sRev = rev; e.sExists = data !== null && data !== undefined; e.sData = e.sExists ? data : null; e.known = true;
    touch(path);
    return true;
  }

  /* ---------------- listeners ---------------- */
  var docWatch = new Map();   // doc path -> {since, listeners:Set, ready}
  var colWatch = new Map();   // col path -> {since, listeners:Set, ready, members:Set(doc paths)}
  var dirtyDocs = new Set(), dirtyCols = new Set(), flushQueued = false;
  function touch(path) {
    dirtyDocs.add(path); dirtyCols.add(parentOf(path));
    if (!flushQueued) { flushQueued = true; Promise.resolve().then(flush); }
  }
  function flush() {
    flushQueued = false;
    var d = dirtyDocs, c = dirtyCols; dirtyDocs = new Set(); dirtyCols = new Set();
    d.forEach(function (p) { var w = docWatch.get(p); if (w && w.ready) w.listeners.forEach(function (l) { l.emit(); }); });
    c.forEach(function (p) { var w = colWatch.get(p); if (w && w.ready) w.listeners.forEach(function (l) { l.emit(); }); });
  }

  /* ---------------- snapshots ---------------- */
  function DocumentSnapshot(fs, path, st, pending, fromCache) {
    this.id = lastOf(path); this.ref = new DocumentReference(fs, path);
    this.exists = !!st.exists; this._d = st.exists ? st.data : null;
    this.metadata = { hasPendingWrites: !!pending, fromCache: !!fromCache, isEqual: function (o) { return o && o.hasPendingWrites === this.hasPendingWrites && o.fromCache === this.fromCache; } };
  }
  DocumentSnapshot.prototype.data = function () { return this.exists ? dec(this._d) : undefined; };
  DocumentSnapshot.prototype.get = function (fp) { return this.exists ? dec(getField(this._d, fp)) : undefined; };
  function docSnapFromCache(fs, path, fromCache) { var e = entry(path); return new DocumentSnapshot(fs, path, view(e), e.pend.length > 0, fromCache); }

  function QuerySnapshot(query, docs, changes, meta) {
    this.query = query; this.docs = docs; this.size = docs.length; this.empty = docs.length === 0;
    this._changes = changes; this.metadata = meta;
  }
  QuerySnapshot.prototype.forEach = function (fn, thisArg) { this.docs.forEach(fn, thisArg); };
  QuerySnapshot.prototype.docChanges = function () { return this._changes; };

  /* ---------------- polling ---------------- */
  var pollTimer = null, polling = false, pollAgain = false, authFail = null;
  function schedulePoll(ms) {
    clearTimeout(pollTimer);
    if (!docWatch.size && !colWatch.size) return;
    pollTimer = setTimeout(poll, ms != null ? ms : (document.hidden ? POLL_HIDDEN_MS : POLL_MS));
  }
  function poll() {
    if (polling) { pollAgain = true; return; }
    var w = [];
    docWatch.forEach(function (x, p) { if (x.ready) w.push({ t: 'd', p: p, s: x.since }); });
    colWatch.forEach(function (x, p) { if (x.ready) w.push({ t: 'c', p: p, s: x.since }); });
    if (!w.length) { schedulePoll(); return; }
    polling = true;
    post('data.php', { op: 'watch', w: w }).then(function (r) {
      online(true);
      (r.res || []).forEach(function (res, i) {
        var q = w[i], x = q.t === 'd' ? docWatch.get(q.p) : colWatch.get(q.p);
        (res.ch || []).forEach(function (c) {
          var path = q.t === 'd' ? q.p : q.p + '/' + c.id;
          serverDoc(path, c.r, c.d);
          if (x && q.t === 'c') x.members.add(path);
        });
        if (x && res.cur > x.since) x.since = res.cur;
      });
    }, function (e) {
      if (e.code === 'unauthenticated' || e.code === 'permission-denied') failAll(e);
      else online(false);
    }).then(function () {
      polling = false;
      if (pollAgain) { pollAgain = false; schedulePoll(0); } else schedulePoll();
    });
  }
  function failAll(e) {
    docWatch.forEach(function (x) { x.listeners.forEach(function (l) { l.fail(e); }); });
    colWatch.forEach(function (x) { x.listeners.forEach(function (l) { l.fail(e); }); });
    if (e.code === 'unauthenticated' && authObj) authObj._set(null);
  }
  var isOnline = true;
  function online(v) {
    if (isOnline === v) return; isOnline = v;
    docWatch.forEach(function (x) { x.listeners.forEach(function (l) { l.emit(true); }); });
    colWatch.forEach(function (x) { x.listeners.forEach(function (l) { l.emit(true); }); });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) schedulePoll(0); });
  window.addEventListener('online', function () { schedulePoll(0); });
  window.addEventListener('focus', function () { schedulePoll(0); });

  function parseObserver(args) {
    var a = [].slice.call(args), opts = {};
    if (a[0] && typeof a[0] === 'object' && typeof a[0].next !== 'function' && typeof a[0].error !== 'function' && typeof a[0] !== 'function') opts = a.shift();
    var next = a[0], error = a[1];
    if (next && typeof next === 'object') { error = next.error && next.error.bind(next); next = next.next && next.next.bind(next); }
    return { opts: opts, next: next || function () {}, error: error || function (e) { console.error('Snapshot listener error', e); } };
  }

  function loadDoc(path) {
    var w = docWatch.get(path);
    if (!w || w.ready || w.loading) return;
    w.loading = post('data.php', { op: 'get', p: path }).then(function (r) {
      w.loading = null;
      serverDoc(path, r.doc ? r.doc.r : 0, r.doc ? r.doc.d : null);
      entry(path).known = true;
      w.since = Math.max(w.since, r.cur || 0); w.ready = true;
      online(true);
      w.listeners.forEach(function (x) { x.emit(); });
      schedulePoll();
    }, function (e) {
      w.loading = null;
      if (e.code === 'unavailable') {
        online(false);
        var en = cache.get(path); if (en && (en.known || en.pend.length)) w.listeners.forEach(function (x) { x.emit(true, true); });
        setTimeout(function () { if (docWatch.get(path) === w && w.listeners.size) loadDoc(path); }, 5000);
      } else w.listeners.forEach(function (x) { x.fail(e); });
    });
  }
  function listenDoc(fs, path, args) {
    var ob = parseObserver(args), dead = false, last = null;
    var w = docWatch.get(path);
    if (!w) { w = { since: 0, listeners: new Set(), ready: false, loading: null }; docWatch.set(path, w); }
    var l = {
      emit: function (metaOnly, force) {
        if (dead || (!w.ready && !force)) return;
        var e = entry(path), st = view(e), pending = e.pend.length > 0;
        var dsig = JSON.stringify([st.exists, st.data]), msig = pending + '|' + !isOnline;
        if (last && last.d === dsig && last.m === msig) return;
        var metaOnlyChange = last && last.d === dsig;
        if (metaOnlyChange && metaOnly && !ob.opts.includeMetadataChanges) { last.m = msig; return; }
        last = { d: dsig, m: msig };
        try { ob.next(new DocumentSnapshot(fs, path, st, pending, !isOnline)); } catch (er) { console.error(er); }
      },
      fail: function (e) { if (dead) return; dead = true; w.listeners.delete(l); try { ob.error(e); } catch (er) { console.error(er); } }
    };
    w.listeners.add(l);
    if (w.ready) setTimeout(function () { l.emit(); }, 0); else loadDoc(path);
    return function () { dead = true; w.listeners.delete(l); if (!w.listeners.size && docWatch.get(path) === w) docWatch.delete(path); };
  }

  function queryDocs(query) {
    var w = colWatch.get(query._col), out = [];
    var seen = new Set();
    var consider = function (p) {
      if (seen.has(p)) return; seen.add(p);
      var e = cache.get(p); if (!e) return;
      var st = view(e); if (!st.exists) return;
      if (query._wh.length && !matches(st.data, query._wh)) return;
      out.push({ path: p, st: st, pending: e.pend.length > 0 });
    };
    if (w) w.members.forEach(consider);
    cache.forEach(function (e, p) { if (e.pend.length && parentOf(p) === query._col) consider(p); });
    out.sort(function (a, b) { var x = lastOf(a.path), y = lastOf(b.path); return x < y ? -1 : x > y ? 1 : 0; });
    return out;
  }

  function listenQuery(query, args) {
    var fs = query.firestore, ob = parseObserver(args), dead = false, prev = null, lastMeta = null;
    var path = query._col, w = colWatch.get(path);
    var l = {
      ready: false,
      emit: function (metaOnly) {
        if (dead || !l.ready) return;
        var list = queryDocs(query), cur = new Map(), changes = [], anyPending = false;
        list.forEach(function (x, i) { cur.set(x.path, { sig: JSON.stringify(x.st.data), pending: x.pending, i: i }); if (x.pending) anyPending = true; });
        var docs = list.map(function (x) { return new DocumentSnapshot(fs, x.path, x.st, x.pending, !isOnline); });
        if (prev) {
          prev.forEach(function (v, p) {
            if (!cur.has(p)) { var e = entry(p); changes.push({ type: 'removed', doc: new DocumentSnapshot(fs, p, { exists: true, data: v.data }, false, !isOnline), oldIndex: v.i, newIndex: -1 }); }
          });
          list.forEach(function (x, i) {
            var o = prev.get(x.path);
            if (!o) changes.push({ type: 'added', doc: docs[i], oldIndex: -1, newIndex: i });
            else if (o.sig !== JSON.stringify(x.st.data) || (ob.opts.includeMetadataChanges && o.pending !== x.pending)) changes.push({ type: 'modified', doc: docs[i], oldIndex: o.i, newIndex: i });
          });
        } else docs.forEach(function (d, i) { changes.push({ type: 'added', doc: d, oldIndex: -1, newIndex: i }); });
        var meta = { hasPendingWrites: anyPending, fromCache: !isOnline };
        var metaChanged = !lastMeta || lastMeta.hasPendingWrites !== meta.hasPendingWrites || lastMeta.fromCache !== meta.fromCache;
        if (prev && !changes.length) {
          if (!metaChanged) return;
          if (metaOnly && !ob.opts.includeMetadataChanges) { lastMeta = meta; return; }
        }
        var np = new Map(); list.forEach(function (x, i) { np.set(x.path, { sig: JSON.stringify(x.st.data), data: x.st.data, pending: x.pending, i: i }); });
        prev = np; lastMeta = meta;
        try { ob.next(new QuerySnapshot(query, docs, changes, meta)); } catch (er) { console.error(er); }
      },
      fail: function (e) { if (dead) return; dead = true; if (w) w.listeners.delete(l); try { ob.error(e); } catch (er) { console.error(er); } }
    };
    // Each listener loads its own (possibly filtered) result first, then joins the shared watch of its collection.
    function load() {
      post('data.php', { op: 'query', p: path, wh: query._wh.map(function (x) { return [x[0], x[1], enc(x[2])]; }) }).then(function (r) {
        if (dead) return;
        w = colWatch.get(path);
        if (!w) { w = { since: r.cur || 0, listeners: new Set(), ready: true, members: new Set() }; colWatch.set(path, w); }
        (r.docs || []).forEach(function (d) { var p = path + '/' + d.id; serverDoc(p, d.r, d.d); w.members.add(p); });
        if (!w.ready) { w.ready = true; w.since = r.cur || 0; }
        else if ((r.cur || 0) < w.since) { /* the shared watch is already further: fine */ }
        else if (w.listeners.size === 0) w.since = r.cur || 0;
        w.listeners.add(l);
        l.ready = true; online(true);
        l.emit();
        schedulePoll();
      }, function (e) {
        if (dead) return;
        if (e.code === 'unavailable') { online(false); setTimeout(load, 5000); }
        else l.fail(e);
      });
    }
    load();
    return function () { dead = true; if (w) { w.listeners.delete(l); if (!w.listeners.size) colWatch.delete(path); } };
  }

  /* ---------------- writes ---------------- */
  function commit(writes, reads) {
    var now = Date.now(), tokens = [];
    // show it here at once (not for transactions: those are confirmed first, like in Firebase)
    if (!reads) writes.forEach(function (w) { var e = entry(w.p), t = { w: w, at: now }; e.pend.push(t); tokens.push([e, t, w.p]); touch(w.p); });
    var body = { op: 'commit', writes: writes.map(function (w) { return { o: w.o, p: w.p, d: w.d, m: !!w.m }; }) };
    if (reads) body.reads = reads;
    var done = function () { tokens.forEach(function (x) { var i = x[0].pend.indexOf(x[1]); if (i >= 0) x[0].pend.splice(i, 1); touch(x[2]); }); };
    return post('data.php', body).then(function (r) {
      (r.res || []).forEach(function (x) { serverDoc(x.p, x.r, x.d); });
      done(); online(true);
      clearTimeout(pollTimer); schedulePoll(250);
    }, function (e) { done(); if (e.code === 'unavailable') online(false); throw e; });
  }

  function checkData(d) { if (!d || typeof d !== 'object' || Array.isArray(d)) throw FbmError('invalid-argument', 'Document data must be an object'); return enc(d); }
  function updateArgs(args) {
    if (typeof args[0] === 'string') { var o = {}; for (var i = 0; i < args.length; i += 2) o[args[i]] = args[i + 1]; return enc(o); }
    return checkData(args[0]);
  }

  /* ---------------- references ---------------- */
  function DocumentReference(fs, path) { this.firestore = fs; this.path = path; this.id = lastOf(path); }
  Object.defineProperty(DocumentReference.prototype, 'parent', { get: function () { return new CollectionReference(this.firestore, parentOf(this.path)); } });
  DocumentReference.prototype.collection = function (name) { return new CollectionReference(this.firestore, this.path + '/' + name); };
  DocumentReference.prototype.isEqual = function (o) { return o && o.path === this.path; };
  DocumentReference.prototype.get = function (opts) {
    var fs = this.firestore, path = this.path;
    if (opts && opts.source === 'cache') { var e = cache.get(path); if (!e || !e.known) return Promise.reject(FbmError('unavailable', 'Not in cache')); return Promise.resolve(docSnapFromCache(fs, path, true)); }
    return post('data.php', { op: 'get', p: path }).then(function (r) {
      serverDoc(path, r.doc ? r.doc.r : 0, r.doc ? r.doc.d : null); entry(path).known = true; online(true);
      return docSnapFromCache(fs, path, false);
    }, function (e) {
      var en = cache.get(path);
      if (e.code === 'unavailable' && (!opts || opts.source !== 'server') && en && en.known) return docSnapFromCache(fs, path, true);
      throw e;
    });
  };
  DocumentReference.prototype.set = function (data, opts) { return commit([{ o: 'set', p: this.path, d: checkData(data), m: !!(opts && (opts.merge || opts.mergeFields)) }]); };
  DocumentReference.prototype.update = function () { return commit([{ o: 'update', p: this.path, d: updateArgs(arguments) }]); };
  DocumentReference.prototype.delete = function () { return commit([{ o: 'delete', p: this.path }]); };
  DocumentReference.prototype.onSnapshot = function () { return listenDoc(this.firestore, this.path, arguments); };

  function Query(fs, col, wh) { this.firestore = fs; this._col = col; this._wh = wh || []; }
  Query.prototype.where = function (f, op, v) { return new Query(this.firestore, this._col, this._wh.concat([[String(f), op, v]])); };
  Query.prototype.orderBy = function () { return this; };
  Query.prototype.limit = function () { return this; };
  Query.prototype.onSnapshot = function () { return listenQuery(this, arguments); };
  Query.prototype.get = function () {
    var q = this, fs = this.firestore;
    return post('data.php', { op: 'query', p: q._col, wh: q._wh.map(function (x) { return [x[0], x[1], enc(x[2])]; }) }).then(function (r) {
      online(true);
      var docs = (r.docs || []).map(function (d) { var p = q._col + '/' + d.id; serverDoc(p, d.r, d.d); return new DocumentSnapshot(fs, p, { exists: true, data: d.d }, false, false); });
      docs.sort(function (a, b) { return a.id < b.id ? -1 : a.id > b.id ? 1 : 0; });
      return new QuerySnapshot(q, docs, docs.map(function (d, i) { return { type: 'added', doc: d, oldIndex: -1, newIndex: i }; }), { hasPendingWrites: false, fromCache: false });
    });
  };

  function CollectionReference(fs, path) { Query.call(this, fs, path, []); this.path = path; this.id = lastOf(path); }
  CollectionReference.prototype = Object.create(Query.prototype);
  CollectionReference.prototype.constructor = CollectionReference;
  Object.defineProperty(CollectionReference.prototype, 'parent', { get: function () { var p = parentOf(this.path); return p ? new DocumentReference(this.firestore, p) : null; } });
  CollectionReference.prototype.doc = function (id) { return new DocumentReference(this.firestore, this.path + '/' + (id == null ? autoId() : String(id))); };
  CollectionReference.prototype.add = function (data) { var r = this.doc(); return r.set(data).then(function () { return r; }); };

  function WriteBatch() { this._w = []; }
  WriteBatch.prototype.set = function (ref, data, opts) { this._w.push({ o: 'set', p: ref.path, d: checkData(data), m: !!(opts && (opts.merge || opts.mergeFields)) }); return this; };
  WriteBatch.prototype.update = function (ref) { this._w.push({ o: 'update', p: ref.path, d: updateArgs([].slice.call(arguments, 1)) }); return this; };
  WriteBatch.prototype.delete = function (ref) { this._w.push({ o: 'delete', p: ref.path }); return this; };
  WriteBatch.prototype.commit = function () { return this._w.length ? commit(this._w) : Promise.resolve(); };

  function Transaction(fs) { this._fs = fs; this._w = []; this._r = {}; }
  Transaction.prototype.get = function (ref) {
    var self = this, fs = this._fs, path = ref.path;
    return post('data.php', { op: 'get', p: path }).then(function (r) {
      var rev = r.doc ? r.doc.r : 0;
      self._r[path] = rev;
      serverDoc(path, rev, r.doc ? r.doc.d : null); entry(path).known = true;
      return new DocumentSnapshot(fs, path, { exists: !!(r.doc && r.doc.d), data: r.doc ? r.doc.d : null }, false, false);
    });
  };
  Transaction.prototype.set = WriteBatch.prototype.set;
  Transaction.prototype.update = WriteBatch.prototype.update;
  Transaction.prototype.delete = WriteBatch.prototype.delete;

  /* ---------------- Firestore ---------------- */
  function Firestore() {}
  Firestore.prototype.settings = function () {};
  Firestore.prototype.enablePersistence = function () { return Promise.resolve(); };
  Firestore.prototype.enableNetwork = function () { return Promise.resolve(); };
  Firestore.prototype.disableNetwork = function () { return Promise.resolve(); };
  Firestore.prototype.collection = function (p) { return new CollectionReference(this, splitPath(p).join('/')); };
  Firestore.prototype.doc = function (p) { return new DocumentReference(this, splitPath(p).join('/')); };
  Firestore.prototype.batch = function () { return new WriteBatch(); };
  Firestore.prototype.runTransaction = function (fn) {
    var fs = this, tries = 0;
    function attempt() {
      var tx = new Transaction(fs);
      return Promise.resolve().then(function () { return fn(tx); }).then(function (result) {
        var reads = Object.keys(tx._r).map(function (p) { return { p: p, r: tx._r[p] }; });
        if (!tx._w.length) return result;
        return commit(tx._w, reads).then(function () { return result; });
      }).catch(function (e) {
        if (e && e.code === 'aborted' && ++tries < 6) return new Promise(function (r) { setTimeout(r, 80 * tries + Math.random() * 120); }).then(attempt);
        throw e;
      });
    }
    return attempt();
  };
  var fsSingleton = null;

  /* ---------------- Auth ---------------- */
  function User(u) { this.uid = u.uid; this.email = u.email; this.role = u.role; this.passwordUpdatedAt = u.pwAt || 0; this.displayName = null; this.emailVerified = true; }
  User.prototype.getIdToken = function () { return Promise.resolve('session'); };
  User.prototype.reload = function () { return Promise.resolve(); };
  function Auth() { this.currentUser = null; this._subs = []; this._loaded = null; }
  Auth.prototype._load = function () {
    var self = this;
    if (!this._loaded) this._loaded = post('auth.php', { action: 'me' }).then(function (r) { self.currentUser = r.user ? new User(r.user) : null; }, function () { self.currentUser = null; });
    return this._loaded;
  };
  Auth.prototype._set = function (u) { this.currentUser = u; var s = this._subs.slice(); s.forEach(function (cb) { try { cb(u); } catch (e) { console.error(e); } }); };
  Auth.prototype.onAuthStateChanged = function (cb) {
    var self = this, live = true;
    var wrap = function (u) { if (live) cb(u); };
    this._load().then(function () { if (live) { self._subs.push(wrap); cb(self.currentUser); } });
    return function () { live = false; var i = self._subs.indexOf(wrap); if (i >= 0) self._subs.splice(i, 1); };
  };
  Auth.prototype.signInWithEmailAndPassword = function (email, password) {
    var self = this;
    return post('auth.php', { action: 'login', email: email, password: password }).then(function (r) {
      var u = new User(r.user); self._loaded = Promise.resolve(); self._set(u);
      return { user: u };
    });
  };
  Auth.prototype.signOut = function () {
    var self = this;
    return post('auth.php', { action: 'logout' }).catch(function () {}).then(function () { self._loaded = Promise.resolve(); self._set(null); });
  };
  Auth.prototype.changePassword = function (current, next) { return post('auth.php', { action: 'password', current: current, next: next }); };
  Auth.prototype.sendPasswordResetEmail = function () { return Promise.reject(FbmError('auth/reset-on-server', 'Passwords are reset on the server (setup.php)')); };
  Auth.prototype.setPersistence = function () { return Promise.resolve(); };
  var authObj = null;

  /* ---------------- firebase namespace ---------------- */
  var app = { name: '[DEFAULT]', options: {} };
  var firebase = {
    apps: [],
    initializeApp: function (cfg) { app.options = cfg || {}; if (!firebase.apps.length) firebase.apps.push(app); return app; },
    app: function () { return app; },
    firestore: function () { return fsSingleton || (fsSingleton = new Firestore()); },
    auth: function () { return authObj || (authObj = new Auth()); }
  };
  firebase.firestore.FieldValue = FieldValue;
  firebase.firestore.Timestamp = Timestamp;
  firebase.firestore.FieldPath = { documentId: function () { return '__name__'; } };
  firebase.auth.Auth = { Persistence: { LOCAL: 'local', SESSION: 'session', NONE: 'none' } };
  firebase.__mysql = true;
  window.firebase = firebase;
})();
