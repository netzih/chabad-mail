# Setting up Chabad Mail

This guide is written for **Claude** (or a web person) to follow on the Chabad house's own server. The shliach only needs to do the Google steps in a browser (step 4) and say yes when asked. Everything else Claude can do.

> **Claude:** work through the steps in order. Before each step that changes the live site, say in one line what you are about to do. Take a backup first (step 1). Never put passwords or keys in files, chat messages or memory; they go only into Settings → Chabad Mail. Report what passed and what didn't at the end.

---

## What it needs

| Needed | Check |
|---|---|
| WordPress with **CiviCRM installed in the same WordPress site** (CiviCRM 5.60 or newer, or 6.x) | `wp plugin list` shows `civicrm` active. Chabad Mail does not work with CiviCRM on Drupal or standalone. |
| PHP 8.0+ with `openssl` and `curl` | `php -v`, `php -m` |
| Pretty permalinks (anything but "Plain") | `wp option get permalink_structure` is not empty |
| HTTPS | the site loads on `https://` |
| Google Workspace for the Gmail addresses (rabbi@, info@ …) | the addresses are on the Chabad house's own domain |
| *Optional:* **SMTP2GO** or **Amazon SES** for CiviCRM's outgoing mail | for addresses that are not Gmail, and for delivered/bounced status |

Shell access with WP-CLI makes this easy. Without it, the plugin can be uploaded as a zip in wp-admin → Plugins → Add New → Upload.

---

## 1. Back up

```bash
cd /path/to/wordpress            # the folder with wp-config.php
wp db export ~/backup-before-chabad-mail-$(date +%F).sql
```

## 2. Install the plugin

The plugin folder is `cb-mail/` in this package.

```bash
cp -r cb-mail /path/to/wordpress/wp-content/plugins/cb-mail
wp plugin activate cb-mail
```

Activating it creates Chabad Mail's database tables, a private files folder (outside the web root when the host allows it, else `wp-content/cb-mail-files` with access blocked), and a 5-minute timer.

Then open **wp-admin → Settings → Chabad Mail**. The checklist at the top shows what is still missing.

## 3. Make sure WordPress's timer runs

Scheduled emails, snooze, follow-up reminders and phone notifications run every 5 minutes on WP-Cron. On a quiet site WP-Cron only runs when someone visits, so add a real cron job:

```bash
# crontab -e   (as the site's user)
*/5 * * * * cd /path/to/wordpress && wp cron event run --due-now >/dev/null 2>&1
```

On Plesk or cPanel, add the same command as a scheduled task.

## 4. Make the Google sign-in key (about 10 minutes, in a browser)

This lets Chabad Mail open the Gmail inboxes. Do it **signed in as a Google Workspace admin of the Chabad house's domain**.

1. Go to **console.cloud.google.com** → top bar → **New project** → name it `Chabad Mail` → Create.
2. **APIs & Services → Library** → search **Gmail API** → **Enable**.
3. **APIs & Services → OAuth consent screen** (also called "Google Auth Platform" → Branding):
   - App name: `Chabad Mail`, support email: your address.
   - **Audience / User type: Internal.** Internal means only your own Workspace accounts can use it, and Google does not need to review it.
   - Data access / Scopes: add `https://www.googleapis.com/auth/gmail.modify`.
4. **APIs & Services → Credentials → Create credentials → OAuth client ID**:
   - Application type: **Web application**, name `Chabad Mail`.
   - **Authorized redirect URIs → Add URI:** paste the **Return address** shown in Settings → Chabad Mail. It looks like `https://yoursite.org/wp-admin/admin.php?page=cbm-google`.
   - Create. Copy the **Client ID** and **Client secret**.
5. In **Settings → Chabad Mail**, paste the Client ID and Client secret → **Save**.

If an address is on a *different* Workspace domain (for example a youth website on its own domain), it can still be connected as long as it is in the same Google Workspace organization. Otherwise make the consent screen **External** and add those addresses as test users.

## 5. Connect the Gmail accounts

Open **yoursite.org/mail** → **Accounts** → **Connect Gmail**, once for each address (rabbi@, info@, the youth address …). Each time, sign in to Google *as that address* and allow access.

## 6. From addresses and outgoing mail

