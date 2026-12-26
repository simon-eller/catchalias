# Catchalias

**Email aliases like addy.io – on ordinary PHP web hosting with Plesk, without a server of your own. Works with Bitwarden/Vaultwarden and the official addy.io apps.**

Catchalias manages a catch-all mailbox: every mail to `anything@mail.example.com` lands there, Catchalias fetches it via IMAP, checks it and forwards it to your real address – or blocks, discards or refuses it. Replies go back out through the alias, so your real address stays hidden. Bitwarden/Vaultwarden can create aliases directly (through the addy.io-compatible API).

No Composer, no PHP IMAP extension, no root access required.

---

## Features

| Area | What Catchalias does |
|---|---|
| **Aliases** | Overview with search, filters (status, label, domain, origin), sorting and bulk actions; random characters, random words, UUID or a custom name; description, sender name |
| **Catch-all** | Unknown addresses are created as aliases automatically when the first mail arrives (optionally only if they match a regular expression) |
| **Deactivate / delete** | Inactive → discard silently *or* send a non-delivery report; deleted → non-delivery report ("550 5.1.1 User unknown"); can be restored; "remove permanently" |
| **Bitwarden / Vaultwarden** | addy.io-compatible API (`/api/v1/aliases`) with its own tokens; aliases created via Bitwarden get a label automatically |
| **addy.io apps** | The official addy.io apps for Android and iOS and the addy.io browser extension work as with a self-hosted addy.io instance: log in with user name + password (+ 2FA) or a token; manage aliases, recipients, labels, blocklist and failed deliveries; pin aliases |
| **Tracking pixels** | Removes images from known tracker hosts as well as tiny (≤ 2×2 px) or hidden images; normal images stay; noted in the banner |
| **Labels** | Coloured labels, filtering, bulk assignment |
| **Recipients** | Several real mailboxes, default recipient, per-alias recipients; pause a recipient or forbid replying/sending from it |
| **Blocklist** | Block sender addresses or whole domains (including subdomains), with hit counter; straight from the mailbox view or the log |
| **Replying & sending** | Replies to forwarded mail go out with the alias as the sender; new mail via `alias+recipient=domain.tld@…` |
| **Privacy** | Hide To/Cc (no leak through "reply all"), strip read receipt requests, route `mailto:` unsubscribe links through the alias, remove headers such as IP, Autocrypt and Message-ID when replying |
| **Security** | Login with password + optional TOTP (2FA), CSRF protection, login throttling, warning banner for forged senders (SPF/DMARC) |
| **Mailbox** | Folder view of the catch-all mailbox, diagnostics per mail, "Reprocess", archive with automatic clean-up |
| **Log & statistics** | Forwarded / blocked / replies / trackers per alias, contacts per alias, 14-day chart, delivery failures (DSN) |
| **Languages** | English (default) and German |

---

## How it works

```
Sender ──► your host's mail server ──(catch-all)──► mailbox catchall@mail.example.com
                                                          │  IMAP (cron job every few minutes)
                                                          ▼
                                                   Catchalias (PHP)
                                 ┌────────────────────────┼─────────────────────────┐
                          forward (SMTP)          block / discard           bounce to sender
                                 │
                                 ▼
                       your real address ──reply to alias+token@…──► (back into the catch-all) ──► Catchalias ──► sender
```

A forwarded mail reaches you as:

```
From: Shop Miller (news at shop.example) <shop+k3x9q2mv7p0a4bzc1d8e@mail.example.com>
To:   shop@mail.example.com
```

When you reply, the mail goes to this secret address and back into the catch-all mailbox; Catchalias recognises you as a registered recipient and sends it to the shop from `shop@mail.example.com`.

---

## Requirements

- Web hosting with **Plesk** (other control panels work the same way, the menu names differ) and **PHP 8.1 or newer** (8.2+ recommended; extensions `openssl`, `mbstring`, `pdo_mysql` or `pdo_sqlite` – usually enabled by default)
- a **MySQL/MariaDB database** (SQLite works too, MySQL is more robust on shared hosting)
- **scheduled tasks (cron jobs)**
- a domain or subdomain whose email is handled by your hosting

---

## Setup on Plesk – step by step

The menu names below are those of current Plesk versions; your hosting provider may have renamed or hidden some of them.

### 1. Add a domain for the aliases (e.g. `mail.example.com`)

Plesk **cannot** create mailboxes on ordinary subdomains. In Plesk, go to **Websites & Domains → Add Domain** (not "Add Subdomain") and add the subdomain as a domain of its own. On many hosting plans this uses one of your domain slots.

> You can also use your main domain – but then *every* mistyped address on your main domain ends up as an alias in Catchalias. A separate (sub)domain just for aliases is cleaner.

