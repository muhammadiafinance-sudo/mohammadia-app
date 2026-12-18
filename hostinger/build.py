#!/usr/bin/env python3
"""Builds the ONE Mohammadia app for Hostinger (PHP + MySQL) from the two apps.

    python3 hostinger/build.py [path/to/mohammadia-app/index.html] [path/to/ShopBankHisab/index.html]

  * public_html/index.html  <- the POS app (mohammadia-app/index.html)
        - one login page: Shop · Bank · Sunnah (Employee switched off)
        - Bank goes to bank.html; Shop gets "Hisab Dashboard" and "Daily Hisab" in its sidebar
  * public_html/sunnah.html <- the Sunnah app (muhammadiafinance-sudo/siam), for the Sunnah login
  * public_html/bank.html   <- the Bank portal + shop hisab app (ShopBankHisab/index.html)
        - opened on its own for the Bank login
        - opened inside the POS (bank.html?embed=daily) for the shop's hisab pages

Firebase is replaced by js/fbm.js, which talks to the PHP API in public_html/api/ (MySQL).
The source files are only read. Each change below must match exactly once, so if one of
the apps changes in a way this script does not expect, the build stops and says where.
"""
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, 'public_html')
POS_SRC = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, '..', 'index.html')
HISAB_SRC = sys.argv[2] if len(sys.argv) > 2 else os.path.join(HERE, 'src', 'shopbankhisab-index.html')

FIREBASE_TAGS = (
    '<script src="https://www.gstatic.com/firebasejs/10.13.0/firebase-app-compat.js"></script>\n'
    '<script src="https://www.gstatic.com/firebasejs/10.13.0/firebase-firestore-compat.js"></script>\n'
    '<script src="https://www.gstatic.com/firebasejs/10.13.0/firebase-auth-compat.js"></script>'
)
SHIM_TAG = '<script src="js/fbm.js"></script>'


class Doc:
    def __init__(self, path, name):
        if not os.path.exists(path):
            sys.exit('build: not found: ' + path)
        self.s = open(path, encoding='utf-8').read()
        self.name = name

    def rep(self, old, new, count=1):
        n = self.s.count(old)
        if n != count:
            sys.exit('build (%s): expected %d match(es), found %d, for:\n  %s' % (self.name, count, n, old[:160]))
        self.s = self.s.replace(old, new)

    def rep_first(self, old, new):
        i = self.s.find(old)
        if i < 0:
            sys.exit('build (%s): not found: %s' % (self.name, old))
        self.s = self.s[:i] + new + self.s[i + len(old):]

    def rep_last(self, old, new):
        i = self.s.rfind(old)
        if i < 0:
            sys.exit('build (%s): not found: %s' % (self.name, old))
        self.s = self.s[:i] + new + self.s[i + len(old):]

    def rep_func(self, start, end, new):
        """Replace from `start` up to (not including) `end`."""
        i = self.s.find(start)
        if i < 0 or self.s.count(start) != 1:
            sys.exit('build (%s): function start not found once: %s' % (self.name, start[:100]))
        j = self.s.find(end, i)
        if j < 0:
            sys.exit('build (%s): function end not found: %s' % (self.name, end[:100]))
        self.s = self.s[:i] + new + self.s[j:]


ICON_HISAB_DASH = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg>'
ICON_HISAB_DAY = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h11a3 3 0 013 3v13H8a3 3 0 01-3-3z"/><path d="M5 17a3 3 0 013-3h11M9 8h6"/></svg>'
EYE = ('<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" '
       'stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>')
EYE_OFF = ('<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" '
           'stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18M10.6 5.1A10.5 10.5 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.1'
           'M6.6 6.6C3.7 8.4 2 12 2 12s3.5 7 10 7c1.8 0 3.4-.5 4.8-1.3M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>')
ICON_BANK = ('<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" '
             'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10l9-6 9 6"/>'
             '<path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8"/><path d="M3 21h18"/></svg>')


