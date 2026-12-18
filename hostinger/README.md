# Mohammadia: one app on Hostinger (PHP + MySQL)

This folder holds the shop POS (`mohammadia-app`) and the Bank / Hisab app (`ShopBankHisab`) as **one website**. It keeps all its data in your **Hostinger MySQL database** instead of Firebase.

| Login | What it opens |
|---|---|
| **Shop** | The POS app, as before. Its sidebar has a new **Hisab** section with **Hisab Dashboard** and **Daily Hisab** (the shop hisab sheet). |
| **Employee** | The POS app with staff access, as before. It has no hisab pages. |
| **Bank** | The full Bank portal, unchanged: dashboard, DBBL Daily Hisab, remittance and the bank forms. |

There is one login page (`index.html`) where you choose Shop, Employee or Bank.

## What is in `public_html/`

Upload everything in `public_html/` to your site's `public_html` folder on Hostinger.

| File | What it is |
|---|---|
| `index.html` | Login page + POS app (built from `mohammadia-app/index.html`) |
| `bank.html` | Bank portal and the shop hisab pages (built from `ShopBankHisab/index.html`) |
| `js/fbm.js` | Talks to the server instead of Firebase. Changes from other devices show within ~3 seconds. |
| `api/` | The PHP server part: `auth.php` (login), `data.php` (data), `lib.php`, `schema.sql` |
| `setup.php` | Creates the database tables and sets or resets the three passwords |
| `migrate.html` | One-time copy of your old Firebase data into MySQL |

## Deploy from GitHub

The ready-to-upload files are also in the private repository **`muhammadiafinance-sudo/mohammadia-hostinger`**, at its top level, so Hostinger's **Advanced → Git** can deploy it straight into `public_html`. After rebuilding here, copy `hostinger/public_html/` into that repository (without `api/config.php`) and push to its `main` branch. Its README has the hPanel steps.

## Put it on Hostinger by hand (one time)

1. **Create the database.** In hPanel, go to **Databases → MySQL Databases**. Create a database and a user, and note the database name, user name and password (on Hostinger they look like `u123456789_mohammadia`).
2. **Upload the files.** In hPanel, go to **Files → File Manager** and open `public_html`. Upload everything inside this repository's `hostinger/public_html/` folder, including the hidden `.htaccess` files.
3. **Fill in the config.** In `public_html/api/`, copy `config.sample.php` to **`config.php`** and fill in:
   - `DB_NAME`, `DB_USER`, `DB_PASS`: from step 1. `DB_HOST` stays `localhost`.
   - `SETUP_KEY`: a long secret of your own, at least 16 characters. Keep it private.
4. **Turn on HTTPS.** In hPanel, go to **Security → SSL** and switch SSL on for the domain. HTTPS is needed to install the app on phones.
5. **Set the passwords.** Open `https://your-domain/setup.php`, type the setup key, and choose passwords for Shop, Employee and Bank. This also creates the tables.
6. **Copy the old data.** Open `https://your-domain/migrate.html`. Type the setup key, then run the three steps with the old Firebase passwords (Shop POS, Bank, Shop Daily Hisab). Do this **before** you start real work on the new site. Delete `migrate.html` from the server afterwards.
7. Open `https://your-domain/` and log in.

Needs PHP 7.4 or newer (8.x recommended), with MySQL 5.7+ or MariaDB 10.3+. Every Hostinger web hosting plan has these.

## Passwords

- **Change a password:** log in, then go to **Settings → Change Password**. Type the current and the new password. Every other device of that login is signed out.
- **Forgot a password:** open `setup.php`, type the setup key, and set a new password for that login.
- After 8 wrong passwords, logins from that address are paused for 15 minutes.

The Shop and Employee logins still have the POS limit of **2 devices each**. Free a place under **Active Sessions** or by logging out on the old device.

## How the data is kept

All data is in one table, `docs`, with one row per document. A document is the shop's stock and cash state, one sale, one warranty phone, one hisab day, and so on. Each row has the same name the app used in Firebase, for example `mohammadia_library/main_db/sales` + `INV-1001`. Every change gets a new revision number, and each open app asks the server every few seconds what changed since its last revision. That's how a sale made on one device shows up on the others.

The server enforces the same rules as the old Firestore rules:

| Data | Shop | Employee | Bank |
|---|---|---|---|
| Stock / cash / settings, sales, warranty, sessions | ✔ (Employee can't delete sales or warranty) | ✔ | ✘ |
| Shop Daily Hisab, Shopon / Modina | ✔ | ✘ | ✘ |
| DBBL Daily Hisab, remittance, bank forms | ✘ | ✘ | ✔ |

**Backup:** use the app's own **Data Center** backup as before. You can also export the database in hPanel (**Databases → phpMyAdmin → Export**).

## Updating after the apps change

`index.html` and `bank.html` are generated, so don't edit them by hand. After changing the POS (`index.html` at the repository root) or the Hisab app, rebuild:

```bash
python3 hostinger/build.py index.html path/to/ShopBankHisab/index.html
```

Without arguments, the script uses this repository's `index.html` and `hostinger/src/shopbankhisab-index.html`, which is a copy of `ShopBankHisab/index.html`. The script changes only what it must (Firebase → MySQL, the login page, the Hisab sidebar items, the embedded hisab page) and stops with a message if one of those places is no longer found. The parts it adds are in `hostinger/src/`. Then upload the new `index.html` and `bank.html`.
