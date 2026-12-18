/* window.FB for the Sunnah app (it was written for the modular Firebase SDK), on top of js/fbm.js (PHP + MySQL).
   - The data lives in one document, users/sunnah, whatever the user id.
   - Only the Sunnah login may use this page: anyone else (or nobody) goes back to the one login page. */
(function () {
  'use strict';
  var fb = window.firebase;
  function home() { location.replace('./'); }
  function wrapSnap(s) {
    return { exists: function () { return !!s.exists; }, data: function () { return s.data(); }, metadata: s.metadata, id: s.id };
  }
  window.FB = {
    initializeApp: function (cfg) { return fb.initializeApp(cfg); },
    getAuth: function () { return fb.auth(); },
    getFirestore: function () { return fb.firestore(); },
    setPersistence: function () { return Promise.resolve(); },
    browserLocalPersistence: 'local',
    onAuthStateChanged: function (auth, cb) {
      return auth.onAuthStateChanged(function (u) {
        if (!u || u.role !== 'sunnah') { home(); return; }
        cb(u);
      });
    },
    signInWithEmailAndPassword: function () { home(); return new Promise(function () {}); },
    createUserWithEmailAndPassword: function () { return Promise.reject({ code: 'auth/operation-not-allowed', message: 'Accounts are made on the server (setup.php)' }); },
    signOut: function (auth) { return auth.signOut(); },
    sendPasswordResetEmail: function () { return Promise.reject({ code: 'auth/reset-on-server', message: 'Passwords are reset on the server (setup.php)' }); },
    doc: function (fs, col) { return fs.collection(col).doc('sunnah'); },
    onSnapshot: function (ref, next, err) { return ref.onSnapshot(function (s) { next(wrapSnap(s)); }, err); },
    setDoc: function (ref, data) { return ref.set(data); },
    serverTimestamp: function () { return fb.firestore.FieldValue.serverTimestamp(); }
  };
})();