**DNS** – if your DNS is managed by Plesk, the records are usually created automatically. If your DNS is managed elsewhere (e.g. at your registrar), add them yourself:

| Host | Type | Value |
|---|---|---|
| `mail` | MX (priority 10) | the same mail server as in the MX record of your main domain |
| `mail` | TXT | the same SPF record as your main domain, e.g. `v=spf1 mx a include:… ~all` |

Note: if a **CNAME** already exists for `mail`, it cannot have an MX record – choose another name, e.g. `alias.example.com`.

**DKIM:** under **Mail → Mail Settings** enable "Use DKIM spam protection system to sign outgoing email messages" for the new domain (if offered) and publish the DNS record shown. This noticeably improves the deliverability of forwarded mail.

### 2. Create the catch-all mailbox

1. **Mail → Create Email Address**: `catchall@mail.example.com` with a strong password. Give the mailbox enough storage.
2. **Mail → Mail Settings** → select `mail.example.com` → **Mail to nonexistent users** → **Forward to address** → `catchall@mail.example.com`.
3. Note the **mail server name** for IMAP/SMTP. Plesk shows it under the mailbox's **"How to Set Up Mail Client"** or similar; often it is `mail.example.com` or the host name of the Plesk server.

### 3. Create the database

**Databases → Add Database** (MySQL/MariaDB). Note:

- the **database name** (some hosts add a prefix, e.g. `k123456_catchalias`),
- the **database user** and its password,
- the **database server** – Plesk shows it under **Databases → Connection Info**. On many hosting platforms the database runs on a separate server; then the host is a name or IP address, **not `localhost`**.

The DSN in `config/config.php` then looks like this:

```php
'dsn' => 'mysql:host=DB-HOST-OR-IP;port=3306;dbname=k123456_catchalias;charset=utf8mb4',
```

Catchalias creates its tables itself on first use.

### 4. Upload the files

1. Upload the whole `catchalias/` folder via FTP/SFTP or the Plesk **File Manager**, e.g. to `/catchalias` (next to `httpdocs`).
2. Plesk → the domain the web interface should run on (e.g. `mail.example.com` or `alias.example.com`) → **Hosting Settings → Document root**: set it to `catchalias/public`.
   *If that is not possible, you can put everything into `httpdocs` – the bundled `.htaccess` then blocks the internal folders.*
3. **SSL/TLS Certificates → Let's Encrypt**: issue a certificate for this domain and enable **permanent SEO-safe 301 redirect from HTTP to HTTPS** in the Hosting Settings. **Bitwarden requires HTTPS.**
4. In the domain's **PHP Settings**:
   - select PHP 8.2 or newer,
   - set **open_basedir** to `{WEBSPACEROOT}{/}{:}{TMP}{/}`. If it says `{DOCROOT}…`, PHP may only access `public/` – but Catchalias also needs `src/`, `config/`, `lang/` and `data/`, and you get a 500 error. (If you cannot change it, set the document root to the project folder *without* `/public` instead; the bundled `.htaccess` then protects the internal folders.)
5. The `data/` folder must be writable by PHP (it normally is on Plesk).

### 5. Configuration

Copy `config/config.example.php` to `config/config.php` and fill it in:

- `app.base_url` – e.g. `https://mail.example.com`
- `app.secret`, `app.setup_token`, `app.cron_token` – long random values (e.g. from a password generator, 40+ characters)
- `app.locale` – `en` (default) or `de`
- `db` – credentials from step 3
- `domains` – `['mail.example.com']`
- `imap` / `smtp` – server from step 2, user = the full address `catchall@mail.example.com`
- `mail.catchall_address` – the same address
- `mail.mx_hostname_suffix` – the ending of your inbound mail server's host name (see the comment in the file; you can check it later in the message diagnostics)

### 6. Initial setup

Open `https://mail.example.com/setup`, enter the `setup_token`, choose a user name and password and enter **your real email address** as the recipient.

Then check IMAP under **Mailbox → Test the connection** and (with a test address) SMTP.

### 7. Cron job

Plesk → **Websites & Domains → Scheduled Tasks → Add Task**:

- **Option A (recommended):** type "Run a PHP script", script path `/catchalias/bin/catchalias.php`, argument `process`, same PHP version as above.
- **Option B:** type "Fetch a URL", URL `https://mail.example.com/cron?token=YOUR_CRON_TOKEN`.

Interval: as short as your host allows (e.g. every 2–5 minutes). That is the maximum delay until a mail is forwarded.

### 8. Bitwarden / Vaultwarden

1. Catchalias → **Settings → API tokens** → create a token and copy it.
2. In the Bitwarden app, browser extension or desktop app: **Generator → Username → "Forwarded email alias" → service "Addy.io"**
   - Email domain: `mail.example.com`
   - API access token: the token
   - Self-host server URL: `https://mail.example.com`
