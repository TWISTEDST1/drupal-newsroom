# Meridian Newsroom

A bilingual news website built on **Drupal 11**, with an approval workflow, an audit trail and private story recommendations. Built by **STELNEX**.

> **Sample content:** the Meridian Postal Network, its people and its news are fictional. The photos are real and [credited](docs/PHOTO-CREDITS.md).

![Front page with a lead story, picture stories and latest news](docs/screenshots/front-page.jpg)

## What it does

| For readers | For the newsroom |
|---|---|
| Picture-led front page and topic pages | Four roles, from contributor to administrator |
| English and French | Approval by the unit, then by an editor |
| Search and archive | Checks that block incomplete stories |
| Story recommendations | Dashboard of work waiting |
| Phone, tablet and desktop layouts | Audit trail with CSV export |

## Recommendations that respect privacy

![Personal picks, each with the reason it was chosen](docs/screenshots/personal-picks.jpg)

- **Read next** compares the words, keywords and topic of every story. Newer stories get a small boost, and near-identical picks are avoided.
- **Picked for you** is off until the reader turns it on. Clear matches say why they were chosen, and one place is kept for a different topic when there is one.
- The reading history stays in the reader's browser. It is never sent to the server, and one button deletes it.

The method is in [`Recommender.php`](modules/newsroom/src/Recommender.php) and [`newsroom.js`](themes/newsroom_theme/js/newsroom.js).

## Screenshots

### Reading a story

![Article page with photo credit, sharing and related headlines](docs/screenshots/article.jpg)

![Four recommended stories below an article](docs/screenshots/read-next.jpg)

### On a phone

| English | French | Topic page |
|---|---|---|
| ![Front page on a phone](docs/screenshots/mobile-front.jpg) | ![French front page on a phone](docs/screenshots/mobile-french.jpg) | ![Climate topic page in French on a phone](docs/screenshots/mobile-topic.jpg) |

### In the newsroom

**Dashboard:** what is waiting, and for whom.

![Newsroom dashboard](docs/screenshots/dashboard.png)

**Publishing check:** a story with a title that is too short cannot be published.

![Editing form explaining that the title needs 50 to 60 characters](docs/screenshots/publishing-check.png)

**Audit trail:** who moved each story, when and why.

![Audit trail with filters and CSV export](docs/screenshots/audit-trail.png)

## Approval workflow

```mermaid
flowchart LR
  A[Draft] --> B[Unit approval]
  B --> C[Editorial review]
  C --> D[Published]
  D --> E[Archived]
  B -- comment required --> F[Changes requested]
  C -- comment required --> F
  F --> B
```

People work only on news from their own unit, and nobody can approve a story they submitted.

## Install on Windows

You need [WAMP](https://www.wampserver.com/) with PHP 8.3 or 8.4, and an internet connection. It takes about 5 minutes.

```powershell
powershell -ExecutionPolicy Bypass -File .\install.ps1
```

The site opens at `http://127.0.0.1:8899`. New passwords are written to `newsroom\ACCOUNTS.txt` in your user folder. To open the site again, run `newsroom\start.cmd`.

| Account | Role |
|---|---|
| `ops-contributor`, `reg-contributor` | Write news for Operations or Regulation |
| `ops-approver`, `reg-approver` | Approve news for their unit |
| `content-manager` | Reviews and publishes |
| `web-admin` | Manages users and settings |

## A 10-minute walkthrough

Before the client arrives, sign in and open one story for editing. The editor is slow the first time only.

1. Show the front page, then switch to French.
2. Select **Turn on personal picks**. Read a story to the end and go back. The picks have changed.
3. Sign in as `ops-contributor` and write a story.
4. Sign in as `ops-approver`. Approve it, or return it with a comment.
5. Sign in as `content-manager` and publish it.
6. Open **Newsroom > Audit trail** and export the record.

## How the code is organized

| Folder | Contents |
|---|---|
| `modules/newsroom` | Workflow rules, recommendations, dashboard, audit trail |
| `themes/newsroom_theme` | Page design |
| `setup` | Site structure, sample stories, French text and photos |
| `install.ps1` | Installer for Windows |

## Testing

The current design was tested on a local computer:

- 20 publishing and permission rules and 37 sign-in and role checks passed.
- 8 recommendation checks passed.
- An automated WCAG 2.1 A and AA check with axe found no violations on 11 pages, at desktop and phone widths. Automated checks do not replace testing with people.

## Not included

Email notifications, scheduled publishing, single sign-on, an events calendar, content migration and public hosting.
