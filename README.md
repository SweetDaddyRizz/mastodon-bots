# ActivityPub bots (compatible Mastodon bots)

A Mastodon compatible (Activity Pub) bot instance developed in PHP to **quickly create and deploy multiple bots**. I use the bots to regularly post interesting content (historical photos) to Mastodon.

Manual registration at large instances (like Mastodon.social) was slow: register -> verify -> create app -> add scopes... **This tool helps to deploy bots (new ActivityPub accounts / identities) in couple of clicks.**

See it in action: https://bots.ambience.sk/

## Technology

- **Pure PHP**, no external dependencies.
- Apache, nginx or Docker - your choice.
- **SQLite** used as a database for low friction setup (database = single file).

## Installation

1. Setup a domain/subdomain with SSL certificate, where your ActivityPub (Mastodon compatible) instance will run, e.g. `bots.example.com` or `example.com`.
2. Download the code or `git clone https://github.com/nekromoff/mastodon-bots` (to the root of domain/subdomain).
3. Continue to **Setup your first bot** below...

### Apache

Just upload the code and it works.

### nginx

[`nginx.conf`](nginx.conf) reproduces the full routing table *and* the access denials (`lib/`, `data/`, no PHP execution inside `uploads/`). Copy it, adjust `server_name`, `root`, `fastcgi_pass`, and the certificate paths, then:

```bash
nginx -t && systemctl reload nginx
```

### Docker

A ready-to-run image (Alpine + Apache + PHP 8.4 + SQLite) is included. `DOMAIN_NAME` is the only required setting:

```bash
DOMAIN_NAME=bots.example.com docker compose up -d
```

Or without compose:

```bash
docker build -t mastodon-bot .
docker run -d --name mastodon-bot -p 8080:80 \
  -e DOMAIN_NAME=bots.example.com \
  -v mastodon-bot-data:/var/www/html/data \
  -v mastodon-bot-uploads:/var/www/html/uploads \
  mastodon-bot
```

The database and uploads live in volumes, so they survive image rebuilds. Migrations run automatically on every start, which also upgrades an existing volume in place. Put TLS in front (reverse proxy or tunnel) and forward `X-Forwarded-Proto` so the app generates `https://` URLs and marks its session cookie `Secure`.

| Variable | Default | Purpose |
| --- | --- | --- |
| `DOMAIN_NAME` | — | Public hostname the instance federates under (required) |
| `DISPLAY_TIMEZONE` | `UTC` | Timezone for timestamps shown in the admin UI |
| `PHP_MEMORY_LIMIT` | `128M` | PHP memory limit |
| `PHP_UPLOAD_MAX_FILESIZE` | `40M` | Maximum media upload size |
| `QUEUE_INTERVAL` | `5` | Seconds between delivery queue runs |
| `QUEUE_WORKER` | `embedded` | `external` when the drainer runs in its own container (compose sets this) |
| `HTTP_PORT` | `8080` | Host port (compose only) |

Compose runs two containers from the same image: `bot` (the web server) and `queue` (`queue-worker`, which drains the delivery queue). Keeping the drainer in its own container means Docker restarts it if it dies, instead of deliveries silently stopping. The plain `docker run` above drains the queue inside the web container instead.

### Monitoring

`GET /health` answers `200` when the database responds and the delivery queue is moving, and `503` when the database is unavailable or a delivery has waited over 15 minutes (usually: the drainer has stopped). The Docker healthcheck uses it; point an outside uptime monitor at `https://your.domain/health` too, so you also hear about outages of the proxy or tunnel in front. Docker itself does not restart a container for being unhealthy.

`DOMAIN_NAME` is baked into actor URIs, activity ids, and HTTP signature key ids. Changing it after the instance has federated will break references remote servers already hold — the bootstrap warns when it detects such a change.


### Delivery queue (cron)

Deliveries to followers are queued and drained once a minute; add:

```bash
* * * * * php /path/to/bin/queue.php
```

No shell access? Point a web cron service at the **Web cron URL** shown in admin Settings (`/cron/queue?key=…`) once a minute instead — same work, and the key is secret.

Runs may overlap — up to **Parallel delivery workers** (Settings, default 3) at a time, each taking the oldest queued deliveries first, so the queue stays FIFO and a slow batch never delays the next minute. Without the cron entry nothing reaches followers. Failed deliveries retry with backoff (1m, 5m, 30m, 2h, 6h) and are given up on after 24h — they stay replayable from the admin Logs page. Answers that can never succeed (4xx other than 401, 403, 408 and 429, e.g. 410 Gone) are not retried. Accepts and Rejects of follows and quote requests, and the bots' own quote requests, are queued too, so they get the same retries; other single-target activities (Follow, Undo, Block, relay operations) are sent immediately. Docker runs the drainer itself every `QUEUE_INTERVAL` seconds (default 5); no cron entry needed.

