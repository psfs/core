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

## Security profiles (4.2)

**Upgrade notice for 4.1 deployments using `production`** — Core now suppresses public diagnostics automatically. Choose `audit` before upgrading to keep the previous reporting behaviour while checking clients. Select the profile in the PHP process environment. Core reads `PSFS_SECURITY_PROFILE` directly and trims surrounding whitespace. Use the lowercase names below. A configuration file entry or request parameter cannot select a profile.

| Environment | Result |
|---|---|
| Unset, empty, unrecognized or `legacy` | Existing behaviour, no profile warnings |
| `PSFS_SECURITY_PROFILE=audit` | Report settings to review |
| `PSFS_SECURITY_PROFILE=production` | Suppress Core diagnostics in HTTP responses and report remaining configuration concerns |

Apply the environment to the PHP service and reload persistent workers through the normal release procedure. To roll back, remove the variable or set `PSFS_SECURITY_PROFILE=legacy` and reload the affected workers. There is no migration. The separate `PSFS_SECURITY_AUDIT_FIELDS` switch and always-on diagnostic redaction are independent of this choice.

### Production output

Core omits its `X-PSFS-DEBUG-*` headers, template variables `__DEBUG__` and `__profiling__`, Inspector JSON additions, exception traces and web `pre()` output. JSON lists remain lists. A client reading the generated `profiling` field must tolerate its absence. Application fields with these names remain intact. Plain CLI debugging remains available. Swoole requests follow web policy.

Core keeps public response data, validation messages, module input errors and redacted 4xx `ApiException` messages. Treat those API messages as public. Never put SQL or internal paths in them. Unexpected exceptions use a public fallback and mutation failures retain the operation message. Valid HTTP status codes and the existing zero fallback are preserved. An invalid nonzero exception code such as SQLSTATE 23000 becomes HTTP 500 in production. Internal debug settings, Inspector collection, filtered logging, Twig options, caches, CORS, authentication and cookies are unchanged.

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
| `api_unconfigured_access`, `api_query_credentials`, `api_unbounded_lists` | Review the compatibility switches for missing API secrets, query tokens and unbounded pagination. |
| `login_throttle_disabled` | Check the administrative login throttle switch. |
| `tls_peer_verification`, `tls_host_verification` | Check the configured cURL peer and host verification defaults. Individual service options are outside this review. |

Checks run at configuration initialization, after successful configuration saves and during dispatcher initialization, including refreshed worker configurations. Only newly observed findings are grouped into a warning per configuration instance. A resolved finding can recur. A new instance, including a new PHP request without worker reuse, starts a fresh review. The in-memory tracker keeps only fixed identifiers and allows old configurations to be released.

Checks follow Core's existing type conversions and compatibility flag overrides. They do not inspect external infrastructure or prove that a route is reachable. No warning can also mean the channel is filtered or unavailable. The review itself is observational. Production omits the first three public diagnostic warnings because Core blocks those outputs. The PHP setting and remaining checks are evaluated independently.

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

## Gates and contracts

- Run the local gates as described in [Operations playbook, security gates](../operations.md#23-run-security-gates-locally).
- Contracts and findings live in [`security/contracts`](../../security/contracts).
- Related validation rules: [DTO validation engine](../dto-validation.md).

<!-- nav:start -->
---

← Previous: [Code structure and quality](../code-structure.md) · Next: [Security policy](../../SECURITY.md) →
<!-- nav:end -->
