# Chabad Mail

A Gmail-style email client for a Chabad house, built into your own WordPress + CiviCRM website at **yoursite.org/mail**.

- **One inbox** for all your Gmail addresses (rabbi@, info@, your youth address), each email labeled with the address it came to.
- **See who read it:** opens and link clicks for every person, with security scanners filtered out.
- **Click any name** for the whole person: engagement score, every email and conversation, gifts, events, family and private notes, from CiviCRM and your mail.
- **Personal emails at scale:** “Send separately” gives up to 300 people their own email with “Hi Sarah,”, each tracked on its own.
- **People:** your most engaged readers, a “Cooling off” list, and a one-click nudge to regular readers who missed your last email.
- **Send later, never on Shabbat;** snooze, follow-up reminders, templates, signatures per address, undo send.
- **Everything lands in CiviCRM** as an activity on the person’s record.
- **Phone app** you can install, with private notifications for opens, clicks and new mail.
- **SMTP2GO or Amazon SES** for outgoing mail, chosen in Settings, with delivered/bounced status from either.
- **Send from ChatGPT** (optional): ask ChatGPT to write and send a tracked email; it asks you before every send.
- Runs on **your own server**. Your mail and contacts never go anywhere else.

## Install

Read **[SETUP.md](SETUP.md)**. If you use Claude, tell it: *“Install Chabad Mail on my site using SETUP.md.”*

You need WordPress with CiviCRM on the same site, Google Workspace for your Gmail addresses, and (optional) SMTP2GO or Amazon SES.

## What’s in this package

| Path | What it is |
|---|---|
| `cb-mail/` | The WordPress plugin. Copy to `wp-content/plugins/cb-mail`. |
| `SETUP.md` | Step-by-step setup, written for Claude or a web person. |
| `extras/civicrm-smtp2go-login-fix.php` | Optional mu-plugin: fixes CiviCRM’s occasional SMTP2GO login failure. |
| `extras/chabad-mail-lean.php` | Optional mu-plugin: makes Chabad Mail faster by loading fewer plugins on its own requests (edit its list first). |

Made by [ChabadBuffalo.com](https://www.chabadbuffalo.com/chabad-mail/).