### Replies from other servers

Post pages show replies from other servers as plain text (their HTML never reaches the page), with edits applied and deleted replies removed. Replies received before this was added only show a link until their text is fetched, once:

```bash
php bin/fetch_replies.php                          # or, with Docker:
docker compose exec bot php bin/fetch_replies.php
```

### Tests

```bash
php tests/run.php
```

Covers HTTP signature verification, SSRF protection, admin XSS escaping, replay protection, timestamp handling, and authentication. See [tests/README.md](tests/README.md).

<img width="1365" height="747" alt="bot dashboard" src="https://github.com/user-attachments/assets/d090e4ad-d9af-4abd-bbcf-a96ad2f0a9d3" />

## Features

Multiuser (multibot) Fediverse instance. I recommend to host it on a domain or a subdomain. `index.php` is used to handle all traffic via rewrites.

### Public website

Public facing website with list of bots and their posts including their profiles and full Mastodon compatible feeds.

Automatically generated based on the bots and their activity. Fully indexable by Google and other search engines. Verification via rel="me" included as well as bot creator META tag.

### Admin

- **Full administration panel** - create and manage your bots (multiple bots per instance)
- **Login:** single admin user - authenticated via password only
- **Bots** - quick overview of bot activity and their stats
    - create a bot
    - edit a bot
    - post as a bot
    - social features - follow or block
    - move - migration features - move from (_alsoKnownAs_) or to (_movedTo_) an instance
- **Logs** - log of all relevant events (incoming and outgoing) for all bots, filterable to failures only
- **Settings** - instance setup, log retention, media limits, delivery health

### Bot API

Very **simple API** to communicate with your bots.

#### Supported features
- Create a post
- Upload some media
- Post with media (use ID from upload response)
- Edit a post (but you can also do that manually via Admin)
- Delete a post (but you can also do that manually via Admin)
- Boost a post and undo a boost (or do it in Admin)
- Follow a remote account
- Read any bot's public posts without a password (see below)

#### Public posts API

`GET /api/public/posts?account=botname` lists a bot's public and unlisted posts as plain JSON: the text as typed (`content_raw`), content warning, reply target, quote, media, and timestamps. No authentication; 60 requests per minute per client address.

- No cursor: the latest posts, oldest first.
- `since_id=N`: posts created after id `N`.
- `changed_since=2026-12-07T10:00:00Z`: posts created, edited or deleted since then. Deleted posts come back as `{"id": …, "deleted": true}`.
- `limit`: 1–100, default 40.

Every response has a `cursor` object; send its fields back on the next poll. `next` is set when more results are already waiting.

Each post that hasn't been deleted also carries:

- `favourites_count`, `reblogs_count`, `replies_count`, `quotes_count`: current totals, named as in Mastodon's API. Replies count public and unlisted replies only, whether they come from other servers or from bots on this instance. These counts don't change a post's `changed_at`, so a `changed_since` poll won't report a post again just because its counts moved.
- `quote`: when `quote_url` points at a public or unlisted post on this instance, `{"url", "author": {"name", "acct"}, "content", "content_warning", "published_at"}`, with `content` as plain text. Otherwise it is `null`. Remote quoted posts aren't fetched, so for those only `quote_url` is set.

```
curl "https://example.com/api/public/posts?account=botname&changed_since=2026-12-07T10:00:00Z"
```

## Setup your first bot

1. Open your instance at `example.com/admin/` and set it up including admin password.
2. Log in using your admin password.
3. **Create New Bot**, set username (no @ character), display name, short bio, password for the bot (keep it for later = API access)
4. **Edit** your bot to enter additonal details (extra fields, featured hashtags) and upload your profile icon (avatar) and a header image. Set options such as discoverability, featuring in Mastodon explore, search engine indexing, followers approval. All options preset for full visibility.
5. Go to **Settings** and change log retention, media upload limits and the dead-inbox
   grace period as needed. An inbox that answers every delivery with a timeout, DNS or TLS
   failure, 400/404/410 or 5xx for the whole grace period (7 days by default) has its
   followers sent a `Reject` of their original `Follow` and dropped, and any relay
   subscription on it parked as dead. One successful delivery clears the record entirely.
   Rate limits (429) and signature rejections (401/403) never count, and pruning pauses
   while most inboxes are failing at once — that pattern points at a local fault.
