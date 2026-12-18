/* Settings for bank.html (the Bank portal and the shop's hisab pages).
   Data and logins are on this website's own MySQL database (api/), not Firebase.
   The emails are only internal names of the logins; they must match api/lib.php. */
window.HISAB_FIREBASE_CONFIG = { apiKey: 'mysql', projectId: 'hostinger' };
window.HISAB_ROLE_EMAILS = {
  "muhammadiafinance+admin@gmail.com": "admin",     // Shop login   → shop Daily Hisab (inside the POS sidebar)
  "muhammadiafinance+bank@gmail.com": "employee"    // Bank login   → full Bank portal
};
