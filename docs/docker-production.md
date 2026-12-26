# Running in production (Docker)

The production stack is the production PHP image, nginx serving the compiled
app with `/api` handled same-origin, the `worker` container that runs the
scheduled background jobs (§9), and — for
the M and L packages (§1) — a MySQL container beside them, defined
in [`docker-compose.prod.yml`](../docker-compose.prod.yml). A Meilisearch
container joins them for the L package, or for a C install that enables
full-content search (§1); the app answers searches from the database whenever
it is absent. Loki and Grafana join them when the installer's
Grafana question is answered yes (§1), and a Redis cache container joins them
for every package but a C install that declines it. It is completely
separate from the [development stack](local-docker.md): its own compose file,
its own project name (`simple-feed-reader-prod`), its own volumes. Both can
run on the same machine.

**Why the separation is strict:** the dev stack injects
`MAILER_FALLBACK_DSN=smtp://mailpit:1025` — every mail lands in a local inbox
(Mailpit) and never reaches a real mailbox. That is perfect for development
and catastrophic in production, where registration, admin approval, and
password reset all depend on real delivery (issue #65). Mailpit is
unreachable from the production stack by construction.

**Contents:**
[1 Install](#1-install) ([everyday scripts](#everyday-scripts)) ·
[2 TLS](#2-tls) ·
[3 First admin](#3-first-admin) ·
[4 Verify mail delivery](#4-verify-mail-delivery) ·
[5 Running without mail](#5-running-without-mail) ·
[6 Update](#6-update) ([from the app](#updating-from-the-app)) ·
[7 Reconfigure](#7-reconfigure) ·
[8 Backup](#8-backup) ·
[9 Troubleshooting](#9-troubleshooting)

---

## 1. Install

One command, on a machine with [Docker](https://docs.docker.com/get-docker/)
and [git](https://git-scm.com/downloads):

```bash
curl -fsSL https://raw.githubusercontent.com/larspohlmann/simple-feed-reader/main/scripts/install.sh | bash
```

To install a branch or a tag that is not released yet — how a change is tried
on a test instance before it ships — pass `--ref`:

```bash
curl -fsSL https://raw.githubusercontent.com/larspohlmann/simple-feed-reader/main/scripts/install.sh | bash -s -- --ref feature/430-installer-output
```

The install then says so, both when it starts and in the closing block, so an
instance running unreleased code always admits it.

The installer clones the project, checks out the latest release, generates
every secret it can (database passwords, signing keys), and asks for the few
values only you know:

- **Which package** — the first question, and the one that decides both the
  database and the search engine, because together they are what the stack
  costs in memory. **S** is SQLite in a file, with no container beside the
  app's own three, about 250 MB. **M** adds a MySQL container (about 1 GB).
  **L** adds MySQL and a Meilisearch container (about 2.5 GB). Every package
  runs the same application, with every feature, and **search works in all
  three**: S and M answer it from the database, which matches titles and
  summaries, and L matches the full text of every article as well. The
  installer prints the same lines:

  | Package | What you get | Containers | RAM |
  |---|---|---|---|
  | **S** | a personal instance. SQLite, title and summary search. | php, worker, web | needs about 250 MB |
  | **M** | several users. MySQL, title and summary search. | php, worker, web, mysql | needs about 1 GB |
  | **L** | like M, plus Meilisearch for full-content search. | php, worker, web, mysql, meilisearch | needs about 2.5 GB |

  The figures are measured on an idle, healthy stack holding a real account of
  107 feeds and 17,427 articles. S and M do not grow with the number of
  articles; L adds roughly 45 MB per 1,000 articles on top of its base.
  Under a burst of requests the php container starts up to 10 PHP workers of
  about 70–80 MB each, so leave about 0.7 GB of headroom above these figures.

  Two more keys decide how much you are asked. **Q**, **the default**, is the
  quick install: the S stack, and no other question at all, which is what the
  question itself says under it:
  *It picks http://localhost:3333, and no mail until you add a relay.*
  Pressing return here brings the instance up. Both are changeable afterwards with
  `./scripts/prod-configure.sh` (§7). **C** is the opposite: choose everything
  yourself. S, M and L still ask the origin and mail-transport questions below;
  C adds the database and the search-engine ones to them — the only way to reach a
  combination the three packages do not cover, such as SQLite with a search
  engine.

  Without a terminal (`curl | bash` piped into a script) the installer applies
  the **S** package, not Q: there is no question to skip, so it writes
  `.env.prod` and stops for the mail transport.
- **How users reach the instance** — three questions, because this is three
  decisions:
  1. Plain HTTP, direct (the default); HTTPS with a certificate this stack
     serves; or HTTPS behind a reverse proxy that terminates TLS. Choose the
     third on a machine that already publishes port 80 — see §2.
  2. The **hostname**, `localhost` by default. Paste a whole URL and the
     installer reduces it to the host.
  3. The **port**, which defaults to the one the first answer implies:
     **3333** for plain HTTP and behind a proxy, 443 for HTTPS this stack
     serves. 3333 is "FEED" on a phone keypad; it is offered instead of 80
     and 8080 because those are the two ports a machine that already serves
     something has taken. Answer 80 to publish there anyway. The installer
     checks whether the port is free and asks again when it is not.

  Together these become `PUBLIC_URL` and the published container ports. For
  OAuth sign-in, and for Safari, use a real HTTPS origin.
- **Which database** — asked for package **C** only, and **SQLite by default**
  there, so that pressing return through the installer lands on the same stack
  package S installs. Answer MySQL for a container beside the app; SQLite keeps
  the whole database in one file inside the `php-var` volume and starts no
  database container at all. The schema, the migrations and every feature are
  the same either way; MySQL handles several people writing at once better,
  SQLite costs an instance with one or two users nothing.

  Answer it **once**, at install time. Switching afterwards points the app at
  an empty database — moving the rows from one engine to the other is a manual
  job, so `./scripts/prod-configure.sh` deliberately never re-asks this
  question. In `.env.prod` the answer is `DATABASE_URL`: empty means the
  bundled MySQL.
- **Whether to run a search engine** — asked for package **C** only, and **no
  by default** there, for the same reason as the database question. Answer yes
  to run Meilisearch in a container beside the app, indexing the full text of
  every entry; declining leaves search running against the database, which
  always works. Unlike
  the database question, this one is safe to change later with
  `./scripts/prod-configure.sh` (§7) — but enabling the engine on an install
  that already has entries leaves the index empty until you run it once:

  ```bash
  docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod \
    exec -u www-data php bin/console app:search:reindex
  ```
- **How to send mail** — an SMTP relay (your mail provider's host, port,
  username, password), or the machine's own MTA if it runs one. This sets
  `MAILER_FALLBACK_DSN`, the transport used only until an admin configures
  mail in the admin UI — nothing stops you from installing with no env mail
  at all and doing that configuration entirely there. **The default is "no
  mail"** (§5): it is the answer that always works, and a private instance
  needs no relay. Answer 1 or 2 for an instance that registers users by email
  before an admin has configured mail; answer 3 to finish it by hand later.
  `./scripts/prod-configure.sh` asks again at any time.
- **Whether to run a Grafana log dashboard** — asked for every package but
  **Q**, and **no by default**. Answer yes to run Loki and Grafana containers
  beside the app: the app ships its logs to Loki, and Grafana shows them on
  `GRAFANA_PORT` (3000 by default), signed in as `admin` with the
  `GRAFANA_ADMIN_PASSWORD` the installer writes into `.env.prod`. Declining
  leaves the logs in `docker compose logs`.
  `./scripts/prod-configure.sh` asks again at any time.
- **Whether to run Redis** — included in S, M, L and Q; only **C** asks, with
  **yes** as the default. Redis (a Valkey container) caches lists for faster
  loading and needs about 64 MB of memory (256 MB with MySQL, written as
  `REDIS_MAXMEMORY`). It stores nothing on disk, and declining or losing it
  changes nothing but speed: everything is served from the database.
  `REDIS_ENABLED` in `.env.prod` is `1` (on), `0` (declined) or absent (not
  asked yet). `./scripts/prod-configure.sh` asks again at any time.

Once the stack is up, the installer fills the **onboarding catalog** from the
document this release ships. Only the installer does this: from then on the
catalog is yours, and neither an update nor a restart re-applies the shipped
document over your edits. A manual install does the same in one command:

```bash
docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod \
  exec -u www-data php bin/console app:catalog:import --if-empty
```

At the end it offers to send a **test mail** — accept, and a wrong relay
password surfaces immediately instead of at the first lost registration.

**Installing a second time on the same machine?** Removing the containers of
an earlier install does not remove its data — that is what makes a restart
safe (§8). The installer therefore looks for the volumes of an earlier
install before it generates anything, and offers to delete them. Say no and
it stops, because the passwords in those volumes are the ones in the *old*
`.env.prod` and cannot be guessed: see "Access denied for user" in §9.

Prefer doing it manually? Clone the repository, check out the latest
`vX.Y.Z` tag, copy `.env.prod.example` to `.env.prod`, fill it in (the
comments explain every value), and run `./scripts/prod-start.sh`.

### Everyday scripts

Run these from inside the `simple-feed-reader` directory. Every one of them,
and both installers, prints `--help`.

| Task | Command |
|---|---|
| Update to the latest release (prod and/or dev) | `./scripts/update.sh` |
| Update to a branch or tag instead | `./scripts/update.sh --ref <branch-or-tag>` |
| Start / stop the production stack | `./scripts/prod-start.sh` / `./scripts/prod-stop.sh` |
| Change the public origin, search engine, mail, Grafana or Redis settings | `./scripts/prod-configure.sh` |
| Start / stop the dev frontend (:4200) | `./scripts/frontend-start.sh` / `./scripts/frontend-stop.sh` |
| Stop the dev stack (keeps your data) | `docker compose down` |

## 2. TLS

The stack serves TLS itself when you give it a certificate, and plain HTTP
when you do not. The installer's first question sets this up for you; what
follows is what it writes, and how to do it by hand.

- **Bring a certificate** (recommended when nothing else terminates TLS):
  put `fullchain.pem` and `privkey.pem` — the Let's Encrypt names — into
  `docker/certs-prod/`, then run `./scripts/prod-start.sh` again. Port 443
  serves the app; port 80 redirects to it. The installer offers to generate
  these two files with `mkcert` when `mkcert` is installed. Take that offer
  only for a private instance: a mkcert certificate is trusted solely on
  machines holding your mkcert root CA, every other visitor gets a browser
  warning, and OAuth providers refuse it. After a certificate renewal,
  re-run `./scripts/prod-start.sh` (or `docker compose -p
  simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod
  restart web`) to load the new files.
- **Or put a reverse proxy in front** (Caddy, Traefik, nginx) — the answer to
  pick when this machine already publishes port 80, because one host address
  publishes a port once. Leave `docker/certs-prod/` empty; the stack serves
  plain HTTP. The installer then writes `WEB_HTTP_PORT=3333` (the port you
  answered),
  `WEB_BIND_ADDRESS=127.0.0.1` so only the proxy on this machine can reach
  it, and moves `WEB_TLS_PORT` to 8443 — the stack publishes that port even
  in this mode (both ports are always published — see the comment in
  `.env.prod.example`), so leaving it at 443 collides with the proxy.
  `PUBLIC_URL` stays the origin users type, without the loopback port. Leave
  `WEB_BIND_ADDRESS` empty if the proxy runs on another machine; empty publishes on IPv4
  and IPv6. To publish on IPv4 only, set the host's IPv4 address explicitly (`0.0.0.0` is
  rewritten to empty on every start). By hand, write those four values into `.env.prod`
  yourself. Example Caddyfile:

  ```
  reader.example.org {
      reverse_proxy 127.0.0.1:3333
  }
  ```

  A proxy with limits of its own must let through request bodies of 64 MB and wait 240 s for the answer when a
  post with a video is sent (nginx defaults to 1 MB and 60 s).

  To load the images of the email digest from the server, only `/api/digest-images/*` has to be reachable from the
  internet; the rest of the app can stay private, on Tailscale for example. Give the images a host of their own that
  proxies only that path:

  ```
  images.example.org {
      handle /api/digest-images/* {
          reverse_proxy 127.0.0.1:3333
      }
      handle {
          respond 404
      }
  }
  ```

  Then enter `https://images.example.org` under Settings → Email digest → Image address.

Either way, set `PUBLIC_URL` in `.env.prod` to the HTTPS origin users
actually use — mail links and OAuth redirects are built from it.

`WEB_MODE=tls|http` in `.env.prod` overrides the automatic certificate
detection above; `auto` (the default) is almost always right.

## 3. First admin

A fresh instance has no administrator. The easiest path is the browser:
`prod-start.sh` generates an `ADMIN_SETUP_SECRET` automatically and prints it
in its end-of-run summary for as long as no administrator exists. Open the
public URL — the one-time setup screen appears instead of login — and enter
your email, a password, and that secret. Afterwards, remove
`ADMIN_SETUP_SECRET` from `.env.prod` (the endpoint self-disables once an
admin exists, but a dead secret has no business staying on disk).

The secret is not shown anymore? Read it from the file:

```bash
grep '^ADMIN_SETUP_SECRET=' .env.prod
```

Prefer the shell instead:

```bash
docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod \
  exec -u www-data php bin/console app:admin:create you@example.com
```

Why the path is gated either way is explained in
[first-run-setup.md](first-run-setup.md).

## 4. Verify mail delivery

Repeatable at any time, through the real configured transport:

```bash
docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod \
  exec -u www-data php bin/console mailer:test you@example.com
```

The mail must arrive in that inbox (check spam on the first try). `MAILER_DSN`
itself is fixed by `docker-compose.prod.yml` — it is never set in
`.env.prod`. What you set there is `MAILER_FALLBACK_DSN`, the transport used
only until an admin configures mail in the admin UI. Common shapes —
URL-encode the username and password if you write one by hand:

| Setup | DSN |
|---|---|
| Provider SMTP, STARTTLS | `smtp://user%40example.org:PASSWORD@smtp.example.org:587` |
| Provider SMTP, implicit TLS | `smtps://user%40example.org:PASSWORD@smtp.example.org:465` |
| MTA on the Docker host | `smtp://host.docker.internal:25` |

The host-MTA option delivers only as well as that MTA is set up (SPF, DKIM,
reverse DNS). If mail lands in spam, fix the MTA's reputation or switch to a
relay.

**Mailpit is a development tool.** It exists only in the dev stack's compose
file; the production stack cannot reach it, and no production configuration
should ever point at it.

## 5. Running without mail

A private or single-operator instance may not want a mail transport at all.
Leave `MAILER_FALLBACK_DSN` at its default, `null://null`, and never
configure mail in the admin UI — mail then stays off until one of the two
changes. `MAILER_DSN` itself is fixed by `docker-compose.prod.yml`
(`dynamic://default`), so there is nothing to set there: the admin-configured
transport, or the fallback, or nothing at all, decides what actually happens
at send time. The installer's mail question offers the fallback's "no mail"
state as choice **"4) No mail"**, and that is the answer pressing return
gives (at install, or later via `./scripts/prod-configure.sh` — see §7). It
sets `MAILER_FALLBACK_DSN=null://null` automatically, along with a
placeholder `MAIL_FROM` derived from `PUBLIC_URL` if none is set yet (it is
never actually sent).

Consequences, once mailless is on:

- **Email confirmation is forced off.** New users skip the verification
  step entirely, so an account can go active with an address that was never
  proven to receive mail (a typo, or someone else's inbox — weigh that
  against the convenience before enabling it on a public instance).
- **Password reset by email is unavailable.** Recover an account from the
  shell instead:

  ```bash
  docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod \
    exec -u www-data php bin/console app:user:reset-password you@example.com --generate
  ```

  `--generate` mints a random password and prints it once, for you to relay
  to the user out of band; omit the flag to type one at a hidden prompt
  instead. The equivalent also exists as an admin API call —
  `POST /api/admin/users/{id}/reset-password` (`ROLE_ADMIN`) — which returns
  a freshly generated password once, in the response body.

The two admin toggles that decide whether email confirmation and admin
approval are required in the first place — both on by default — are
covered in [first-run-setup.md](first-run-setup.md); mailless mode forces
the email-confirmation one off regardless of how it is set.

## 6. Update

```bash
cd simple-feed-reader && ./scripts/update.sh
```

This checks out the newest release and re-runs the production bring-up
(pull the release's images, migrate, health check). Every release publishes
its `php` and `web` images to GHCR for amd64 and arm64, so the host builds
nothing; the MySQL, Meilisearch and Grafana images are pulled fresh at the same
time, so a PHP or MySQL security release reaches the install with the next
update. Data is kept, with one exception: an update that changes the
Meilisearch version rebuilds the search index from the database, because the new
engine cannot open the old one. The update does not wait for it: it queues the
rebuild, and the worker fills the index in the background. Until it finishes,
search returns partial results; a large install can take several minutes. `prod-start.sh` is idempotent —
running it again is always safe.

`./scripts/update.sh --ref <branch-or-tag>` moves the install to that ref
instead, for a test instance that has to run a change before it is released.
A ref that is not a release has no published images, so the bring-up builds
them on the host (pulling updated base images first), which takes a few
minutes. A release whose images cannot be pulled — offline, or a registry
outage — is built the same way, with a warning.

The update that removed tracing and profiling (#1328) removes their containers
but keeps their data. Free it with
`docker volume rm simple-feed-reader-prod_tempo-data simple-feed-reader-prod_pyroscope-data`,
and delete the leftover "Application performance" dashboard in Grafana.

The update that gave the reading profile its own runs (#1351) migrates with
`Version20261003100000`, `Version20261003110000` and `Version20261003120000`.
They drop `recommendation_run.distilled` and `user_ai_settings.profile_connection_id`,
so they must ship together with the code, and the worker must restart after
them: a worker still on the old code crashes on the dropped columns.
`update.sh` does both. The three migrations are not transactional, so take the
database dump of §8 before this update: if one stops part-way, restore the dump
rather than re-running the update, as a re-run either skips the half-applied
migration and records it as done or stops on a statement that already ran.

### Updating from the app

The installer asks whether to let the app update itself (the quick package
includes it, unless the Docker socket group cannot be read, which records no
with a warning; the other packages default to no). Answering yes starts the
`updater` container beside the stack. An admin then opens Settings → Admin →
About and presses the update button.

- It always runs a plain `./scripts/update.sh`, so it moves to the newest
  release. It cannot pick a ref.
- The app is down while the stack is rebuilt. The page reconnects by itself and
  shows the result afterwards.
- The button shows only when the updater's heartbeat is fresh (written about
  every 30 seconds, valid for 90), a newer release is available and no update is
  underway. Without a fresh heartbeat the page shows the manual hint instead.
- State lives in `.update-state/` in the install directory: the app writes its
  request into `inbox/`, the updater writes everything else into `outbox/`. A
  run's complete output stays in `.update-state/outbox/run.log` until the next
  run replaces it. If `prod-start.sh` warns that it could not prepare the
  directory (docker created it as root), run the `sudo chown` it prints and
  start again; until then the page shows the manual hint.
- The run works on the install's own git checkout from inside a container that
  mounts only the install directory, so `origin` must be a network URL (the
  GitHub URL the installer clones from), not a local path.
- The updater updates itself too: the run happens in its own one-off container
  outside the compose project, so recreating `updater` mid-run is safe.
- To turn it on or off later, re-run `./scripts/prod-configure.sh` (§7) and
  answer the question differently.

An install older than this feature gets it through `./scripts/update.sh` as
before. `prod-start.sh` asks the question once, on the first update from a
terminal of an install that never answered it; without a terminal (an update
started from the app, a cron job) it asks nothing and prints a hint. Turn the
updater on at any time with `./scripts/prod-configure.sh`.

After an update that brings Redis, an admin sees an offer on Settings → About
to add the Redis cache. Accepting runs `./scripts/prod-start.sh` through the
updater with that answer; later update dialogs carry the same choice as a
checkbox while it is undecided. A decline is remembered (`REDIS_ENABLED=0`),
so nothing asks again; `./scripts/prod-configure.sh` changes it at any time.

The updater does the same job as `./scripts/update.sh`, with the same access to Docker, and the app can only ask it
for the latest release or, once, to make an undecided Redis choice (add or decline), which restarts the stack once;
a recorded choice cannot be changed from the app; [security.md](security.md#self-update-updater) has the details.

Maintainers: the state files in `docker/updater/` are read across versions (an
old run writes what a new watcher and backend read), so fields are only ever
added and the `status.json` phases (`running`, `succeeded`, `failed`) are
frozen. A future `UPDATER_*` setting must be generated by `prod-start.sh`, as
`ensure_ai_key_secret` does, because the question runs on an update only once
and only interactively.

## 7. Reconfigure

To change the public origin, the search engine, the mail settings, the
Grafana dashboard or Redis later, re-run the
installer's questions against the existing install. Every question offers the
current value, so pressing return through all of them changes nothing;
answering the port question differently re-publishes the stack on the new
port:

```bash
cd simple-feed-reader && ./scripts/prod-configure.sh
```

Each question defaults to the current value; the script applies the answers
(the same idempotent bring-up as an update) and offers the mail check from
§4. Secrets and passwords are deliberately not touched: regenerating
`JWT_PASSPHRASE` would lock the existing signing key, and the MySQL
passwords already initialized the database volume. Ports and optional
values are a hand edit in `.env.prod` (the comments in `.env.prod.example`
explain each one), applied with `./scripts/prod-start.sh`.

## 8. Backup

Everything worth keeping lives in three named volumes: the database
(`mysql-data`), logs and cache pools (`php-var`), and the JWT signing keys
(`jwt-keys`). Running the bundled search engine adds a fourth, `meili-data`.
Losing it is not fatal — `app:search:reindex` rebuilds the whole index from
the database — but back it up anyway if you would rather not run that command
by hand after a restore. The Grafana dashboard adds `loki-data` and
`grafana-data`: logs and Grafana's own state, neither of which the app needs to
run. `shared` holds files the app writes for the web container to serve; today
that is only the change marker, which the next import rewrites, so it needs no
backup. A database dump before major updates:

```bash
docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod \
  exec mysql sh -c 'exec mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' > backup.sql
```

On a **SQLite** instance there is no `mysql-data` volume: the database is
`var/data.db` inside `php-var`, and the backup is a copy of that file. Take it
with the stack stopped, or the copy can catch a half-written transaction:

```bash
./scripts/prod-stop.sh
docker run --rm -v simple-feed-reader-prod_php-var:/data alpine \
  cat /data/data.db > backup.db
```

Losing `jwt-keys` is not fatal — new keys are generated on the next start —
but it signs every user out.

## 9. Troubleshooting

- **The worker** — the `worker` container consumes the `scheduler_worker`
  transport and the `search_rebuild` queue (the index rebuild an update asks
  for), the first fed by the `#[AsPeriodicTask]` task classes in `App\Service\Operations\Worker`: it advances active
  recommendation runs every 10 seconds, starts due scheduled recommendation
  runs every 5 minutes, sweeps due feeds every minute, prunes old entries
  every 5 minutes, sends due digest
  mails every hour, fills saved-search memberships every minute, rebuilds the
  due Trending windows every 5 minutes, and once a day purges failed messages
  older than 30 days and removes expired digest images. A task whose feature
  nobody uses neither runs nor shows on the Background tasks page. Watch it with
  `docker compose -p simple-feed-reader-prod logs -f worker`. If it is down,
  the app degrades automatically rather than breaking: once the worker's
  heartbeat is 16 minutes old (`WorkerPresence::FRESH_SECONDS`), a
  recommendation run advances only while a tab polls it — this stack sets no
  `DRAIN_PHP_CLI_BINARY`, so no on-demand drainer starts — and scheduled feed
  refresh, scheduled recommendation runs, digests, the saved-search sweep and
  the Trending rebuild pause. Feeds still refresh manually. A cron calling `POST /maintenance/tick`
  with `MAINTENANCE_TOKEN` does the same jobs meanwhile
  ([for-you-scheduling.md](for-you-scheduling.md#one-call-for-everything)).
- **Compose refuses to start and names a variable** — that value is empty in
  `.env.prod`. The comments in `.env.prod.example` explain each one.
- **Every request answers 500** — the runtime guard refuses to serve while a
  committed placeholder is in use (`ALTCHA_HMAC_KEY`). The log names the
  variable:
  `docker compose -p simple-feed-reader-prod -f docker-compose.prod.yml --env-file .env.prod exec php sh -c 'tail -n 50 var/log/prod-*.log'`
- **Mail says sent but never arrives** — run the `mailer:test` check above;
  then check the spam folder, then the transport's own logs. With the
  host-MTA DSN, check the host's mail queue (`mailq`).
- **Port 80/443 already taken** — set `WEB_HTTP_PORT` / `WEB_TLS_PORT` in
  `.env.prod` and re-run `./scripts/prod-start.sh`.
- **`Access denied for user 'feedreader'`** — the `.env.prod` in use is not
  the one that created the database volume. MySQL creates its user only while
  it initializes an *empty* data directory, so a volume that outlived an
  earlier install keeps that install's `MYSQL_PASSWORD` forever. Either put
  the old `.env.prod` back, or start over from an empty machine:

  ```bash
  docker volume ls -q --filter label=com.docker.compose.project=simple-feed-reader-prod
  ```

  Removing what that lists **deletes the database**. Stop the stack first —
  docker refuses to remove a volume a container still claims.