6. See **API Usage** under settings for simple API communication with your bots.

## FAQ

### Can I run this on a shared hosting?
> Yes, no dependencies mean no need for `composer`. SQLite database is just a file in `data/` folder, so no need to set up a separate database.

### Can I run this on a subdomain?
> Yes, definitely. Just setup an SSL certificate and upload this code and you are good to go.

### How quickly can I create a bot?
> Once you are done with a first time setup, you can create a bot in about 20 seconds. You will need some more time to edit bio, upload profile image etc.

![output](https://github.com/user-attachments/assets/ec158567-35bd-43f7-aa04-6335bfa1ebf6)

### Can I run multiple bots on the same instance?
> Yes, I built it to do just that!

### How do I post via API?
> API requests authenticate using bot username and password. You can use a custom script to post any content to Mastodon (ActivityPub). The API is very simple. 

> Example (creating a Mastodon / ActivityPub post):
```
curl -u botname:botpassword \
     -X POST https://example.com/api/post \
     -H "Content-Type: application/json" \
     -d '{"content":"Hello Fediverse! #test","visibility":"public"}'
```

### How does a bot reply to a post?
> Pass the post's URL as `in_reply_to` in the API, or paste it into the "In reply to" field in the admin. Either the post's page URL (`https://mastodon.social/@user/123`) or its ActivityPub id works, on this instance or any other.

> The bot looks the post up once. It stores the post's canonical id as the reply target, tags the post's author, and sends the reply to the author's server as well as to its followers. The author is notified, and the reply appears in the thread on their server. Edits and deletion reach the author the same way. Visibility is kept: a followers-only reply goes to the author and the bot's followers, and stays off public timelines. If the post can't be looked up, the reply is still posted with the URL as given.

```
curl -u botname:botpassword \
     -X POST https://example.com/api/post \
     -H "Content-Type: application/json" \
     -d '{"content":"Thanks!","in_reply_to":"https://mastodon.social/@user/123"}'
```

### Can a bot quote a post?
> Yes. Pass the post's URL as `quote_url` in the API, or paste it into "Quote Post URI" in the admin. The page URL and the ActivityPub id both work.

> Mastodon shows a quote only once the quoted author has approved it. Quotes of another bot on this instance are approved automatically. For a post on another server, the bot sends the author's server a quote request; when it is accepted, the bot sends its post again with the approval, and the quote appears. Until then, or if the author refuses or later withdraws approval, Mastodon hides the quoted post. Servers that don't support quote requests never answer. If the quoted post can't be looked up, the queue runner tries again for about a day and a half. Quotes posted before this existed are fixed by the queue runner after an upgrade. To ask again by hand, edit the post, or save it unchanged. Approval is only requested for public and unlisted posts, because the request contains the bot's post.

### Can a bot boost a post?
> Yes, any public or unlisted post, its own, another bot's on this instance, or one on any other server. Pass the post's URL to `/api/boost`, or paste it into "Boost a Post" on the bot's Post page in the admin. The page URL and the ActivityPub id both work.

> The boost goes to the bot's followers and to the post's author, so the author is notified and their server counts it. It shows on the bot's profile, among its posts, and in its outbox. A post from another server is shown as plain text with its author, like replies are. If its author edits or deletes it, the bot's profile follows. Boosting the same post twice keeps the first boost and sends it again.

> A boost can be missing from a Mastodon home feed for two reasons. Mastodon hides a boost when the original post, or another boost of it, is among the newest 80 posts in that feed, so someone who follows both bots usually won't see one boost the other. Each person can turn this off with "Group boosts in timelines" in their Mastodon preferences. The boost still shows on the bot's profile there. If it isn't on the profile either, that server probably couldn't fetch the post when the boost arrived. Boost the post again to resend it.

```
curl -u botname:botpassword \
     -X POST https://example.com/api/boost \
     -H "Content-Type: application/json" \
     -d '{"url":"https://mastodon.social/@user/123"}'
```

> To undo it, send the same URL to `/api/unboost` (or `{"id": N}` with the `id` from the boost response), or use "Undo Boost" in the admin. `GET /api/boosts` lists the bot's recent boosts.

### Can I manually create posts?
> Yes, there is an admin UI to manually create, edit and delete posts.

### Can I use this as an instance for users (e.g. not bots)?
> Yes, although I wouldn't recommend it. There is no way for users (other than admin) to log in. All users would share common admin interface with a single password.

Note: Computer-assisted process was used to develop this code.

## Please ⭐ star 🌟 this repo, if you like it and use it.
