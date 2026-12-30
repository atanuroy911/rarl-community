# Robotics & Automation Research Lab (RARL) Platform

Plain PHP + MySQL community platform for the Robotics & Automation Research Lab (RARL):
member registration (individuals and labs), a built-in community feed, a learning
resource hub, newsletters, event management, and verifiable PDF certificates with
QR-code validation. No build step — Tailwind is loaded from a CDN at runtime.

📖 **[Full project documentation](docs/index.html)** — architecture, deployment
pipeline, first-run database setup, and admin security.

## Stack

- PHP 8.1+, MySQL 5.7+/MariaDB 10.3+, Apache
- No framework, no Composer — bundled libraries only (`fpdf`, `phpqrcode`, `Parsedown`)
- Hosted on cPanel shared hosting (Namecheap), deployed as `community.rarl-lab.com`

## Local setup

1. Copy `.env.sample` to `.env` and fill in local DB credentials.
2. Point PHP at this directory (XAMPP, or `php -S localhost:8000`) with a local MySQL server.
3. Log into `/admin/` — if the database is empty, you'll land on a first-run setup screen
   that creates all tables and seeds defaults with one click.

## Page styles

Tailwind, with the settings in `styles.php`. Every deploy runs `tools/build-css.sh`, which writes
`assets/css/site.css` and `admin.css` (not in git). Without those files pages use Tailwind's
in-browser build, so a development copy needs no build step. Write class names out in full in
the code; names put together from pieces need an entry in `safelist`.

## Duplicate warnings

`libs/DuplicateCheck.php` compares a new event, announcement, team update, talk, video or
resource with what is already on the site (title, link, message, or the PDF itself). Admin
forms opt in with `data-dup="<kind>"`; the warning never blocks. Member papers waiting for
approval show the same warning in Admin → Research.

## Sharing talks on the blog

Admin → Talks & slides → Connect the blog. Uses the WordPress REST API with an application
password (Wordfence must allow those), stored encrypted in `settings`. New public talks are then posted with
the viewer embedded. See `libs/BlogShare.php`.

## Admin inbox
Admin → Inbox reads and answers the lab's mailboxes over IMAP and SMTP, in plain PHP (no PHP `imap`
extension, no other software). Mail stays on the mail server; only the connection details are stored,
with the password encrypted. The key's second half is `.rarl-key.php`, made on the server on first use
and never committed: if it is lost, enter the mailbox passwords again. Connected mailboxes can also be
chosen as the sender in Send email and Newsletter. See `libs/Mailboxes.php`, `libs/ImapClient.php`,
`libs/MailMessage.php`. `php tests/mail.php` checks it; set `MAIL_TEST_IMAP=host:port` to include a
test IMAP server with the account `info@rarl.test` / `pw1` (its folders are emptied).

## Talks & slides (view-only)

`assets/slide-info.js` reads the title, speaker and affiliation from the title page (the first of pages 1 to 3
with real text) and that page becomes the thumbnail unless another is picked. The PDF's own title property is
ignored: decks made from a template keep an old one. Add new layouts to `tests/slide-info.mjs`.

Admin → Talks & slides turns PDFs into page pictures in the browser and uploads only
those. Pages are kept in `uploads/slides/` (closed to the web) and served by `slide.php`
against signed, expiring links. `talk.php?s=…` is the public page; `embed.php?s=…` is the
same viewer for an iframe on rarl-lab.com. Details in `libs/SlideDecks.php`.

## Deployment

Every push to `main` deploys automatically to cPanel via GitHub Actions
(`.github/workflows/deploy.yml`) — see [DEPLOY.md](DEPLOY.md) for the full guide
(database setup, required secrets, SSL, mail deliverability) and
[docs/index.html](docs/index.html) for how the deploy pipeline itself works.
