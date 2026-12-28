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