3. Generate → the new alias appears in Catchalias immediately (description "Website: …", label "Bitwarden").

Vaultwarden itself needs nothing for this – the generator runs in the Bitwarden apps. The **web vault** has no field for a self-hosted server URL; there, use the type **"Catch-all email"** with the same domain. Thanks to catch-all, this works too: the address is created as an alias automatically when the first mail arrives.

### 9. addy.io apps (optional)

Catchalias speaks the same API as a self-hosted addy.io instance, so the official apps can manage it:

- **Android:** "addy.io" on Google Play or F-Droid
- **iOS / iPadOS:** "addy.io" in the App Store
- **Browser:** the addy.io browser extension for Firefox and Chrome

Setup:

1. In the app, choose to use your **own (self-hosted) instance** and enter the address of Catchalias, e.g. `https://mail.example.com` (without a trailing slash).
2. Log in with your **Catchalias user name and password** – with two-factor login on, the app then asks for the code from your authenticator app. Alternatively paste an **API token** (Catchalias → Settings → API tokens; the app's "get API key" link leads there too).
3. Each login creates a token named after the device (e.g. "addy.io for Android"). It is listed under **Settings → API tokens**; revoke it there to log the device out. If you chose an expiry in the app, the token stops working after that.

What works in the apps: aliases (list, search, filters, sorting, create, edit description and sender name, activate/deactivate, delete/restore/forget, pin, bulk actions, recipients and labels per alias), recipients (add, delete, description, pause, allow/forbid replying), labels, blocklist, domains (catch-all on/off, auto-create regex, description) and failed deliveries (from the log).

What Catchalias does not have, so the apps show it empty or answer with a short message: additional usernames, rules, GPG/OpenPGP encryption, adding domains (they come from `config/config.php`), bandwidth statistics, subscriptions and account notifications.

A few things map onto Catchalias' simpler model:

- **Catch-all** is one setting for all domains. Switching it for one domain in the app switches it for all of them (normally you have one alias domain anyway). The same goes for the auto-create regex.
- **Default recipient** is one for all domains; change it on the Recipients page of the web interface.
- **Aliases created in the apps** get the origin "addy.io app" and no Bitwarden label.

---

## Language

The interface, the banner in forwarded mails and new log entries are in **English** by default. To use German:

- per installation: **Settings → General → Language**, or
- as the default in `config/config.php`: `'locale' => 'de'`.

The setting under **Settings** takes precedence. Translations live in `lang/` (`lang/de.php`); missing strings fall back to English. `php tests/i18n_keys.php --missing=de` lists any untranslated strings – a new language is just another file in `lang/` plus an entry in `I18n::LANGUAGES`.

---

## Usage

- **Deactivate** – the alias no longer accepts mail. Depending on the setting, mail is discarded silently (like addy.io) or answered with a non-delivery report.
- **Delete** – like an "unknown address": the sender receives a non-delivery report. You can restore it at any time; catch-all does not re-create deleted addresses.
- **Remove permanently** – removes the alias, its contacts and statistics. If mail arrives afterwards, catch-all creates it anew.
- **Reply** – simply press "Reply" in your mail client. Only possible from registered **recipient addresses**.
- **New mail via an alias** – write to `alias+recipient=domain.tld@mail.example.com` (the alias page has a generator for this).
- **Mailbox** – shows the inbox and the archive folders (`Catchalias/Forwarded`, `Blocked`, `Replies`, `Bounces`, `Spam`, `Errors`, `Other`). "Reprocess" moves a mail back to the inbox.

### Non-delivery reports (bounces) – what is technically possible

A real mail server refuses an unknown address during the SMTP session ("550 5.1.1"). On shared hosting, however, the mail has already been accepted by your host's mail server before Catchalias sees it. Catchalias therefore sends a **non-delivery report in Postfix format** afterwards, with an empty sender (`<>`) – the way senders know it, and newsletter systems unsubscribe the address in response.

Because spam almost always has forged senders, such reports would otherwise hit innocent third parties ("backscatter") and get your domain onto blocklists. By default, a bounce is therefore sent **only to senders that pass the SPF check** (Catchalias checks SPF itself based on the Received header), at most once per hour per sender and alias, and at most N per hour in total.

---

## Limits and differences from addy.io

| addy.io | Catchalias |
|---|---|
| Forwarding within seconds | Delay = cron interval (usually 2–5 minutes) |
| Refusal during SMTP reception | Non-delivery report afterwards (see above) |
| DKIM and DMARC checks of incoming mail | Own SPF check; DMARC/DKIM only if your mail server adds an `Authentication-Results` header (`mail.trusted_authserv_id`) |
| GPG/OpenPGP encryption of forwarded mail | Not included (shared hosting usually lacks `gnupg`) |
| Rules (condition → action), webhooks | Not included (the blocklist covers the most common case) |
| Multiple users, shared alias domains, username subdomains | One user, any number of own domains |
| Verification of new recipients by email | You add recipients yourself as the admin |
| Own apps / browser extension | The same apps and extension work with Catchalias (see step 9); usernames, rules and encryption are missing there too |
| Download failed deliveries | Kept as the original mail in the `Catchalias/Bounces` or `Errors` folder |

Further notes:
- **Sending limits:** every forward is an outgoing mail through your hosting mailbox. Many hosts limit the number of outgoing mails per hour or day – keep an eye on it if you receive a lot of mail.
- **Storage:** the catch-all mailbox also receives spam to made-up addresses. Catchalias cleans up the archive folders after the configured period (default 30 days).
- **Spam filter:** Catchalias uses the spam flag of your host's spam filter (`X-Spam-Flag`, e.g. SpamAssassin in Plesk). Under Settings you choose: forward, mark with "[SPAM]" or hold back.
- **Upgrading from an earlier version:** the database is updated automatically on the first page load or cron run. Since 1.1 the archive folders have English names (`Catchalias/Forwarded` etc.). Old folders with German names are no longer used and can be deleted in your mail client once they are empty.

---

## Troubleshooting

**First step for any problem:** open the page itself – Catchalias shows setup errors (configuration, database, open_basedir) as text with a hint on how to fix them. The full message is in `data/error.log`.

- **"500 Internal Server Error" with no text and no log entry** → Plesk often replaces error pages with its own. Catchalias therefore shows setup errors with HTTP 200 as text; if you still get an empty 500 page, the PHP version is usually too old (Catchalias needs 8.1+) or the `.htaccess` is not accepted – check the PHP version and open_basedir in the domain's PHP Settings.
- **Database "Access denied" (error 1045)** → user name or password is wrong (this then also affects phpMyAdmin). Reset the password under **Databases → User Management** and enter it exactly the same way in `config/config.php`. The database itself is not damaged.
- **Database not reachable (errors 2002/2003)** → the host in `db.dsn` is wrong. Use the database server shown under **Databases → Connection Info** instead of `localhost`.
- **Mail ends up under "Other" instead of with the alias** → open the mail in the Mailbox view and look at "Diagnostics". Catchalias looks for the target address in `X-Original-To`, `Delivered-To`, `Received … for <…>` and finally in `To`/`Cc`.
- **No bounce despite the setting** → the log states the reason (e.g. "sender not verified (SPF: none)"). If the diagnostics show "not determinable" for "Delivering server", `mail.mx_hostname_suffix` does not match the host name in the `Received` lines.
- **Bitwarden reports an error** → HTTPS enabled? Token correct? `https://…/api/v1/aliases` without a token must return `{"message":"Unauthenticated."}`. If the server swallows the `Authorization` header, the bundled `.htaccess` helps.
- **addy.io app says the instance is too old / unsupported** → the apps compare the version from `/api/v1/app-version` with their minimum. Catchalias reports the addy.io version it was checked against (1.7.5). If a future app asks for more, you can tap "ignore" in the app or set `'addy_api_version' => '…'` in the `app` section of `config/config.php` – newer app features that Catchalias does not know may then not work.
- **addy.io app: "invalid API key" or login fails** → enter the instance address exactly like `app.base_url` (with `https://`, without trailing slash). Too many wrong passwords lock the login for 15 minutes.
- **Forwarded mail lands in spam** → check the SPF record for the alias domain and DKIM (step 1).
- **Internal errors** → `data/error.log` and the log in the web interface.
- **Lost your 2FA device** → via SSH: `php bin/catchalias.php user:reset-2fa USERNAME`.

Command line (if SSH is available):

```
php bin/catchalias.php process -v            # process the mailbox now, with output
php bin/catchalias.php test --to=me@x.com    # test IMAP + SMTP
php bin/catchalias.php dry-run mail.eml      # run a mail through without sending
php bin/catchalias.php token:create Name     # create an API token
```

---

## Development & tests

```
php tests/run.php
```

The tests cover the MIME parser, headers, addresses, tracker detection, banner, SPF, bounces, TOTP and the translations, and run the complete flow against a fake IMAP/SMTP server (Python 3) – forwarding, blocklist, bounce, reply, sending, forged reply – as well as the Bitwarden API and the requests of the addy.io apps.

The API responses are checked against `tests/addy_app_models.json`: the fields and types of the data models of the addy.io iOS app (its decoder is the strictest of the clients). The schema was derived from the app sources (addy.io for Android 6.6.4, iOS app and browser extension 3.2.2, December 2026); regenerate it if a new app version changes its models.

Try it locally: `CATCHALIAS_CONFIG=/path/config.php php -S 127.0.0.1:8080 -t public public/index.php`

---

## License

MIT – use, modify and share freely, without warranty.
