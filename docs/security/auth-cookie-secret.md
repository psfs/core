<!-- breadcrumb:start -->
[Home](../README.md) › [Security](./README.md) › Admin auth cookie secret
<!-- breadcrumb:end -->

# Admin auth cookie secret

PSFS issues the admin auth cookie as a signed token (AES-256-GCM, key derived from the administrator's password hash and
`auth.cookie.secret`) that holds the user, the expiry and the user agent, never the password. `auth.cookie.store_password=true`
issues the previous format instead, the credentials encrypted with AES-256-GCM. New
cookies use the per-installation setting `auth.cookie.secret`; the cookie name
remains unchanged for compatibility.

## Configure a secret

Generate 32 random bytes as a 64-character hexadecimal string:

```sh
openssl rand -hex 32
```

Add the generated value to the deployment's ignored `config/config.json`:

```json
{
  "auth.cookie.secret": "<64 hexadecimal characters>"
}
```

Use a different value for each installation. All PHP instances serving the
same installation must use the same value. This value is plaintext in the JSON
file; encrypting it with a fixed key shipped in PSFS would not protect it. Keep
the file readable only by the account that runs PHP:

```sh
chmod 600 config/config.json
```

PSFS also creates or tightens the file to mode `0600` whenever it saves the
configuration. Apply the command above to an existing file before relying on
the new secret, since an untouched existing file keeps its current permissions.

If the setting is missing or is not exactly 64 hexadecimal characters, PSFS
does not issue a persistent admin auth cookie and logs a warning. The current
admin session is still established.

The cookie is issued only when the credentials were typed in (the password is known). A call that authenticates with
headers (Basic, the PSFS token or JWT) is checked on every request and gets no cookie: before, it received one holding
the user and an empty password, which could not authenticate anyone.

## Rotate the secret

Replace the value with a newly generated one and restart PHP workers so they
reload the configuration. Cookies encrypted with the previous configured
secret will no longer decrypt and users will need to authenticate again.

For compatibility, PSFS still accepts cookies encrypted with the historical
source key, and the older `ADMIN_ID_TOKEN` key, as read-only fallbacks. Those
fallbacks do not write new cookies. While they remain enabled, rotating
`auth.cookie.secret` alone cannot invalidate a legacy cookie; removing the
fallback requires a separate compatibility decision.

<!-- nav:start -->
---

← Previous: [Security policy](../../SECURITY.md) · Next: [Hardening and compatibility switches](./hardening-switches.md) →
<!-- nav:end -->