- Chabad Mail sends from **Gmail** for every connected address, so those emails appear in that account's Sent folder.
- The **From** list shows every connected Gmail address, plus CiviCRM's From addresses: **CiviCRM → Administer → Communications → Site Email Addresses** (in CiviCRM 5.x: "FROM Email Addresses"). Add each address there with the name people should see, for example `"Rabbi Levi Cohen" <rabbi@yourchabadhouse.org>`; otherwise the bare address is shown as the sender name.
- Addresses that are **not** connected to Gmail go out through CiviCRM's outgoing mail (**Administer → System Settings → Outbound Email**).
- **Choose SMTP2GO or Amazon SES** in **Settings → Chabad Mail → Outgoing mail**: pick one, enter its SMTP username and password, Save. Chabad Mail fills in CiviCRM's Outbound Email for you (server, port, encrypted password). Or pick *Keep CiviCRM's own setting* to leave CiviCRM as it is.
  - **SMTP2GO:** SMTP2GO → Sending → SMTP Users. Server `mail.smtp2go.com`, port 2525.
  - **Amazon SES:** the sending domain must be a **verified identity** in SES and the account must be **out of the sandbox** (SES → Account dashboard → Request production access). SES → **SMTP settings → Create SMTP credentials** gives the SMTP username and password (not your AWS access keys). Enter your region (e.g. `us-east-1`); server `email-smtp.<region>.amazonaws.com`, port 587.
  - Then send yourself a test from Chabad Mail (Compose → **Send test**).

## 7. Signing in at yoursite.org/mail

- **WordPress admins sign in with their normal WordPress username (or email) and password.** You don't need anything else.
- *Optional:* for staff without a WordPress account, set a **team username and password** in Settings → Chabad Mail (at least 10 characters). Changing it signs everyone out.
- Five wrong tries from one place pause sign-in for 15 minutes.

## 8. Caching and security plugins (important)

These addresses must **never be cached** and must not be blocked:

- `/mail` (and everything under it)
- `/m/` (open and click tracking, unsubscribe, prefill: `/m/o/`, `/m/c/`, `/m/u/`, `/m/p/`, `/m/n/`, `/m/h/`)
- `/wp-json/cbmail/`
- the app's own address, if you use one (all of it)

Chabad Mail already sends `no-store` headers, so most caches respect it. If the site uses a page cache plugin (WP Rocket, LiteSpeed, W3TC …) or Cloudflare cache rules, add these as exclusions. If Cloudflare's bot protection is strict, allow `/m/` (email apps fetch it).

## 9. Test

1. Open yoursite.org/mail. The Inbox shows mail from the connected accounts.
2. **Compose** → To: your own personal email → write something → **Send test**. A copy arrives marked [Test].
3. Send a real email to yourself and open it on your phone. Within a minute **Activity** shows the open. Opens from your own computer while signed in to Chabad Mail are deliberately not counted.
4. Click a link in that email. Activity shows the click.
5. Click your own name anywhere. The person popup opens with your CiviCRM record.

## 10. Optional extras