def build_pos():
    d = Doc(POS_SRC, 'POS index.html')

    # ---- Firebase -> MySQL ----
    d.rep(FIREBASE_TAGS, SHIM_TAG)
    # the old Firebase project config is not used any more: remove it
    d.rep_func("/* 🔥 PASTE YOUR OWN FIREBASE PROJECT CONFIG HERE", "firebase.initializeApp(firebaseConfig);",
               "/* Data and logins are on this website's own MySQL database (js/fbm.js -> api/), not Firebase. */\n"
               "const firebaseConfig = { projectId: 'mysql' };\n")
    d.rep("const ROLE_EMAILS = {'muhammadiafinance+admin@gmail.com':'admin','muhammadiafinance+employee@gmail.com':'employee'};",
          "const ROLE_EMAILS = {'muhammadiafinance+admin@gmail.com':'admin','muhammadiafinance+employee@gmail.com':'employee'};\n"
          "const BANK_EMAIL = 'muhammadiafinance+bank@gmail.com';   // Bank login: opens bank.html\n"
          "const SUNNAH_EMAIL = 'muhammadiafinance+sunnah@gmail.com';   // Sunnah login: opens sunnah.html")
    # when the password was last changed: now from our own server
    d.rep_func('async function passwordChangedAt(user){', '/* A permanent id for this device',
               'async function passwordChangedAt(user){return +(user&&user.passwordUpdatedAt)||0}\n')

    # ---- one login page: Shop · Employee · Bank ----
    # the login page now has the look of the Shop/Bank (Hisab) app: src/login.html + src/login.css
    d.rep_func('<!-- ===================== LOGIN SCREEN ===================== -->\n<div id="loginScreen">', '<div class="app" id="mainApp"',
               '<!-- ===================== LOGIN SCREEN (look of the Shop/Bank app) ===================== -->\n'
               + open(os.path.join(HERE, 'src', 'login.html'), encoding='utf-8').read() + '\n')
    d.rep_first('</head>', '<style id="loginNlCss">\n' + open(os.path.join(HERE, 'src', 'login.css'), encoding='utf-8').read() + '</style>\n</head>')
    d.rep('<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Bengali',
          '<link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&display=swap" rel="stylesheet">\n'
          '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Bengali')
    d.rep("  pwToggleBtn.textContent = inp.type==='password' ? '👁️' : '🙈';",
          "  pwToggleBtn.innerHTML = inp.type==='password' ? " + repr(EYE) + " : " + repr(EYE_OFF) + ";")
    d.rep("  var rd=$('bkRoleDesc');if(rd)rd.textContent=role==='admin'?'Sales, stock & daily cash — full access.':'Sales & stock — staff access.';",
          "  var rd=$('bkRoleDesc');if(rd)rd.textContent=role==='admin'?'Sales, stock, daily cash & daily hisab — full access.':role==='bank'?'DBBL daily hisab, remittance & bank dashboard.':role==='sunnah'?'Remittance & Sunnah ledger.':'Sales & stock — staff access.';\n"
          "  var rb=$('roleBtnBank');if(rb){rb.classList.toggle('active',role==='bank');rb.setAttribute('aria-selected',role==='bank'?'true':'false')}\n"
          "  var rs=$('roleBtnSunnah');if(rs){rs.classList.toggle('active',role==='sunnah');rs.setAttribute('aria-selected',role==='sunnah'?'true':'false')}")
    d.rep("    const cred=await fbAuth.signInWithEmailAndPassword(emailForRole(loginRoleChoice),pw);",
          "    if(loginRoleChoice==='bank'){await fbAuth.signInWithEmailAndPassword(BANK_EMAIL,pw);loginPassword.value='';location.href='bank.html';return}\n"
          "    if(loginRoleChoice==='sunnah'){await fbAuth.signInWithEmailAndPassword(SUNNAH_EMAIL,pw);loginPassword.value='';location.href='sunnah.html';return}\n"
          "    const cred=await fbAuth.signInWithEmailAndPassword(emailForRole(loginRoleChoice),pw);")
    d.rep_func('async function forgotPassword(){', 'function toggleLoginPw(){',
               "async function forgotPassword(){\n"
               "  const msg=$('forgotMsg');msg.style.display='block';msg.style.background='#fff4d6';msg.style.color='#8a5a00';\n"
               "  msg.textContent='Ask the shop owner to set a new password on the setup page of this website (setup.php, needs the setup key). A logged-in user can also change it under Change Password.';\n"
               "}\n")
    # a signed-in Bank user who opens the shop address goes to the Bank portal
    d.rep("  let role=user?roleOfUser(user):null;\n  if(user&&!role){try{await fbAuth.signOut()}catch(e){}user=null}",
          "  if(user&&String(user.email||'').toLowerCase()===BANK_EMAIL){location.replace('bank.html');return}\n"
          "  if(user&&String(user.email||'').toLowerCase()===SUNNAH_EMAIL){location.replace('sunnah.html');return}\n"
          "  let role=user?roleOfUser(user):null;\n  if(user&&!role){try{await fbAuth.signOut()}catch(e){}user=null}")

    # ---- Change Password: type the current and the new password (no email link any more) ----
    d.rep_func('<p class="hint">For security, a password-change link is sent to the shop\'s Gmail inbox.',
               '<div class="status" id="pwModalStatus"',
               '<p class="hint">Change the password of the login you are using now. Every other device of this login is signed out.</p>\n'
               '<div style="display:grid;gap:10px;max-width:380px">'
               '<input type="password" id="pwCur" placeholder="Current password" autocomplete="current-password">'
               '<input type="password" id="pwNew" placeholder="New password (6+ characters)" autocomplete="new-password">'
               '<input type="password" id="pwNew2" placeholder="New password again" autocomplete="new-password"></div>\n'
               '<div class="actions" style="margin-top:16px"><button class="green" id="pwSendBtn" onclick="submitPwChange()">🔑 Change password</button></div>\n')
    d.rep("  const b=$('pwSendBtn');if(b){b.disabled=false;b.textContent='📧 Send password-change link'}",
          "  const b=$('pwSendBtn');if(b){b.disabled=false;b.textContent='🔑 Change password'}['pwCur','pwNew','pwNew2'].forEach(function(i){var x=$(i);if(x)x.value=''});")
    d.rep_func('async function submitPwChange(){', "\nconst KEY='mohammadia_final_v4';",
               "async function submitPwChange(){\n"
               "  const status=$('pwModalStatus'),btn=$('pwSendBtn');\n"
               "  const bad=t=>{status.textContent=t;status.style.color='var(--maroon)'};\n"
               "  const cur=$('pwCur').value,nw=$('pwNew').value,nw2=$('pwNew2').value;\n"
               "  if(!fbAuth.currentUser)return bad('You are not signed in. Please log in again.');\n"
               "  if(!cur||!nw)return bad('Type the current and the new password.');\n"
               "  if(nw.length<6)return bad('The new password must have at least 6 characters.');\n"
               "  if(nw!==nw2)return bad('The two new passwords are not the same.');\n"
               "  btn.disabled=true;status.style.color='var(--muted)';status.textContent='Saving…';\n"
               "  try{\n"
               "    const r=await fbAuth.changePassword(cur,nw);\n"
               "    if(fbAuth.currentUser)fbAuth.currentUser.passwordUpdatedAt=r.pwAt||Date.now();\n"
               "    ['pwCur','pwNew','pwNew2'].forEach(i=>{$(i).value=''});\n"
               "    status.style.color='#2c5a3e';status.textContent='Password changed. Use the new password from now on.';\n"
               "  }catch(e){\n"
               "    const c=(e&&e.code)||'';\n"
               "    bad(c==='auth/wrong-password'?'The current password is not right.':c==='auth/weak-password'?'The new password is too short.':c==='auth/network-request-failed'||c==='unavailable'?'No internet connection.':'Could not change the password'+(c?' ('+c+')':'')+'.');\n"
               "  }\n"
               "  btn.disabled=false;\n"
               "}\n")

    # ---- Shop sidebar: the shop's hisab pages (from bank.html) ----
    d.rep('    <div class="sb-group admin-only">Manage</div>',
          '    <button class="sb-item admin-only" data-page="hisab:dash" onclick="openHisabPage(\'dash\')">' + ICON_HISAB_DASH + '<span>Hisab Dashboard</span></button>\n'
          '    <button class="sb-item admin-only" data-page="hisab:daily" onclick="openHisabPage(\'daily\')">' + ICON_HISAB_DAY + '<span>Daily Hisab</span></button>\n'
          '    <div class="sb-group admin-only">Manage</div>')
    d.rep('<div class="modal" id="selfExpModal" aria-hidden="true">',
          '<div class="modal" id="hisabModal" aria-hidden="true"><div class="modalbox wide-modal hisab-host">'
          '<button class="close" onclick="closeActionModal(\'hisabModal\')" aria-label="Close">✕ Close</button>'
          '<iframe id="hisabHostFrame" title="Shop hisab"></iframe></div></div>\n'
          '<div class="modal" id="selfExpModal" aria-hidden="true">')
    d.rep("if(cur==='businessModal')cur='biz:'+(window._bizPage||'due');",
          "if(cur==='hisabModal')cur='hisab:'+(window._hisabPage||'dash');if(cur==='businessModal')cur='biz:'+(window._bizPage||'due');")
    # the grouped sidebar (Sidebar v2) gets its own "Hisab" section
    d.rep(" ['Manage','manage',['dataModal','sessionsModal']]",
          " ['Hisab','hisab',['hisab:dash','hisab:daily']],\n ['Manage','manage',['dataModal','sessionsModal']]")
    d.rep('<title>Mohammadia Library & Computer — Pro Offline</title>', '<title>Mohammadia</title>')
    # no curtain animation when the app opens (login, logout and the bank's pass-through)
    d.rep('<div id="bootOverlay" class="curtain lift"', '<div id="bootOverlay" class="curtain lift" style="display:none"')
    d.rep("  const shown=performance.now();if(shown<750){o._wait=1;setTimeout(()=>{o._wait=0;hideBootOverlay()},750-shown);return}\n"
          "  o.classList.add('open');\n  document.body.classList.add('reveal');",
          "  o.classList.add('open');o.style.display='none';return;")
    # SMS (api/sms.php): settings in the Customers & Due menu, "Send SMS now" in the payment reminder
    d.rep("   +'<hr><button type=\"button\" data-m=\"perm\">'+ic('lock')+'Permissions</button>'",
          "   +'<hr><button type=\"button\" data-m=\"sms\">'+ic('message')+'SMS settings</button>'\n   +'<button type=\"button\" data-m=\"perm\">'+ic('lock')+'Permissions</button>'")
    d.rep("else if(k==='perm')permModal();", "else if(k==='perm')permModal();else if(k==='sms')openSmsSettings();")
    d.rep("<button type=\"button\" class=\"cd-btn out\" id=\"cdRmSms\">'+ic('message')+'SMS</button>",
          "<button type=\"button\" class=\"cd-btn pri\" id=\"cdRmGw\">'+ic('message')+'Send SMS now</button><button type=\"button\" class=\"cd-btn out\" id=\"cdRmSms\">'+ic('message')+'Phone SMS</button>")
    d.rep("  ov.querySelector('#cdRmSms').addEventListener('click',function(){",
          "  ov.querySelector('#cdRmGw').addEventListener('click',function(){var n=phoneIntl(ph.value);if(!n){toast('Enter a phone number','err');return}var bt=this;bt.disabled=true;smsSendReminder(n,c.name,tx.value,function(){logIt('SMS gateway')});setTimeout(function(){bt.disabled=false},4000)});\n"
          "  ov.querySelector('#cdRmSms').addEventListener('click',function(){")
    # reminder text starts with the shop name (it is the first thing the customer reads in the SMS)
    d.rep("   ?('প্রিয় '+name+', মোহাম্মাদিয়া লাইব্রেরি এন্ড কম্পিউটারে আপনার বকেয়া '+amt+'। অনুগ্রহ করে দ্রুত পরিশোধ করুন। ধন্যবাদ।')\n"
          "   :('Dear '+name+', your outstanding balance at Mohammadia Library & Computer is '+amt+'. Kindly pay at your earliest convenience. Thank you.');",
          "   ?('Mohammadia Library & Computer: প্রিয় '+name+', আপনার বকেয়া '+amt+'। অনুগ্রহ করে দ্রুত পরিশোধ করুন। ধন্যবাদ।')\n"
          "   :('Mohammadia Library & Computer: Dear '+name+', your outstanding balance is '+amt+'. Kindly pay at your earliest convenience. Thank you.');")
    # customers with an ADVANCE can get an SMS too (their balance), not only those with a due
    d.rep("   +'<hr><button type=\"button\" data-r=\"remind\" '+(c.net>0.009?'':'disabled')+'>'+ic('bell')+'Send reminder</button>'",
          "   +'<hr><button type=\"button\" data-r=\"remind\" '+(Math.abs(c.net)>0.009?'':'disabled')+'>'+ic('bell')+(c.net<-0.009?'Send advance SMS':'Send reminder')+'</button>'")
    d.rep("'<button type=\"button\" data-m=\"remind\" '+(net>0.009?'':'disabled')+'>'+ic('bell')+'Send payment reminder</button>'",
          "'<button type=\"button\" data-m=\"remind\" '+(Math.abs(net)>0.009?'':'disabled')+'>'+ic('bell')+(net<-0.009?'Send advance SMS':'Send payment reminder')+'</button>'")
    d.rep("var rem=$('cdRemBtn');if(rem){rem.disabled=!(net>0.009)}",
          "var rem=$('cdRemBtn');if(rem){rem.disabled=!(Math.abs(net)>0.009);var rs=rem.querySelector('span');if(rs)rs.textContent=net<-0.009?'Send Advance SMS':'Send Reminder'}")
    d.rep("function remindText(lg,name,amt){",
          "function advText(lg,name,amt){\n  return lg==='bn'\n   ?('Mohammadia Library & Computer: প্রিয় '+name+', আমাদের কাছে আপনার অগ্রিম জমা '+amt+'। ধন্যবাদ।')\n"
          "   :('Mohammadia Library & Computer: Dear '+name+', you have an advance balance of '+amt+' with us. Thank you.');\n}\nfunction remindText(lg,name,amt){")
    d.rep("  if(!(c.net>0.009)){toast('This customer has no due to remind about','err');return}\n"
          "  var last=notesFor(key).filter(function(n){return n.type==='reminder'})[0],lg=lang(),amt=M(c.net);\n"
          "  var ov=overlay(mhead('Payment reminder')\n"
          "   +'<div class=\"cd-mb\"><div class=\"cd-who\" style=\"margin-bottom:14px\">'+ava(c.name)+'<div><b data-no-i18n>'+E(c.name)+'</b><small>Outstanding <b class=\"cd-g\">'+amt+'</b>'",
          "  if(!(Math.abs(c.net)>0.009)){toast('This customer has no due or advance','err');return}\n"
          "  var adv=c.net<-0.009,mkT=adv?advText:remindText;\n"
          "  var last=notesFor(key).filter(function(n){return n.type==='reminder'})[0],lg=lang(),amt=M(Math.abs(c.net));\n"
          "  var ov=overlay(mhead(adv?'Advance balance SMS':'Payment reminder')\n"
          "   +'<div class=\"cd-mb\"><div class=\"cd-who\" style=\"margin-bottom:14px\">'+ava(c.name)+'<div><b data-no-i18n>'+E(c.name)+'</b><small>'+(adv?'Advance':'Outstanding')+' <b class=\"cd-g\">'+amt+'</b>'")
    d.rep("<textarea id=\"cdRmTx\" class=\"cd-msg\" data-no-i18n>'+E(remindText(lg,c.name,amt))+'</textarea>",
          "<textarea id=\"cdRmTx\" class=\"cd-msg\" data-no-i18n>'+E(mkT(lg,c.name,amt))+'</textarea>")
    d.rep("this.querySelectorAll('button').forEach(function(x){x.classList.toggle('on',x===b)});tx.value=remindText(lg,c.name,amt)});",
          "this.querySelectorAll('button').forEach(function(x){x.classList.toggle('on',x===b)});tx.value=mkT(lg,c.name,amt)});")
    # no Employee login any more: its button is gone from the login page
    d.rep("  roleBtnEmployee.classList.toggle('active',role==='employee');", "")
    d.rep("  roleBtnEmployee.setAttribute('aria-selected',role==='employee'?'true':'false');", "")
    extra = open(os.path.join(HERE, 'src', 'pos-hisab.html'), encoding='utf-8').read()
    extra += '\n' + open(os.path.join(HERE, 'src', 'pos-sms.html'), encoding='utf-8').read()
    d.rep_last('</body>', extra + '\n</body>')
    return d.s


