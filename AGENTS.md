# AGENTS Instructions

## Project execution rule

This project must always run with Docker Compose.
The PHP version for execution and validation is **8.3**.

- Start services: `docker compose up -d`
- To run any project command, always use `docker exec <container_name> <command>`

## Examples

- `docker exec <container_name> php -v`
- `docker exec <container_name> php vendor/bin/phpunit`
- `docker exec <container_name> composer test`

## Get the PHP container name

If you do not know the container name:

- `docker compose ps`
- or `docker ps --format '{{.Names}}'`

Avoid running PHP/Composer/Test commands directly on the local host.

## Security and authentication contract (coordination)

- Versioned auth/cookies in **v2** with read-only legacy fallback.
- Fallback removal is only allowed with explicit user approval.
- Expected result for invalid auth: `null/null` and the flow must stop.
- Target cookie settings:
  - `HttpOnly=true`
  - `Secure=true` on HTTPS
  - `SameSite=Lax` or `SameSite=Strict`
  - `Path=/`
  - Coherent `Domain`
  - TTL aligned with the session

## Commit policy

- Do not automatically commit agent changes.
- Wait for explicit human validation before any commit.

<!-- BEGIN PSFS AGENT CONTEXT -->
# PSFS Framework Guidance

These conventions describe application modules under `src/<Module>/`. Do not confuse that module tree with PSFS's own framework source tree.

## Module structure

```text
<Module>/
├── Api/
├── Command/
├── Config/
├── Controller/
├── Doc/
├── DTO/
├── Models/
├── Public/
├── Services/
├── Templates/
└── Test/
```

Use the existing module structure and naming when adding files. Do not create a new layer or put code in a neighboring folder just because another framework does it differently.

## HTTP routes: `Api/` and `Controller/`

Both folders expose HTTP services through PSFS routes. The router discovers PHP classes beneath paths containing `Api` or `Controller` and extracts routes declared on public methods using PSFS route annotations.

- `Api/` is for REST endpoints associated with Propel models. PSFS provides the framework's basic CRUD behavior. Keep model APIs and their generated base classes under this tree.
- `Controller/` is for custom HTTP services. An endpoint here does not need to represent a Propel model or CRUD operation.
- Choose `Api/` when the resource is a REST representation of a Propel model. Choose `Controller/` for a module-specific HTTP operation. Keep reusable domain logic in `Services/`.

## Persistence: `Config/` and `Models/`

- `Config/` contains persistence configuration and schema definitions. The SQL schema is Propel XML and declares database tables, columns, keys, and relationships. When the optional PSFS NoSQL package is used, its JSON schema describes that separate persistence path; follow that package's conventions.
- `Models/` contains Propel-generated data classes. Each model has a model class, a query class, and a table map. Use Propel's query API instead of handwritten SQL when the operation is supported by Propel. Update the source schema and regenerate generated classes; do not hand-edit generated base classes.

## Console commands: `Command/`

Register module-specific commands in `Command/`. These are entry points for work invoked from the console; keep their business rules in `Services/` so the logic remains reusable and independently testable.

## Domain and data exchange: `Services/` and `DTO/`

- `Services/` is the module's domain layer. Place business logic, reusable services, contracts, interfaces, and domain structures here.
- `DTO/` contains data-transfer and API-exchange classes, including DTOs and DAOs under the PSFS module convention. Keep exchange structures out of route classes unless they are specifically part of the route contract.

## Presentation and assets

- `Templates/` contains Twig templates. PSFS uses Twig to render HTML, including web pages and email bodies, and HTML used to produce PDF reports.
- `Public/` contains static module assets such as CSS, JavaScript, images, media, and fonts. Do not put Twig templates or PHP business logic here.

## Tests and documentation

- `Test/` contains tests for the module and its domain. Follow the module's existing test conventions.
- `Doc/` contains module documentation, including business and technical explanations, class diagrams, and other material needed to understand the module.

Before implementing a change, inspect a comparable module and trace the existing PSFS flow for that responsibility. Keep HTTP routing, domain behavior, data exchange, persistence schema, generated models, presentation templates, and static assets in their respective layers.
<!-- END PSFS AGENT CONTEXT -->
