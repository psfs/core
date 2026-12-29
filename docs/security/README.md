<!-- breadcrumb:start -->
[Home](../README.md) › Security overview
<!-- breadcrumb:end -->

# Security overview

PSFS treats request headers, cookies, query parameters, bodies, uploads and external responses as untrusted. This section groups the security documentation of the core.

## Pages

| Page | What it covers |
|---|---|
| [Security policy](../../SECURITY.md) | Reporting, threat model, required security properties, CI checks |
| [Admin auth cookie secret](./auth-cookie-secret.md) | Configure and rotate `auth.cookie.secret` |
| [Hardening and compatibility switches](./hardening-switches.md) | Behaviours closed by default and the deprecated switches that restore them |

## Required properties at a glance

- Invalid authentication resolves to `null/null` and stops the flow.
- Authentication and cookies use v2 with a read-only legacy fallback; removing it needs explicit owner approval.
- Admin session IDs are rotated when the identity is established on a request that has a session; if rotation fails, authentication fails closed. Credentials sent in the headers (Basic, JWT) authenticate that request only: they create no session and no cookie.
- CORS uses an explicit allowlist.
- `X-API-LANG` is validated as a locale before reaching SQL.

The full list lives in the [security policy](../../SECURITY.md#required-security-properties).

## Security profiles (4.3)

**Upgrade notice for 4.1 deployments using `production`** — Core now suppresses public diagnostics automatically. Choose `audit` before upgrading to keep the previous reporting behaviour while checking clients. Select the profile in the PHP process environment. Core reads `PSFS_SECURITY_PROFILE` directly and trims surrounding whitespace. Use the lowercase names below. A configuration file entry or request parameter cannot select a profile.

| Environment | Result |
|---|---|
| Unset, empty, unrecognized or `legacy` | Existing behaviour, no profile warnings |
| `PSFS_SECURITY_PROFILE=audit` | Report settings to review |
| `PSFS_SECURITY_PROFILE=production` | Suppress Core diagnostics in HTTP responses and report remaining configuration concerns |

Apply the environment to the PHP service and reload persistent workers through the normal release procedure. To roll back, remove the variable or set `PSFS_SECURITY_PROFILE=legacy` and reload the affected workers. There is no migration. The separate `PSFS_SECURITY_AUDIT_FIELDS` switch and always-on diagnostic redaction are independent of this choice.

### Production output

Core omits its `X-PSFS-DEBUG-*` headers, template variables `__DEBUG__` and `__profiling__`, Inspector JSON additions, exception traces and web `pre()` output. JSON lists remain lists. A client reading the generated `profiling` field must tolerate its absence. Application fields with these names remain intact. Plain CLI debugging remains available. Swoole requests follow web policy.

Core keeps public response data, validation messages, module input errors and redacted 4xx `ApiException` messages. Treat those API messages as public. Never put SQL or internal paths in them. Unexpected exceptions use a public fallback and mutation failures retain the operation message. Valid HTTP status codes and the existing zero fallback are preserved. An invalid nonzero exception code such as SQLSTATE 23000 becomes HTTP 500 in production. Internal debug settings, Inspector collection, filtered logging, Twig options, authentication and cookies are unchanged. CORS and cached CORS headers change only when the separate production CORS policy is enabled.

Set PHP `display_errors=Off` in the web service as well. Core attempts to disable it after Composer loads in production web bootstrap. Startup errors, application output, custom error handlers, proxies and previously cached responses are outside this policy. Invalidate old diagnostic responses at each cache layer when switching profiles. Test a list, a DTO, HTML and a failing request before rollout. To restore 4.1 reporting without output restrictions, switch to `audit` and reload workers.

### Configuration review

Look for **Review production settings (report only)** at WARNING on the `security.profile` channel. The channel threshold can be adjusted with `PSFS_LOG_LEVEL_SECURITY_PROFILE` or `log.level.security.profile`. Each event contains a list of fixed check identifiers in `checks`. No setting values, origin lists, request URI or incoming tracking header are attached. Normal logger metadata and configured stream/Syslog destinations apply. This path does not forward the warning to Slack or Inspector.

| Check | What to review |
|---|---|
| `public_debug_headers` | Response diagnostics can run when debug or profiling is active. The response helper defaults missing or null debug to enabled. |
| `api_error_details` | Generic API mutation errors can include exception details when debug is truthy. Missing debug does not enable these details. |
| `public_profiling` | Check whether JSON and template consumers should receive profiling data. |
| `php_display_errors` | PHP can display errors at the time checked. Bootstrap can precede the dispatcher's existing attempt to disable display. This is not evidence that an error reached a client. |
| `cors_any_origin`, `cors_any_origin_credentials` | Review the global wildcard and the optional credentials compatibility switch. Prefer explicit origins where possible. |
| `cors_review_regex`, `cors_review_pattern` | Review regex or wildcard list rules manually. The audit does not execute patterns or assume they match all origins. Arrays use literal origin matching. |
| `cors_production_configured`, `cors_production_invalid` | The [production CORS policy](#production-cors) is ready for review in audit or has an invalid setting. Invalid active policies grant no origins. |
| `api_unconfigured_access`, `api_query_credentials`, `api_unbounded_lists` | Review the compatibility switches for missing API secrets, query tokens and unbounded pagination. |
| `login_throttle_disabled` | Check the administrative login throttle switch. |
| `tls_peer_verification`, `tls_host_verification` | Check the configured cURL peer and host verification defaults. Individual service options are outside this review. |

Checks run at configuration initialization, after successful configuration saves and during dispatcher initialization, including refreshed worker configurations. Only newly observed findings are grouped into a warning per configuration instance. A resolved finding can recur. A new instance, including a new PHP request without worker reuse, starts a fresh review. The in-memory tracker keeps only fixed identifiers and allows old configurations to be released.

Checks follow Core's existing type conversions and compatibility flag overrides. They do not inspect external infrastructure or prove that a route is reachable. No warning can also mean the channel is filtered or unavailable. The review itself is observational. Production omits the first three public diagnostic warnings because Core blocks those outputs. The PHP setting and remaining checks are evaluated independently.

### Opt-in browser headers (4.3)

Normal Core responses already send `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin` and `X-Frame-Options: SAMEORIGIN`. No new policy is selected automatically, including in production. Existing [header switches](hardening-switches.md) still apply. The master switch `security.headers=false` disables Core additions. Existing application headers take precedence, regardless of case, including headers sent using PHP's `header()`.

Set each option independently as an extra Config key under `security.headers.production.` or use the corresponding uppercase environment suffix under `PSFS_SECURITY_HEADERS_PRODUCTION_`. A nonempty environment value wins. Use the existing extra settings mechanism without modifying the list of configuration fields returned by the admin API.

| Suffix | Header or rule | Accepted values |
|---|---|---|
| `content_type_options` | X-Content-Type-Options | `nosniff` or `off` |
| `referrer_policy` | Referrer-Policy | One standard lowercase token such as `no-referrer`, `same-origin` or `strict-origin-when-cross-origin` |
| `frame_options` | X-Frame-Options | `SAMEORIGIN`, `DENY` or `off` |
| `permissions_policy` | Permissions-Policy | Comma-separated feature rules such as `camera=(), microphone=(self)`. Supports `*` and quoted HTTPS origins |
| `csp` | Content-Security-Policy | One semicolon-separated policy with supported directive names |
| `csp_report_only` | Content-Security-Policy-Report-Only | Independent policy. Does not disable an existing enforcing CSP |
| `hsts_max_age` | Strict-Transport-Security | Integer seconds from 0 to 999999999. Explicit 0 sends `max-age=0` over trusted HTTPS for rollback |
| `trusted_proxies` | Immediate peers allowed to indicate HTTPS | Comma-separated exact IPv4 or IPv6 addresses. No default, CIDR or wildcard |

Only these named settings are read. An invalid override leaves the previous policy in place except for an explicit production HSTS max age, which suppresses Core HSTS if invalid. Inputs are limited to 4096 printable ASCII characters. Controls, including CR and LF, are rejected before trimming. Directive names and boundaries are checked, but Core does not validate browser-specific source semantics or operate a reporting endpoint. A wrong CSP can still block legitimate JS, fonts and other resources. Check embedding partners before changing frame restrictions. Disabling nosniff or frame protection weakens defaults.

#### Staged rollout

1. Set `PSFS_SECURITY_PROFILE=audit` on a test deployment and supply the planned values. Audit logs `headers_configured_<suffix>` and `headers_invalid_<suffix>` without policy values. Legacy ignores the new settings. Production also reports invalid settings.
2. On a canary, choose `production` and start with report-only CSP. This profile also applies the diagnostic restrictions described above. For example, use the following environment values with a reporting endpoint you control.

```sh
PSFS_SECURITY_PROFILE=production
PSFS_SECURITY_HEADERS_PRODUCTION_CSP_REPORT_ONLY="default-src 'self'; report-uri /csp-reports"
```

3. Reload workers, invalidate response caches and check actual HTML, API, error, redirect and static responses. Inspect browser reports before enabling `CSP`. Configure each additional policy separately. To roll back, remove the corresponding overrides, reload workers and purge cached responses. Keep production selected to retain 4.2 protections.
4. Enable HSTS only after verifying HTTPS for the entire host. Start with a short duration. Removing the setting does not cancel a browser's existing HSTS policy. Serve `hsts_max_age=0` over HTTPS first and verify the externally visible response. Core never adds subdomain or preload directives.

#### Transport and coverage

**Existing deployments.** The original `security.hsts.max_age` / `PSFS_SECURITY_HSTS_MAX_AGE` still uses the original secure-request decision, including `force.https`, the request scheme and forwarded protocol. This holds in legacy and audit, and in production until a nonempty `security.headers.production.hsts_max_age` is selected. Configuring other headers or trusted proxies alone does not migrate HSTS. Legacy detection can trust client-supplied forwarding information. Restrict access to trusted ingress and replace inbound forwarding headers there.

**Migration.** On a canary, choose `PSFS_SECURITY_PROFILE=production` and set `PSFS_SECURITY_HEADERS_PRODUCTION_HSTS_MAX_AGE=60`. For TLS termination at a reverse proxy, also set `PSFS_SECURITY_HEADERS_PRODUCTION_TRUSTED_PROXIES` to the immediate peer IPs. Reload workers and purge cached responses. Verify the header externally on HTTPS and its absence on direct HTTP, including a request with an untrusted forwarded protocol. Increase the duration only after verification.

The new max age replaces the legacy option entirely. Even an invalid explicit value or a request without verified HTTPS cannot fall back to the old duration. The strict policy requires direct `HTTPS=on` or `HTTPS=1` from the web server, or a listed immediate peer and one exact `X-Forwarded-Proto: https` value. Only list peers that **replace** incoming values. Swoole synthesizes HTTPS from forwarded headers and therefore requires that trusted proxy path. Neither a forced scheme nor port 443 is sufficient. These checks do not change cookies or authentication.

**Rollback or proxy ownership.** Removing the new max age restores legacy behaviour, which can re-enable an old positive duration. To retire HSTS, first serve explicit zero as above. To delegate HSTS entirely to the TLS endpoint, disable the legacy setting with `security.hsts.max_age=0`, remove the production max age and configure a single header at the proxy. This also covers direct Swoole TLS without verifiable transport metadata. Application or upstream headers remain the responsibility of their owners.

## Production CORS

The policy applies at the configured dispatcher’s CORS check. It is independent of the browser security header switches. With no opt-in, all profiles keep the historical `cors.enabled`, `cors.headers`, `cors.wildcard.credentials`, OPTIONS and cache behaviour. Legacy ignores the new settings. Audit checks a proposed policy alongside existing CORS settings, logs fixed identifiers and keeps HTTP unchanged. Only production enforces the selection.

Use extra Config keys under `security.cors.production.` or nonempty environment overrides under `PSFS_SECURITY_CORS_PRODUCTION_` with the uppercase suffix. Environment overrides win per key. A sample for a single API consumer follows.

```sh
export PSFS_SECURITY_PROFILE=production
export PSFS_SECURITY_CORS_PRODUCTION_ENABLED=true
export PSFS_SECURITY_CORS_PRODUCTION_ORIGINS=https://app.example.org
export PSFS_SECURITY_CORS_PRODUCTION_METHODS='GET, HEAD, PUT'
export PSFS_SECURITY_CORS_PRODUCTION_ALLOW_HEADERS='Authorization, Content-Type, X-Trace'
export PSFS_SECURITY_CORS_PRODUCTION_EXPOSE_HEADERS='X-Count, Filename'
export PSFS_SECURITY_CORS_PRODUCTION_CREDENTIALS=false
export PSFS_SECURITY_CORS_PRODUCTION_MAX_AGE=60
```

| Config suffix | Default | Accepted values |
|---|---|---|
| `enabled` | false | Boolean, 1 or 0, or exact strings `true`, `false`, `1`, `0`. Empty or null selects historical behaviour. Other nonempty inputs select an invalid policy. |
| `origins` | required when enabled | Exact lowercase HTTP(S) origins in browser serialization. Include non-default ports. Use ASCII DNS names, IPv4 or bracketed IPv6. No path, trailing slash, user info, wildcard, pattern or opaque `null` origin. |
| `methods` | GET, HEAD | Uppercase GET, HEAD, POST, PUT, PATCH, DELETE or OPTIONS. Include OPTIONS only to expose ordinary OPTIONS responses. |
| `allow_headers` | empty | Request header names accepted during preflight, compared without regard to case. Include authorization explicitly if needed. |
| `expose_headers` | empty | Additional response header names made readable to scripts. Include Filename if clients read the download header. |
| `credentials` | false | Same boolean forms as enabled. True permits credentialed browser access for every listed origin. Cookie attributes and authentication are independent. |
| `max_age` | omitted | Integer seconds from 0 to 86400 or its unsigned decimal string without leading zeros. Browsers can cap or cache permissions. |

Use comma-separated strings for lists, up to 4096 printable ASCII characters each. Use alphanumeric header names with optional hyphens or underscores after the first character. Core rejects control characters, empty elements and wildcards. A single invalid option disables all grants in the active policy, even when legacy CORS allows every origin.

An OPTIONS request with both Origin and Access-Control-Request-Method is a preflight. Core ends it with 204 when the origin, method and every requested header are allowed, otherwise 403. Ordinary requests, including other OPTIONS, continue routing with their business status and body. Core grants read access only for listed origin and method pairs. Browsers enforce the request header list during preflight. CORS cannot replace authorization or CSRF protection. See the [Fetch standard](https://fetch.spec.whatwg.org/#http-cors-protocol).

Core merges Vary by Origin even for missing or denied origins, adding the request method and request headers selectors on OPTIONS. Active policy excludes Access-Control-* from Core response cache writes and replay. Existing body cache keys and cookies are unchanged. Keep personalized content out of shared caches. Direct PHP headers, later middleware, proxies, setup routes, requests rejected before dispatch and Swoole static or UI proxy responses outside the dispatcher require separate review. Use one CORS owner. Preserve Vary at the edge and reject duplicate request headers there if the server would combine or discard them. Worker decisions are per request. Follow the [Swoole concurrency guidance](hardening-switches.md) for shared globals.

1. Inventory clients, origins, verbs, request headers and download consumers. Stage the settings under `audit` in a test deployment. Switching an existing production worker to audit would also change diagnostic exposure.
2. Enable production on a canary, reload workers and invalidate caches. Test allowed and denied browser requests, cache hits, ordinary OPTIONS and redirects. Start with credentials disabled and a short preflight lifetime.
3. To roll back, set `PSFS_SECURITY_CORS_PRODUCTION_ENABLED=false`, keep production selected, reload workers and purge cached responses. Review historical wildcard and credential settings first. Browser preflight grants can persist until expiry.

The overrides apply to normal HTML, JSON and error output. Redirects, downloads, cache hits and Swoole responses including static GET and HEAD receive only explicitly selected additions. Existing cached headers can take precedence, so purge caches when changing policies. Only the strict policy discards cached HSTS and recomputes it for the current transport. Legacy cache replay is unchanged. CORS preflight retains its own response. Application output outside Core, web server static files and upstream headers added later need independent configuration.

## Diagnostic redaction and field audit

Core filters diagnostic copies for every role, including administrators. This is always active. It covers the Core logger and direct `addLog()`, its stream and remote Syslog outputs, direct Slack notifications, Inspector checkpoints, profiling JSON, Core error views and `pre()`. The filter runs after HTTP log context is added. Direct Syslog socket records also pass through it.

- The replacement is `***`. Matching covers common credential, cookie, session, token, authorization, hash and key names, including dotted configuration keys. Free text handling covers labelled assignments, common authentication headers, URL credentials, known query parameters, Slack webhook URLs and recognizable token formats. Unlabelled values, arbitrary encodings and application-specific names can escape detection. A match can also hide a harmless field.
- Diagnostic copies stop at 12 levels or 2,048 items per structure. Strings over 64 KiB are masked. Exceptions omit arguments. Object inspection uses public properties without invoking application serializers.
- Core logs response sizes and cURL option identifiers instead of response bodies and option values. The generic API query diagnostic reports byte length. The dispatcher disables native display of PHP errors. Keep debug and profiling off in production unless explicitly required.
- These controls apply to Core diagnostics. Application loggers, upstream server logs, native errors before bootstrap, raw service call information, business responses, stored configuration and existing logs require separate controls. Never deliberately log a secret.

### Optional classification

The audit is **off by default**. Set `PSFS_SECURITY_AUDIT_FIELDS=1` in the PHP service environment, or supply `"security.audit.fields": true` through normal configuration. An explicit environment value takes precedence. Reload long-running workers using the normal release procedure.

Look for `Sensitive field audit` at NOTICE on `security.audit`. The usual logger destinations and thresholds apply. The event skips automatic HTTP context, Slack and profiling. It carries a fixed source and counts only, without field names, values, request URI or incoming tracking header. Ordinary logger metadata such as time and generated record UID remain.

| Source | Observation point |
|---|---|
| `config` | Core configuration initialization and successful saves |
| `api.input` | Generic API query and body hydration |
| `api.output` | Generic API JSON data after DTO conversion, before encoding |

Counts group matching field occurrences under `credential`, `state` (cookies and sessions), `authentication` and `key_material`. Repeated rows can contribute more than once. The first matching category wins. Inspection stops below a matching key. A scan that reaches the depth or item budget (12 levels, 4,096 entries) reports `truncated`. Empty scans produce no event. A logging failure does not block the operation.

Classification observes arrays and public object properties. It does not evaluate arbitrary custom serializers, JSONP, custom controller output or database schemas. It does not enforce property permissions, rewrite API data, save additional configuration or migrate secrets.

Start on one instance and check event volume and category counts. To stop the audit, set `PSFS_SECURITY_AUDIT_FIELDS=0` or remove the opt-in setting and reload the affected workers. Diagnostic filtering remains active. A rollback of the code requires no database or configuration migration and restores the previous diagnostic behaviour.

## API property policy audit (5.1)

This opt-in simulation evaluates top-level Propel properties at the generic API boundary. It never grants or denies access. Existing authorization, validation, model hydration, transactions, response fields and status codes remain in effect. Keep application access controls in place.

Start with one resource on one instance. Add flat Config keys using the existing extra settings mechanism. For a model with domain `CLIENT` and API `Test`, a sample policy is

```json
{
  "security.api.policy.mode": "audit",
  "security.api.policy.client.test.read": "Id, Number",
  "security.api.policy.client.test.create": "Number, Summary, Type",
  "security.api.policy.client.test.update": "Summary"
}
```

Alternatively, set `PSFS_SECURITY_API_POLICY_MODE=audit` for the PHP service. A nonempty environment setting overrides the Config mode. Only the exact value `audit` activates observations. Missing, empty or unknown effective modes, including `enforce`, are silent. Neither `PSFS_SECURITY_PROFILE=production` nor `PSFS_SECURITY_AUDIT_FIELDS=1` enables this audit. Reload persistent workers after changes.

Rules use `security.api.policy.<domain>.<api>.<operation>` with lowercase values of the API's `getDomain()` and `getApi()`. Each component must be 1–128 ASCII letters, digits, hyphens or underscores. Resources sharing the same pair share rules. There are no wildcard or cross-module defaults. An absent or null operation rule emits nothing. Use comma-separated column names or a JSON list of strings. An empty JSON list simulates no allowed columns. An empty string, malformed list or unknown or ambiguous rule entry marks the entire rule invalid. Use up to 4096 bytes of CSV or 4096 list entries with at most 512 bytes per name.

| Rule | Observation |
|---|---|
| `read` | List `__fields` selection when present, list and single model results, and returned rows from create, update and bulk |
| `create` | Submitted POST body keys, including bulk rows before capacity checks or retries |
| `update` | Submitted PUT body keys before lookup and hydration |

Core resolves PHP names, camel case, database names and qualified column names against the base TableMap without case sensitivity. A policy decision describes the submitted or returned key. It does not assert that a client was authorized or that a write succeeded. Field selection and returned properties are measured separately. Additional columns, translations and relation names without an unambiguous base column, and numeric keys, are counted as unmapped. Nested objects, serializers, filters, DELETE, cached responses bypassing CRUD, and custom handlers that replace these methods are outside this phase.

Look for `API property policy audit` at NOTICE on `security.api.policy`. Adjust the channel with `PSFS_LOG_LEVEL_SECURITY_API_POLICY` or `log.level.security.api.policy`. Each event has a fixed action and source, counters and a stable resource identifier (first 16 hexadecimal characters of SHA-256 of lowercase `domain.api`). This identifier can be correlated with known resource names. No field names, policy contents, values, URL, actor or HTTP tracking data are attached. The channel skips profiling and Slack. Normal logging destinations and general metadata still apply.

- `allowed` and `would_deny` count mapped occurrences inside and outside the simulated allowlist. Review `unmapped` and `unsupported_rows` separately. A list or bulk operation produces an aggregate per observation point.
- `invalid_policy` or `metadata_unavailable` means a decision could not be calculated. A row and its keys share a budget of 4096 visits per event. `truncated` indicates a partial count. A non-string or oversized selection (over 4096 bytes) reports `unsupported_selection`. Diagnostic failures never block an API call.
- Compare event volume, writes and responses before expanding the rollout. Set `PSFS_SECURITY_API_POLICY_MODE=legacy` and reload workers to stop immediately, even when Config selects audit. No schema, secret or client migration is required.

## Gates and contracts

- Run the local gates as described in [Operations playbook, security gates](../operations.md#23-run-security-gates-locally).
- Contracts and findings live in [`security/contracts`](../../security/contracts).
- Related validation rules: [DTO validation engine](../dto-validation.md).

<!-- nav:start -->
---

← Previous: [Code structure and quality](../code-structure.md) · Next: [Security policy](../../SECURITY.md) →
<!-- nav:end -->