def build_hisab():
    d = Doc(HISAB_SRC, 'ShopBankHisab index.html')
    d.rep(FIREBASE_TAGS, SHIM_TAG)
    d.rep('<title>Mohammadia Hisab</title>', '<title>Mohammadia</title>')
    # Not signed in (or signed in as Employee): back to the one login page. Never sign the user out from here.
    d.rep("  var role = user ? roleOfUser(user) : null;\n"
          "  if (user && !role) { try { await fbAuth.signOut(); } catch (e) {} user = null; }\n"
          "  if (user && role) { enterApp(role, false); return; }",
          "  var role = user ? roleOfUser(user) : null;\n"
          "  if (window.HISAB_EMBED && role !== 'admin') { setupNotice('Shop login only', 'The shop hisab pages are for the Shop login.'); return; }\n"
          "  if (user && role) { enterApp(role, false); return; }\n"
          "  if (!window.HISAB_EMBED) { location.replace('./'); return; }")
    # logging out of the Bank portal goes back to the login page
    d.rep("  var done = function () { location.reload(); };", "  var done = function () { location.replace('./'); };")
    # embedded in the POS: show only the asked page, without this app's own sidebar
    d.rep("  if (window.startShopApp) window.startShopApp();               // dashboard · Daily Hisab · Shopon · Modina",
          "  if (window.startShopApp) window.startShopApp();               // dashboard · Daily Hisab · Shopon · Modina\n"
          "  if (window.HISAB_EMBED && window.shopGo) window.shopGo(window.HISAB_EMBED);")
    embed = open(os.path.join(HERE, 'src', 'hisab-embed.html'), encoding='utf-8').read()
    d.rep('<script src="config.js"></script>', '<script src="config.js"></script>\n' + embed)
    return d.s


