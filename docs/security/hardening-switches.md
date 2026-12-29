<!-- breadcrumb:start -->
[Home](../README.md) › [Security](./README.md) › Hardening and compatibility switches
<!-- breadcrumb:end -->

# Hardening and compatibility switches

Some insecure behaviours of earlier versions are now closed by default. Where closing one can break an existing
project, a switch restores the previous behaviour, and using it is reported as deprecated. The switches will be
removed in a future major version, so treat them as a way to migrate, not as a setting to keep.

Every key can be set in `config/config.json` or through the environment variable `PSFS_` followed by the key in
upper case with dots as underscores (`api.max.limit` is `PSFS_API_MAX_LIMIT`). A non-empty environment variable
wins over the configuration.

## Find out whether your project depends on a legacy behaviour

Using a switch writes a `[Compat]` warning, once per process, to the `security` log channel. That channel logs
warnings by default (`log.level.security`, see [Log granularity](../operations.md#44-log-granularity)), so with
the default configuration the warnings are already in your logs:

```sh
docker compose logs php | grep '\[Compat\]'
```

## Changes with a switch

| Behaviour | Now | Switch to restore the old one | Deprecated warning |
|---|---|---|---|
| `AuthApi` module without `api.secret` (or `<module>.api.secret`) | Access is denied, except for an authenticated admin | `api.auth.allow_unconfigured=true` | Yes |
| Outbound HTTPS calls (`CurlService`) | Certificate and host name are verified | `curl.sslVerifyPeer=false`, `curl.sslVerifyHost=0`, or the same `CURLOPT_SSL_VERIFY*` options on one service | Yes, for HTTPS URLs |
| `__limit` of the generic API lists | Capped to `api.max.limit` (1000) and `__limit=-1` returns that many rows; the response carries `X-PSFS-Limit-Capped` | `api.limit.unbounded=true` | Yes |
| `/{module}/api/doc` resources | `memory_limit` raised to `api.doc.memory_limit` (512M) and `max_execution_time` to `api.doc.max_execution_time` (120 s) | `api.doc.memory_limit=-1`, `api.doc.max_execution_time=0` | Yes |
| PHP session cookie | `HttpOnly`, `Path=/`, `SameSite=Lax` and `Secure` on HTTPS requests | `session.cookie.samesite=legacy` (no `SameSite`), `session.cookie.secure=false` | `legacy` only |
| Admin users API `PUT /admin/api/v2/users/{username}` | The password policy (10+ characters, upper/lower case, digit, symbol) is applied, as it already was on create | `security.password_policy.on_update=false` | Yes |
| `?h_<name>=` query fallback of `Request::getHeader()` | Ignored for `Authorization`, `Cookie`, `Referer`, `Origin`, `Host`, `X-API-SEC-TOKEN`, `X-PSFS-CSRF` and the forwarding headers (`X-Forwarded-*`, `X-Real-IP`, `Forwarded`, ...); other headers such as `X-API-LANG` keep working | `request.header.query_sensitive=true` | Yes |
| `cors.enabled=*` | Reflects the `Origin` but no longer sends `Access-Control-Allow-Credentials`. Explicit origin lists and regular expressions are unchanged | `cors.wildcard.credentials=true` | Yes |
| Browser hardening headers | Normal Core responses send `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin` and `X-Frame-Options: SAMEORIGIN`. A header the application already set is never overwritten | `security.headers=false` (all), `security.headers.frame_options=off` (only the frame header) | Yes |
| `admin.whitelist` and reverse proxies | Not changed yet: while `admin.whitelist.trusted_proxies` is unset the forwarding headers are trusted from any client, as before | Set `admin.whitelist.trusted_proxies` (see below) | Yes, while it is unset |
| Admin login attempts | After `auth.throttle.max_attempts` (10) failures of an address+user in `auth.throttle.window` (900 s) every credential check from that address fails for `auth.throttle.lockout` (900 s), even with the right password; the address alone allows five times as many. An unknown user costs the same hashing time as a known one | `auth.throttle.enabled=false` | Yes |
| Administrator passwords | New and changed passwords are stored with `password_hash`; a successful login with a legacy sha1 upgrades the stored hash. Tokens (PSFS token and JWT) of a user with a modern hash are signed with a key derived from the hash and `auth.cookie.secret`, so `config/admins.json` alone no longer allows forging them | `auth.password.legacy_hash=true` (keep writing sha1), `auth.password.migrate_on_login=false` (do not upgrade on login) | Yes |
| Admin auth cookie | A login issues a signed token (the PSFS token format, prefix `tk1.`) bound to the user, the expiry (`auth.expiration`) and the user agent. The password is not in the cookie, and a password change invalidates it. Cookies in the previous format (encrypted `user:password`, including the read-only legacy keys) are still accepted | `auth.cookie.store_password=true` (issue the previous credentials cookie) | Yes |
| `AuthApi` tokens | Signed tokens (`psfs2.<time>.<nonce>.<hmac>`) are accepted. Unsigned tokens are still accepted, with a warning, until you opt out | `api.token.legacy=false` rejects unsigned tokens (see below) | Yes, while unsigned ones are used |
| First administrator (`/admin/setup`) | Not changed yet: open to whoever reaches it first until `admin.setup.token` is set | Set `admin.setup.token` (see below) | Yes, while it is unset |

Notes:

- `curl.sslVerifyPeer=false` also needs a trusted CA to go away: prefer adding the CA of your internal services
  to the system store over disabling the check.
- A client that exports everything with `__limit=-1` now gets at most `api.max.limit` rows without an error. Check
  `total` and `pages` in the response, or the `X-PSFS-Limit-Capped` header, and paginate. Raise `api.max.limit`
  if the real page size is larger.
- `session.cookie.samesite` accepts `Lax` (default), `Strict`, `None` (needs a `Secure` cookie, otherwise `Lax` is
  used) and `legacy`. `session.cookie.secure` accepts `auto` (default), `true` and `false`.
- **Admin whitelist behind a proxy.** `admin.whitelist` takes the client IP from `X-Forwarded-For`, `X-Real-IP`
  and similar headers, which a client can set itself when no proxy overwrites them. Set
  `admin.whitelist.trusted_proxies` (CSV of IPs or CIDR ranges, e.g. `10.0.0.5,10.0.0.0/16`) to your reverse proxies:
  behind an AWS ALB, whose addresses change, use the CIDR of the subnets it runs in. The
  headers are then read only for requests that come from them, and any other request is judged by its connection
  address. It is not enabled by default because it would lock out deployments whose proxy address is not known to
  the application; the `[Compat]` warning reminds you until it is set.
- **Migrating `AuthApi` clients to signed tokens.** The unsigned token interleaves a constant HMAC with a timestamp
  that is not signed, so anyone who has seen one token (logs, proxies) can build new ones. Upgrade every server first
  (they accept both formats), then set `api.token.format=signed` on the clients that use `CurlService` or
  `SecurityHelper::generateToken`, or call `SecurityHelper::generateSignedToken($secret, $module)`, and finally set
  `api.token.legacy=false` on the servers. A signed token is valid for 300 seconds either side of its timestamp.
- **First administrator.** Set `admin.setup.token` (or `PSFS_ADMIN_SETUP_TOKEN`) before exposing a new installation.
  Open `/admin/setup?setup_token=<value>` in the browser (the form posts back to the same URL) or send the
  `X-PSFS-SETUP-TOKEN` header. Wrong guesses count for the login throttle.
- **Tokens of existing users.** A user whose password is stored as sha1 keeps the same token key, so tokens issued
  before the upgrade stay valid. When the stored hash is upgraded at the next login, tokens issued before that moment
  stop validating; issue new ones afterwards (they last one day by default).
- **`allowed.hosts`.** PSFS builds absolute URLs, redirects and the default cookie domain from `Host` and
  `X-Forwarded-Host`/`Forwarded`, which a client can set. List the names the application answers for
  (`app.example.com,*.tenant.example.com`); a host outside the list is replaced by the first exact name. A wildcard
  does not match its apex. Unset, every host is accepted, as before.
- `security.headers.frame_options` accepts `SAMEORIGIN` (default), `DENY` and `off`. Two more headers are opt-in
  because a wrong value breaks sites: `security.hsts.max_age` (seconds, HTTPS requests only) sends
  `Strict-Transport-Security`, and `security.csp` sends its value as `Content-Security-Policy`.
  Only an explicit `security.headers.production.hsts_max_age` in production replaces legacy detection.
  See [HSTS migration and proxy requirements](README.md#transport-and-coverage).
- `cors.wildcard.credentials` only matters with `cors.enabled=*`. To let a browser send cookies or an
  `Authorization` header cross-site, list the origins in `cors.enabled` instead.
- Unknown `type` values of `/api/doc` fall back to `psfs`, and the in-process cache keeps at most 16 documents.

## Changes without a switch

These are bug fixes: no project should depend on the previous behaviour.

- **Admin whitelist path match.** `/ADMIN/config` is now treated as `/admin/config`: the router matches the path
  case-insensitively and the whitelist did not, so the whitelist was skipped.
- **Locale switch redirect.** `/admin/locale/{locale}` only returns to the `Referer` when scheme, host and port
  equal the application's. A prefix check accepted `https://app.example.com.evil.test/`.
- **Form fields.** The value of a `textarea` is HTML-escaped (it was printed raw, so `</textarea><script>` ran).
  The flash message of the base template is emitted as a JSON string. Validation errors keep their `<strong>`
  markup.
- **Swoole static server.** It never serves hidden files or directories (`.env`, `.git`, `.htaccess`; `.well-known`
  is allowed) nor `php`, `phtml`, `phar`, `inc`, `twig`, `env`, `ini`, `sql`, `log`, `bak` or `lock` files. The
  optional `swoole.static.allowed_extensions` (CSV) limits the served extensions further.
- **Migration runtime config.** The temporary Phinx configuration, which holds the database credentials, is created
  in a `0700` directory with `0600` permissions.
- **Admin area check.** `restricted` and the `/admin` gate now look at the same normalised path the router
  matches. A request such as `//x/admin/config` used to skip them.
- **Production JavaScript bundle.** When the sources of a bundle change and an older bundle exists, the bundle is
  rebuilt from the sources. It used to be overwritten with an empty file.
- **`config/admins.json` permissions.** The file is written owner-only (`0600`), like `config.json`. A file
  written by an older version with wider permissions is restricted the first time the administrators are read,
  and a `[Compat]` warning is logged. If the PHP user cannot change it, the warning asks you to run
  `chmod 600 config/admins.json`.
  Like `config.json`, the file has to belong to the user PHP runs as: if a command run by another user (for
  example `root`) rewrites it, the web user will no longer be able to read it.

## Memory and process hygiene (phase 2)

Long running processes (Swoole workers, queue workers, console commands) should not grow or keep relaxed limits.
Every change has a switch, set in the PSFS configuration or as `PSFS_<KEY>` environment variable.

| Key | Default | Effect |
|-----|---------|--------|
| `inspector.always_collect` | `false` | `true` collects profiling checkpoints on every call even with `profiling.enable` off (previous behaviour, deprecated). With profiling off the `Inspector` now returns immediately. |
| `inspector.max_entries` | `2000` | Checkpoints kept per scope; the oldest half is dropped when reached. `0` = unlimited. |
| `runtime.limits.restore` | `true` | `false` leaves `memory_limit`/`max_execution_time` lifted after minifying assets or regenerating routes (previous behaviour, deprecated). `/admin/api/v2/routes/regenerate` lifts them only after the authorization check. |
| `queue.worker.max_memory` | `512` | MB after which `QueueWorker` returns, so the supervisor restarts it. `0` = never. The worker also resets the `Inspector` and runs the garbage collector after every job. |
| `i18n.missing.max_entries` | `1000` | Missing translations kept per process; the report file is rewritten only when a new one is added. `0` = unlimited. |
| `swoole.static.sendfile` | `true` | Static assets are streamed with `Response::sendfile()`. `false` loads them in memory (previous behaviour, deprecated). Empty files are always sent inline. |
| `log.syslog.retry_after` | `30` | Seconds the syslog handler drops records after a connection/write failure instead of blocking each one for up to 2 s. `0` = attempt every record. |

Not switchable, as they only fix a leak: the Swoole request handler always runs `cleanupAfterRequest` in a
`finally`, so an exception no longer leaves the previous request's context, session and `$_SESSION` behind.

## Request hot path and cache (phase 3)

| Key | Default | Effect |
|-----|---------|--------|
| `cache.read.never_expire` | `false` | A cache entry read without a regeneration callback now expires after its TTL, which made the response cache (`cache` TTL of an action) live forever. `true` serves it forever again (deprecated). |
| `cache.flush.legacy` | `false` | After POST/PUT/DELETE the response cache of the controller (`cache/json/<module>/<Class>`) is purged; the old path never existed, so nothing was removed. `true` keeps the old no-op (deprecated). |
| `twig.autoreload` | `debug` value | Twig no longer checks every template mtime on each render outside debug mode. Set `twig.autoreload=true` to restore it. Clear `cache/twig` after deploying templates. |
| `api.bulk.commit_every` | `100` | Bulk inserts (`POST /api/{model}s`) commit once per block of this many rows instead of once per row. If a block fails it is rolled back and its rows are saved one by one (hydrated again from the request), so the outcome is the same as before: every valid row is stored, every invalid one is logged and not counted. `1` commits every row (previous behaviour). The cost of a failing block is its rows saved twice. |
| `log.rotate.daily` | `true` | A process that lives for days (Swoole worker, queue worker) opens the log file of the new day when the date changes, instead of writing to the file of the day it started. `false` keeps the file open (deprecated). Only for `log.output=file`. |
| `runtime.shutdown.retain_dispatcher` | `false` | In a long running worker the shutdown function no longer keeps the first Dispatcher alive until the worker exits (it reports the last error and, while the last Dispatcher exists, the slow endpoint check). `true` registers it as before (deprecated). php-fpm is not affected. |
| `api.doc.cache.serialized` | `true` | The in-process cache of `/api/doc` keeps each document as JSON text instead of a PHP array (several times less memory; up to 16 documents are retained). `false` keeps arrays (deprecated). |
| `swoole.worker_singletons` | `PSFS\base\config\Config,PSFS\base\Cache,PSFS\base\Router` | In a Swoole worker these singletons are built once and kept, instead of on every request. They are rebuilt when a `*.json` file of `config/` changes (and always while one was modified in the last 2 seconds). Request, Security, Template, Dispatcher and Logger keep one instance per request. `none` restores the rebuild on every request (deprecated); any class list is accepted. |
| `swoole.enable_coroutine` | `true` | Swoole starts with coroutines enabled, as before. Requests that yield (hooked I/O) can then interleave in one worker while the request state lives in `$_SERVER` and static properties. `false` handles one request at a time per worker (no interleaving; use more `--workers` for concurrency). The UI development proxy and the Vite WebSocket bridge use coroutine clients, so keep `true` where they are used. Not exercised against a production load yet. |
| `api.transaction.on_read` | `false` | GET/HEAD API requests no longer open a database transaction. `true` restores `BEGIN`/`COMMIT` on reads (deprecated). |
| `PSFS_MODULES_AUTOLOAD_DEPTH` (env only) | unset | Limits how deep `CORE_DIR` is scanned for module `autoload.php` files (e.g. `2`). Unset scans everything, as before. The scan now runs once per process instead of twice. |

## Routing and state caches (phase 4)

All of them are plain optimisations: results are identical, the switch only goes back to the previous mechanism.

| Key | Default | Effect |
|-----|---------|--------|
| `router.match.indexed` | `true` | Per-route data (method, score, segment count) is computed once per routing table and routes without placeholders are discarded with a string comparison before any regular expression. `false` matches every route with regular expressions on each request (deprecated). The native `psfs_find_route` extension, when present, still takes precedence. |
| `cache.read.memoize` | `true` | State files read by absolute path as JSON (`config.json`, `urls.json`, `domains.json`, `admins.json`...) are decoded once per process while their mtime and size do not change. Files modified in the last 2 seconds are never memoized. `false` decodes them on every read (deprecated). |
| `cache.reflections.memoize` | `true` | The injectable-property metadata of a class is kept per process while the source file keeps its mtime and size. `false` reads and validates the reflection cache files on every `Singleton::init` (deprecated). |
| `i18n.catalog.in_session` | `false` | The translation catalog is no longer serialized into every session; catalog files are decoded once per process and file version, which also survives the Swoole per-request reset. `true` restores the session copy (deprecated). Existing sessions that still carry it are simply ignored. |

## Queues and long-lived processes (phase 5)

| Key | Default | Effect |
|-----|---------|--------|
| `queue.file.offset` | `true` | `FileJobQueue::dequeue` keeps a byte offset in `<queue>.pos` instead of rewriting the whole file under lock, so draining N jobs costs O(N). The consumed head is dropped when the queue empties or once it passes 1 MB and half of the file. `false` rewrites the file on every dequeue (deprecated); a queue left by the offset mode is compacted first, so both modes can be switched safely. Existing queue files need no migration. |

Not switchable, as they do not change behaviour: the metadata engine's local cache evicts its oldest entry in O(1)
(`array_key_first`), and `ParallelQueueRunner` drains the output pipes of its worker processes even when no
console output is attached, since a full pipe blocked the worker.

## Router execution flow (phase 3, P2 and P5)

| Key | Default | Effect |
|-----|---------|--------|
| `router.cache.early` | `true` | The response cache is checked before the controller is built, so a cache hit no longer instantiates it (an `Api` controller opened a database connection). Preconditions (`412`) are now checked before the controller is built too. `false` builds it first, as before (deprecated). |
| `router.modules.cache` | `true` | Outside debug mode the module autoloaders found by the last scan (`config/external-autoloaders.json`) are included without walking `vendor/<module>/src` on every request. The list is refreshed whenever the routes are generated and rebuilt if a listed file disappears or `modules.extend`/`hide.modules` change. After installing a module, regenerate the routes (or delete the file). `false` scans every request (deprecated). |
| `router.fingerprint.ttl` | `0` | Seconds the controllers fingerprint (debug mode) is reused instead of walking every controller file on each request. `0` checks on every request. |

<!-- nav:start -->
---

← Previous: [Admin auth cookie secret](./auth-cookie-secret.md) · Next: [Admin UI overview](../admin-ui/README.md) →
<!-- nav:end -->