- **Delivered / bounced status:** shown in Settings → Chabad Mail → *Delivered and bounced status*. Hard bounces are then put on hold in CiviCRM and spam complaints opted out.
  - **SMTP2GO:** SMTP2GO → Settings → Webhooks → add the webhook address shown there (JSON; events delivered, bounce, spam, reject, unsubscribe).
  - **Amazon SES:** AWS → **SNS → Topics → Create topic** (Standard, `chabad-mail`) → **Create subscription**, protocol **HTTPS**, endpoint = the Amazon SES address shown in Settings (Chabad Mail confirms the subscription by itself and checks Amazon's signature on every message). Then **SES → Identities →** your domain → **Notifications → Edit**: that topic for **Bounce, Complaint and Delivery**, and tick **Include original email headers**. Settings shows the connected topic and the last event.
- **SMTP2GO login errors** (`SCRAM Server verification … not successful` in CiviCRM's log): copy `extras/civicrm-smtp2go-login-fix.php` into `wp-content/mu-plugins/`.
- **Speed:** `extras/chabad-mail-lean.php` makes WordPress load only the plugins Chabad Mail needs for its own requests. Copy it into `wp-content/mu-plugins/` and **edit the `$keep` list** to the plugins this site really uses (Chabad Mail, CiviCRM, the site's mail plugin, its security plugin). Leave it out if unsure.
- **Hebrew birthdays and yahrzeits** in *This week* appear when CiviCRM has the custom fields `Hebrew_Birth_Dates.Next_Hebrew_Birthday` / `Yahrzeit_Dates.Next_Hebrew_Yahrzeit` (as made by the common Jewish CiviCRM extensions). Without them, birthdays from the normal birth date still work.
- **Website forms fill themselves in:** when someone clicks a link in a Chabad Mail email to this site, Gravity Forms fields (name, email, phone, address) fill in automatically. Nothing to set up.
- **Own address for the app** (like `mail.yoursite.org` instead of `yoursite.org/mail`):
  1. In the hosting panel, add the subdomain with its **document root set to the same folder as the WordPress site** (Plesk: Websites & Domains → Add Subdomain; cPanel: Domains → Create A New Domain). Settings → Chabad Mail shows the folder.
     If the host insists on a separate folder for the subdomain, put two files in that folder instead:
     `index.php` → `<?php define( 'WP_USE_THEMES', true ); require '/full/path/to/wordpress/wp-blog-header.php';`
     `.htaccess` (Apache/LiteSpeed) → `RewriteEngine On` / `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` / `RewriteRule ^index\.php$ - [L]` / `RewriteRule . /index.php [L]` (on nginx: `try_files $uri /index.php?$args;`).
  2. Turn on **HTTPS** for it (Let's Encrypt). If DNS is at Cloudflare or the registrar, add a record for `mail` the same as the website's. With Cloudflare, don't cache anything on that address.
  3. **Settings → Chabad Mail → Own address**: type it, press **Check**, then **Use this address**. From then on `yoursite.org/mail` and wp-admin → Mail send everyone there, still signed in; tracking links in new emails use it; older links keep working. Anyone who installed the phone app reinstalls it from the new address.
  - **Switch back** at any time with the button in the same place (or `wp option update cbm_app_live 0`). Nothing else is needed on the main site: only Chabad Mail answers on the own address, every other path there goes to the website.
- **Location of opens and clicks:** on by default. Chabad Mail downloads two free databases from DB-IP (city, about 125 MB, and internet provider, about 10 MB) into the private files folder within minutes of installing, and refreshes them monthly. If the site also runs the Chabad Stats plugin, its provider table is used instead. Switch it off in **Settings → Chabad Mail → Location of opens and clicks** (the files are then deleted). Sites behind Cloudflare can turn on *Add visitor location headers* (Rules → Managed Transforms) for city data straight from Cloudflare.
- **Phone app:** on Android, open yoursite.org/mail (or the own address) in Chrome → ⋮ → **Install app** (or ☰ → **Install app** inside Chabad Mail). If Chrome only shows **Add to home screen**, tap it and pick **Install**, not "Create shortcut" — a shortcut just opens a browser tab. On iPhone, Safari → Share → **Add to Home Screen**. Notifications: in the app, ☰ → Notifications.
- **Send from ChatGPT:** in **Settings → Chabad Mail → ChatGPT** click **Make my ChatGPT address** and copy it (shown once). On chatgpt.com: **Plugins** (chatgpt.com/plugins) → **+** → **Add custom MCP server** → Name `Chabad Mail`, Server URL = that address, Authentication **No authentication** (the secret is in the address) → **Create as a plugin** → install it. Then in any chat type `@`, pick Chabad Mail and ask (“email the volunteers a reminder about Sunday”). ChatGPT finds people in CiviCRM, shows the email and asks before every send; emails are tracked and saved to CiviCRM like any other. ChatGPT reaches the site at `/m/a/…` with the user agent `openai-mcp`: if a firewall or Cloudflare’s “Block AI bots” setting blocks it, allow that path. **Make a new address** turns the old one off; **Turn off** disconnects it.

## Updating

Replace the `wp-content/plugins/cb-mail` folder with the new one (settings, connected accounts and history are kept in the database). Then deactivate and activate the plugin once, so any new tables are added.

## Removing

Deactivate and delete the plugin in wp-admin. Its tables (`*_cbm_*`), options (`cbm_*`) and the `cb-mail-files` folder stay unless you remove them. CiviCRM activities it recorded stay in CiviCRM.

## Privacy

Everything stays on the Chabad house's own server. Gmail keys are encrypted. The location of an open or click is looked up on the server itself, from downloaded databases; readers' addresses are never sent anywhere. Phone notifications pass through the browser's push service **empty**; the phone fetches the text from the site itself. Opens and clicks are recorded per person for the Chabad house's own use. If you connect ChatGPT, what you ask it to look up or send (names, addresses, the email itself, open and click results) goes to ChatGPT; nothing is shared until you connect it.
