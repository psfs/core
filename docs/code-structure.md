<!-- breadcrumb:start -->
[Home](./README.md) › [Reference](./README.md#reference) › Code structure and quality
<!-- breadcrumb:end -->

# Code structure and quality

Scrutinizer rates every class from its cyclomatic complexity (the sum over its methods) and every method from its own. The
core keeps the rating by splitting a class into traits that each own one responsibility, instead of growing one class
with every feature or compatibility switch.

## Rules

- A class stays under roughly 40 points of complexity (rating A) and a method under 10. Above 52 the class drops to C, from 60
  to F; a method drops to C from 12.
- Reduce complexity by extracting named methods and traits. Closures are not used to hide complexity.
- Every trait is covered by its own test: a small anonymous class that uses the trait and exposes the private methods
  (`tests/base/type/trait/`, `tests/runtime/swoole/StaticAssetTraitsTest.php`,
  `tests/services/migration/PhinxRenderTraitsTest.php`, `tests/base/extension/TranslationTraitsTest.php`).
- A trait declares what the class using it must provide: `abstract` methods for the collaborators and the shared properties
  redeclared identically. A constant owned by the class is read with `static::`; a constant of the trait itself is a
  `private static` method, because Scrutinizer does not resolve constants inside traits.
- Splitting a class never changes its public API, its configuration keys or its behaviour: the compatibility switches of
  [Hardening and compatibility switches](./security/hardening-switches.md) keep working.

## Traits by class

| Class | Traits | Responsibility |
|---|---|---|
| `FileJobQueue` | `FileQueueOffsetTrait`, `FileQueueRewriteTrait` | Offset mode (`queue.file.offset`) and the legacy rewriting mode |
| `ParallelQueueRunner` | `ParallelWorkersTrait` | Spawn and supervise the worker processes |
| `ModulesTrait` (router) | `ModuleAutoloadersCacheTrait`, `RoutingFingerprintTrait`, `RouteDiscoveryTrait` | External module autoloaders, routing fingerprint, discovery of routes |
| `RouterCacheFlowTrait` | `RouteMatchingTrait` | Matching a path against the routing table (`router.match.indexed`) |
| `Cache` | `CacheMemoTrait`, `CacheFormatTrait`, `CacheResponseTrait` | Memoized state files (`cache.read.memoize`), encodings, response cache |
| `AuthHelper` | `AuthSignedTokenTrait`, `AuthJwtTrait` | Signed PSFS tokens and the admin cookie token, bearer JWT |
| `AdminWhitelistHelper` | `IpAddressTrait`, `ForwardedClientIpTrait` | Packed IPs and CIDR ranges, client address behind proxies |
| `ApiTrait` | `ApiBulkTrait`, `ApiPrimaryKeyTrait` | Bulk insert (`api.bulk.commit_every`), primary key lookup |
| `Security` | `AdminAuthenticationTrait`, `AdminRolesTrait`, `SessionIdentityTrait` | Admin authentication, roles, identity stored in the session |
| `SecurityHelper` | `ApiTokenTrait` | Signed and legacy tokens of the AuthApi clients |
| `ResponseCookieHelper` | `SetCookieParserTrait`, `SetCookieRenderTrait` | Reading and writing `Set-Cookie` lines |
| `SwooleStaticAssetServer` | `StaticAssetPathTrait`, `StaticAssetResponseTrait` | Which static files are served, how they are written to the response |
| `UiDevelopmentProxyResolver` | `UpstreamOriginTrait` | Validation of the development upstream |
| `AdminFrontendUsersController` | `AdminUserApiTrait` | Validation and persistence steps of the admin users API |
| `AdminPasswordPolicy` | `AdminPasswordRulesTrait`, `AdminPasswordChangeTrait` | Password quality and expiration, password change |
| `SystemTrait` | `LastPhpErrorTrait` | Last PHP, json, preg and DateTime error reported at shutdown |
| `PropelDiffToPhinxMigrationGenerator` | `PhinxExportTrait`, `PhinxTableRenderTrait`, `PhinxColumnDiffTrait`, `PhinxIndexDiffTrait`, `PhinxDatabaseDiffTrait` | Value export, table and column operations, column and primary key changes, index and foreign key changes, table level changes |
| `FormSecurityTrait` | `FormCsrfStorageTrait`, `FormCsrfSubmissionTrait` | Session storage and format of the CSRF tokens, checking the submitted token pair |
| `CustomTranslateExtension` | `TranslationCatalogTrait`, `TranslationLoadTrait` | Reading the catalogs (`i18n.catalog.in_session`), loading the translations of the locale |

The traits live next to the others of their area under `src/base/types/traits/` (`Queue`, `Router`, `Cache`, `Helper`,
`Security`, `Api`, `Admin`, `Form`), `src/base/extension/traits/`, `src/services/migration/traits/` and
`src/runtime/swoole/traits/`.

## Checking a change

<!-- validated -->
```sh
docker exec psfs-php-1 php vendor/bin/phpunit tests/base/type/trait
docker exec psfs-php-1 php vendor/bin/phpunit
```

Run the full suite on PHP 8.3 before opening a pull request (see [PHP compatibility](./php-compatibility.md)).

<!-- nav:start -->
---

← Previous: [PHP compatibility](./php-compatibility.md) · Next: [Security overview](./security/README.md) →
<!-- nav:end -->
