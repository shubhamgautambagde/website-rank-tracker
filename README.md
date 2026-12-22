<div align="center">

# 📈 Website Rank Tracker

**Know where you rank — and how it moves.**

Track search positions per keyword, device, location, and language, with rank
history, a visibility score, competitor comparison, and movement alerts.

[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Live Demo](https://img.shields.io/badge/Live-Demo-6d28d9)](https://shubhamgautambagde.github.io/website-rank-tracker/demo/)

### 🚀 [Live Demo](https://shubhamgautambagde.github.io/website-rank-tracker/demo/)

Try the working browser demo — add keywords, record positions, chart history,
run a labeled simulated refresh, and export CSV/JSON. No sign-up.

</div>

---

## ✨ Features

### 🎯 Projects & keywords
- One project per domain with default location, language, country, timezone, and check frequency
- Keyword variants pin device (desktop/mobile/tablet) + location + country + language + engine + target URL + tags; duplicates rejected

### 📊 History & math
- Manual entry or CSV import; one record per keyword per date; “not found” stored as NULL, never 0
- Position change (entered / dropped out / still not found labeled), average position, and a **visibility score** — an internal index, not a Google metric
- Cumulative top-3 / top-10 / top-100 buckets and inline SVG trend charts

### 🏆 Competitors & alerts
- Competitor domains with side-by-side comparison, ahead/behind verdicts, and per-domain visibility
- Movement-alert rules (default threshold ±5) collected into an in-app alerts list
- Scheduled-check queue (manual/daily/weekly) and CSV import/export

## 🛠 Tech stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.3+ (no framework, no Composer) |
| Database | MySQL 8 (InnoDB, utf8mb4, PDO prepared statements); SQLite for the zero-setup demo |
| Frontend | Vanilla CSS / JS, inline SVG charts |

## 💰 Pricing (sample)

| Plan | Price | Includes |
|---|---|---|
| Free | ₹0/month | 1 project / 50 keywords, manual + CSV ranks, movement alerts list |
| Growth | ₹999/month | 5 projects / 300 keywords, competitor comparison, CSV export |
| Agency | ₹2,499/month | 25 projects / 2,000 keywords, team seats (planned), scheduled checks once a SERP provider is connected |

> Sample pricing only — no payment gateway is connected, so there is no checkout.
> (Tier count kept from the original build; prices mapped ₹499/₹1,499/₹4,999 →
> ₹0/₹999/₹2,499.)

## 📦 Installation

**Quick demo (SQLite, no setup):**

```bash
php -S localhost:8224 -t public
# open http://localhost:8224
```

Without `config.php` the app runs a bannered SQLite demo with fictional sample
projects. Demo logins (fictional; never use demo mode in production):
`user@example.com` / `User@12345`, `admin@example.com` / `Admin@12345`,
`other@example.com` / `Other@12345`.

**Production (MySQL 8):**

1. Create a MySQL 8 database and a least-privilege user.
2. Upload the project; point the document root at `public/` only.
3. Open `public/install.php`, enter the database details and your chosen admin password (10+ characters).
4. **Delete `public/install.php`** after installing.
5. Optional daily cron: `php /path/to/scripts/cron.php`
6. Serve over HTTPS.

## 🧪 Demo vs. full app — honest limits

- **No SERP/rank API is connected.** There is no SerpApi, DataForSEO, or Google
  adapter, and the app never scrapes a search engine and never invents a live rank.
  Ranks enter by manual entry, CSV import, or labeled sample data in the demo.
- Scheduled checks stay honestly **`blocked_not_connected`** until you connect a
  compliant provider with your own API key and implement its adapter (steps are in
  the source notes). A key alone does not enable retrieval.
- The browser demo's positions and refresh are **simulated and labeled sample** —
  not live search data.
- **Payments and email alerts are not connected** (alerts are an in-app list; an
  admin resets passwords).

## 📁 Project structure

```
app/            Core library (projects, keywords, ranks, queue)
database/       MySQL 8 schema (schema.sql)
demo/           Static working browser demo (sample data)
public/         Web root: index.php, install.php, assets/
scripts/        Cron entry point (due checks, rate-limit pruning)
storage/        Demo SQLite database (created at runtime)
tests/          Test suite (php tests/run_tests.php)
config.example.php
```

## 🔐 Security

`password_hash`, session regeneration, HttpOnly + SameSite=Lax cookies, CSRF on
every POST, login/register rate limits, and ownership enforced on every
project/keyword/record/queue/export access. Provider keys belong only in
server-side `config.php`, which is git-ignored — never commit it or put keys in
browser code.

## 🗺 Roadmap / owner setup

- [ ] Connect a compliant SERP provider (your own account/API key) and implement the adapter
- [ ] Connect a payment gateway before charging for plans
- [ ] Connect email for alerts, verification, and password reset
- [ ] Team seats for the Agency tier

---

<div align="center">Built by <b>Shubham Bagde</b></div>