SUNNAH_SRC = os.path.join(HERE, 'src', 'sunnah-index.html')


def build_sunnah():
    """public_html/sunnah.html <- the Sunnah app (muhammadiafinance-sudo/siam index.html), Sunnah login only."""
    d = Doc(SUNNAH_SRC, 'Sunnah index.html')
    d.rep('<script src="firebase-config.js"></script>\n<script src="vendor/firebase.js"></script>',
          "<script>window.FIREBASE_CONFIG={projectId:'mysql'};window.FBM_API='/api/';</script>\n" + SHIM_TAG + '\n<script src="js/fbmod.js"></script>')
    # if the sync scripts did not load (old cache, or a URL like /sunnah/ that breaks relative paths),
    # fetch them again from the site root without cache, then start; warn only if that fails too
    d.rep("function initSync(){\n  if(!window.FIREBASE_CONFIG||!window.FB){syncState='off';return;}",
          "var syncRetry=false;\n"
          "function loadJs(u){return new Promise((ok,no)=>{const s=document.createElement('script');s.src=u;s.onload=ok;s.onerror=()=>no(u);document.head.appendChild(s);});}\n"
          "function initSync(){\n"
          "  if(!window.FB||!window.firebase){\n"
          "    if(!syncRetry){syncRetry=true;syncState='syncing';const v='?v='+Date.now();\n"
          "      (window.firebase?Promise.resolve():loadJs('/js/fbm.js'+v)).then(()=>window.FB?0:loadJs('/js/fbmod.js'+v)).then(initSync,initSync);return;}\n"
          "    const miss=!window.firebase?'js/fbm.js':'js/fbmod.js';\n"
          "    syncState='error';syncErr=miss+' did not load — data stays on this phone only';renderSync();\n"
          "    setTimeout(()=>{alert('⚠ Online Sync could not start: '+miss+' did not load.\\nPage: '+location.href+'\\nEntries you make now stay on this phone only.')},300);return;}")
    d.rep('<link rel="manifest" href="manifest.webmanifest">', '<link rel="manifest" href="sunnah.webmanifest">')
    d.rep('href="icons/favicon-32.png"', 'href="sunnah-icons/favicon-32.png"')
    d.rep('href="icons/apple-touch-icon.png"', 'href="sunnah-icons/apple-touch-icon.png"')
    # splash logo inside the page itself, so it shows even when the icon folder is missing or the path is off
    import base64
    logo = base64.b64encode(open(os.path.join(HERE, 'public_html', 'sunnah-icons', 'icon-192.png'), 'rb').read()).decode()
    d.rep('src="icons/icon-192.png"', 'src="data:image/png;base64,' + logo + '"')
    # its own login form is never shown: signing in happens on the one login page (index.html)
    d.rep('function showAuthGate(on){', "function showAuthGate(on){if(on){location.replace('./');return}")
    d.rep_first('</head>', '<style>#auth{display:none!important}</style>\n</head>')
    # ---- Lock Edit (Settings): entries made before the lock can no longer be edited or deleted ----
    # db.lockAt (ms) syncs like the rest: the latest lock wins on every device.
    d.rep("resetAt,version:4,openCash:0,pin:pin||null",
          "resetAt,version:4,openCash:0,pin:pin||null,lockAt:Math.max(a.lockAt||0,b.lockAt||0)")
    d.rep("  const t=db.txns.find(x=>x.id===id);if(!t||!editable(t))return;",
          "  const t=db.txns.find(x=>x.id===id);if(!t||!editable(t))return;\n"
          "  if(isLocked(t))return toast('🔒 Locked — entries before '+lockTxt()+' cannot be edited');")
    d.rep("  const o=editTx;if(!o||o.type!=='receive')return;",
          "  const o=editTx;if(!o||o.type!=='receive')return;\n  if(isLocked(o))return toast('🔒 Locked — this entry cannot be deleted');")
    d.rep("function saveTxn(){",
          "function saveTxn(){\n  if(editTx&&isLocked(editTx))return toast('🔒 Locked — this entry cannot be edited');")
    d.rep("    if(!confirm('Replace current data with this backup?'))return;",
          "    if(db.lockAt)return toast('🔒 Entries are locked — restoring a backup is turned off');\n"
          "    if(!confirm('Replace current data with this backup?'))return;")
    d.rep("  if(!confirm('Erase ALL accounts and transactions'",
          "  if(db.lockAt)return toast('🔒 Entries are locked — erasing is turned off');\n"
          "  if(!confirm('Erase ALL accounts and transactions'")
    d.rep('  <div class="box"><div class="st">App Lock PIN</div><div id="pinBox"></div></div>',
          '  <div class="box"><div class="st">App Lock PIN</div><div id="pinBox"></div></div>\n'
          '  <div class="box"><div class="st">Lock Edit</div>\n'
          '    <button class="btn btn-p" style="width:100%" onclick="lockEdits()">🔒 Lock all entries now</button>\n'
          '    <div id="lockInfo" style="margin-top:8px;font-size:13px;color:var(--muted,#6b7280)"></div></div>')
    d.rep("function openSettings(){closeMenu();",
          "function isLocked(t){return !!(db.lockAt&&t&&(t.created||0)<=db.lockAt)}\n"
          "function lockTxt(){return db.lockAt?new Date(db.lockAt).toLocaleString([], {day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}):''}\n"
          "function renderLockInfo(){const e=$('lockInfo');if(e)e.innerHTML=db.lockAt?'Last locked: <b>'+lockTxt()+'</b><br>Entries made before this cannot be edited or deleted.':'Not locked yet. After locking, the entries made so far cannot be edited or deleted.'}\n"
          "function lockEdits(){\n"
          "  if(!confirm('Lock all entries made until now?\\nAfter this they cannot be edited or deleted (on every device). This cannot be undone.'))return;\n"
          "  db.lockAt=Date.now();save();render();renderLockInfo();toast('🔒 Entries locked');\n"
          "}\n"
          "function openSettings(){closeMenu();renderLockInfo();")
    # ---- Restore must win over an earlier "Erase All Data" ----
    # resetAt used to be max() of both sides, so entries in a backup made before an erase were dropped
    # on every device as soon as it synced. Now the latest reset decision (resetUpd) wins: erase sets it,
    # restoring a backup sets it too (with the backup's own resetAt).
    d.rep("  const resetAt=Math.max(a.resetAt||0,b.resetAt||0);",
          "  const rs=(a.resetUpd||b.resetUpd)?((b.resetUpd||0)>(a.resetUpd||0)?b:a):null;\n"
          "  const resetAt=rs?(rs.resetAt||0):Math.max(a.resetAt||0,b.resetAt||0),resetUpd=rs?(rs.resetUpd||0):0;")
    d.rep("deleted:[...dead].sort(),resetAt,version:4", "deleted:[...dead].sort(),resetAt,resetUpd,version:4")
    d.rep("resetAt:Date.now(),setUpd:db.setUpd||0};", "resetAt:Date.now(),resetUpd:Date.now(),setUpd:db.setUpd||0};")
    d.rep("    db=Object.assign({rate:2.5,openCash:0},d);migrate();db.accounts.forEach(oneName);save();",
          "    db=Object.assign({rate:2.5,openCash:0},d);db.resetAt=d.resetAt||0;db.resetUpd=Date.now();migrate();db.accounts.forEach(oneName);save();")
    return d.s


def main():
    pos = build_pos()
    hisab = build_hisab()
    sunnah = build_sunnah()
    for name, html in (('index.html', pos), ('bank.html', hisab), ('sunnah.html', sunnah)):
        if 'gstatic.com/firebasejs' in html or 'vendor/firebase.js' in html or 'AIza' in html or 'firebaseapp.com' in html:
            sys.exit('build: Firebase SDK still loaded in ' + name)
        open(os.path.join(OUT, name), 'w', encoding='utf-8').write(html)
        print('wrote public_html/%s (%d KB)' % (name, len(html.encode('utf-8')) // 1024))


if __name__ == '__main__':
    main()
