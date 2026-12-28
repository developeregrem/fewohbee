# AGENTS.md — Working on FewohBee

Project conventions for AI coding agents and human contributors. **Read this file before your
first change**, then follow the surrounding code. Security, data integrity, translations and the
frontend toolchain are firm requirements. Architecture and style guidance allow proportionate,
well-reasoned choices; explain meaningful departures without turning routine work into an approval
process (§15).

Keep machine-specific setup in untracked local notes such as `AGENTS.local.md` or `CLAUDE.md`,
not here.

## 1. What this project is

FewohBee is an open-source property management system for small and medium-sized guesthouses,
pensions and hotels: reservations, guest data, invoicing, correspondence, statistics, cash book
and calendar sync.

Build for hoteliers, not developers or accountants. Use plain-language labels, sensible defaults
and existing UI patterns. Derive or hide internal details where possible. Self-hosted operators
may have no ops team to recover from a failed update.

## 2. Tech stack

| Area | Choice |
|---|---|
| Language / framework | PHP 8.4.1+, Symfony 8.2 |
| Persistence | Doctrine ORM 3.x, MySQL / MariaDB, Doctrine Migrations |
| UI | Twig, AssetMapper, Stimulus, Turbo, Bootstrap 5.3 (Materia) |
| PDF / e-invoicing | mPDF, `horstoeko/zugferd` |
| Storage | Flysystem, local + S3 via `oneup/flysystem-bundle` |
| Auth | Symfony Security, WebAuthn, API tokens |
| Quality | PHPUnit 13, PHPStan level 6, Rector |

Use `composer.json` and `importmap.php` for dependency details. **Do not introduce npm, a Node
build toolchain, `package.json`, webpack or another bundler.**

## 3. Repository layout

```text
src/Controller/      HTTP entry points
src/Service/         Business logic, grouped by domain
src/Repository/      DQL and QueryBuilder queries
src/Entity/          Doctrine entities; src/GeoEntity/ uses a separate connection (§11)
src/Dto/             Structured data across boundaries
src/Form/            Symfony form types
src/Workflow/        Automation triggers, conditions and actions
src/Notification/    Notification providers
src/Event/           Domain events; subscribers/listeners in their matching directories
src/Security/        Authentication and authorization
src/Mcp/             MCP server for AI assistants: tools, prompts and their security layer
assets/controllers/  Stimulus behaviour; shared JS in assets/js/, CSS in assets/styles/
templates/           Twig templates, mirroring controllers
translations/        Grouped by product area, not translation domain (§8)
migrations/          VersionYYYYMMDDHHMMSS.php
tests/               Unit/, Functional/, Fixtures/; JavaScript/ and Browser/ (§9.3)
config/              Symfony configuration
docs/openapi.yaml    Public API specification
bin/run-tests.sh     Test database reset, migrations, sample data and test execution
```

## 4. Running commands

Commands are written plainly; run them natively or through the environment's container/DDEV
wrapper. Check local notes first. If the execution method is still unclear, ask once and record
the answer in those untracked notes.

```bash
composer install
php bin/console debug:router
php bin/console app:first-run                 # initial setup
php bin/console app:first-run --load-sample-data
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
php bin/console asset-map:compile             # required for production deploys
```

## 5. Core principles

- Inspect comparable code before adding a class or pattern. Extend existing behaviour rather
  than duplicating it. Keep changes focused; propose unrelated large refactors separately.
- Features should serve multiple operators or be optional. Avoid assumptions tied to one property,
  country, tax regime or channel. Use `AppSettingsService` or per-`Subsidiary` settings where
  behaviour varies by installation.
- Prefer the simplest design that fits the existing architecture. Do not introduce a registry,
  interface or configuration option for a variation the feature does not actually need.

Search `src/Service/` before building. Common starting points:

| Need | Existing implementation |
|---|---|
| Availability / pricing | `AvailabilityService`, `PriceService`, `PublicPricingService` |
| Reservations / online booking | `ReservationService`, `OnlineBooking/` |
| Invoices / e-invoicing | `InvoiceService`, `EInvoice/`, `En16931Service`, `XRechnungService` |
| Mail / PDF | `MailService`, `MpdfService` |
| Templates | `TemplatesService`, `TemplateSchemaService`, `TemplatePreview/` |
| Storage | `Storage/`, `FileUploader` |
| Accounting | `BookingJournal/` |

## 6. Architecture

### 6.1 Responsibilities

The usual flow is **Controller → Service → Repository → Doctrine**, with entities and DTOs
carrying state and results.

- **Controllers** resolve input, enforce authorization, delegate and render responses. Business
  rules, pricing and multi-step domain workflows belong in services. Length is a signal to review
  responsibilities, not a line limit; straightforward form/response handling can stay together.
  Shared logic belongs in a service, not a helper on another controller.
- **Services** own business logic. Keep domain services stateless and inject dependencies, normally
  through constructor promotion with `private readonly`.
- **Repositories** own application DQL and QueryBuilder queries. Add a named method when a query
  needs reuse or business meaning. Migration SQL belongs in migrations.
- **Entities** hold state and invariants, without service dependencies or orchestration.
- **DTOs** are useful for structured contracts across boundaries. Prefer readonly DTOs when the
  shape matters; a small local array does not automatically need a new class.

### 6.2 Events and extension points

Use domain events in `src/Event/` for independent reactions to an operation. Direct service calls
are appropriate for steps that belong to that operation. Consider whether new events should also
be available as workflow triggers.

For pluggable behaviour, follow the existing **interface + tagged implementations + registry**
pattern. The workflow engine in `src/Workflow/` is the reference; notification and template preview
providers use the same approach. A fixed choice within one implementation can use ordinary
conditionals or an enum; it does not need a plugin architecture.

When extending workflows, mirror the nearest trigger, condition or action, including its config
schema, translations and tests. Symfony autoconfiguration registers implementations. Keep workflow
seeding idempotent and use `WorkflowLogService::hasBeenProcessed()` to deduplicate time-based work.
Consult the implementations for current field types and registration details.

For in-app messages, consider the existing `create_in_app_notification` workflow action before
adding a provider. Derived notifications reflect live work and disappear when resolved; stored
notifications track read state per user. Badge queries run on every page: use counts and cheap
severity checks, and load items only when the panel opens.

### 6.3 User-authored templates

The editor uses `[[ ]]` for variables, `[% %]` for tags, `data-repeat` / `data-repeat-as` for loops
and `data-if` for conditions. **This syntax is not a security boundary:** `TemplatesService`
converts it to Twig before rendering. Do not assume delimiter replacement prevents arbitrary
Twig execution; review allowed capabilities and input handling when changing rendering.

User-authored template text renders only through `TemplateSandbox` (a dedicated, always-sandboxed
Twig environment), never through the application's Twig environment. To offer a new filter or
function in templates, add its name to the allow list in `TemplateSecurityPolicy`, register its
extension for `TemplateSandbox` in `config/services.yaml` and list it in the wiki
(`Templates.md`). Never expose anything that loads files or templates, calls arbitrary callables
or changes data. Data objects are covered by the policy's read-accessor rule; do not widen it.

For new template data, check `TemplateSchemaService`, the matching provider in
`src/Service/TemplatePreview/`, and autocomplete in `assets/js/template-autocomplete.js`.
The editor lives in `assets/controllers/template_editor_controller.js`. Keep schema, preview and
autocomplete consistent.

## 7. Security

Guest records contain personal data and invoices contain financial records. Security checks are
part of the implementation, not follow-up work.

### 7.1 Authorization and public endpoints

- Declare protected controllers/actions with `#[IsGranted]`. Path rules in
  `config/packages/security.yaml` are an additional safeguard, not a replacement.
- Everything under `/settings` is admin-only. Respect read-only roles; they must never reach
  mutating actions. Use the role hierarchy in `security.yaml` as the source of truth.
- API endpoints additionally require the appropriate scope through `ApiScopeVoter`; extend the
  scope model when an existing scope does not cover the new capability.
- MCP tools (`src/Mcp/Tool/`) are entry points like controllers: validate input, delegate to a
  service, return data. Every tool declares `#[McpRequiresScope]` (enforced centrally by
  `ScopedReferenceHandler`, fail closed) and reports expected failures as `McpToolException`.
  Tool output leaves the installation: pass guest names, contact data and free text through
  `McpDataFilter`. Do not add tools that delete data, send email or other outbound messages,
  change settings or edit templates. Tool names, descriptions and error messages are English
  protocol text for the model (like `docs/openapi.yaml`); MCP UI in the application follows §8.
- Verify that entities loaded by ID are accessible in the current tenant/subsidiary/user context.
- Public booking, availability and iCal endpoints need input validation, rate limits and abuse
  protection (`PublicBookingAbuseProtectionService`). Use unguessable identifiers such as UUIDs
  and check publication flags. Never expose other guests, internal notes or unpublished prices.

### 7.2 Input, output and CSRF

- Bind query parameters; never concatenate user input into SQL or DQL.
- Keep Twig auto-escaping enabled. `|raw` requires server-side sanitization and a comment explaining
  why raw output is necessary.
- HTML that others wrote and that is shown as written (the text of sent e-mails) goes into a
  sandboxed `<iframe srcdoc>` without `allow-scripts` and `allow-same-origin`, never into the page;
  see `templates/Reservations/Correspondence/show_mail.html.twig`.
- Bind input through Symfony forms or explicit DTOs/field mappings; never hydrate an entity from
  `$request->request->all()`.
- Forms use stateless CSRF protection (`config/packages/csrf.yaml`, token ID `submit`). Normal and
  Turbo submissions use `assets/js/csrf_protection.js`. A form sent with `send()` passes
  `data: serializeForm(form)` and `csrfForm: form`; see `assets/controllers/mail_settings_controller.js`.
- Hand-built forms/AJAX mutations without a Symfony form must validate an action-specific token
  with `$this->isCsrfTokenValid(...)`. Do not use the legacy `CSRFProtectionService` in new code.
- Uploads go through `FileUploader` / storage services. Validate MIME type and size; never trust
  the client filename.
- Requests to web addresses that users enter or embed go through `UserUrlNetworkGuard`; operators
  approve internal hosts only via `ICS_FEED_ALLOWLIST`. Create PDFs only with `MpdfService`: its
  `PdfAssetFetcher` never reads local files, so embed server-side images as `data:` URIs instead.
- Read ICS content only through `IcsOccurrenceReader`: it bounds a feed before and while
  sabre/vobject reads it, and keeps rules from Sabre that it cannot evaluate in bounded time.

### 7.3 Credentials, privacy and errors

- Never commit credentials or personal data. Use environment variables / `.env.local`; encrypt
  database-stored secrets using the existing facilities, such as `SmtpPasswordCrypto`.
- Use Symfony Security and `web-auth/webauthn-lib` for authentication. Do not implement custom
  password hashing or authentication; use `hash_equals()` for unavoidable secret comparisons.
- Include new personal-data fields in the GDPR export and keep them out of logs.
- Production responses must not expose stack traces, SQL or internal file paths. Log technical
  details server-side without secrets or guest data; see `ProductionErrorRenderingTest`.
- Consider `EntityChangeLogListener` audit coverage for new security-relevant entities.

## 8. Internationalization

**Application strings, validation messages and enum labels must be complete in German and English
in the same commit**, with matching key sets. Release notes use the separate workflow in §11a.

- Translation files are YAML only, named `<domain>.<locale>.yaml`. Directories under
  `translations/` group product areas; the **filename** defines the domain: `messages.de.yaml` uses
  `messages`, `Housekeeping.de.yaml` uses `Housekeeping`. Pass an explicit domain only when its
  filename requires it. Keep the German file in the structure and key order of the English one.
- English is the source language for community translations on the translation platform (Weblate).
  Other locales arrive from there as pull requests: do not edit those files by hand; change the
  English source instead. One exception: when you remove or rename an English key, delete it from
  the other locales in the same commit. Weblate's "Cleanup translation files" add-on removes such
  keys only once the change has reached `master`, and the key check below fails until they are
  gone. Missing strings fall back to English (`translator.fallbacks`). A language is offered only
  once it is listed in `framework.enabled_locales`.
- `tests/Unit/Localization/TranslationFilesTest.php` checks the German/English key sets, that other
  locales only translate English keys, and that every translation keeps the placeholders.
- Use lowercase, dot-separated keys describing meaning, such as `workflow.flash.created`.
- Use placeholders instead of concatenated fragments. Handle plural forms, e.g.
  `"{1}eine Nacht|]1,Inf[%count% Nächte"`; render variants server-side for JavaScript consumers.
- Format dates, numbers and currencies through Twig/Intl helpers.
- German is the primary language. New German text uses informal **du**; do not rewrite unrelated
  existing text merely to change its tone.

## 9. Testing and static analysis

Choose tests for the behaviour and risk of the change. Business logic needs unit coverage; HTTP,
authorization and persistence changes need functional coverage. Use both when both are affected.
Documentation-only edits and simple presentational changes do not require artificial tests.
Bug fixes need a regression test at the layer that would have caught the bug.

### 9.1 Unit tests

Use `tests/Unit/`, without a database and normally without booting the kernel. Prefer `createStub()`;
use `createMock()` when verifying interactions with `expects()`.

```bash
php bin/phpunit tests/Unit
```

### 9.2 Functional tests

**Always use the wrapper** for `tests/Functional/`; it resets the database, runs migrations and
seeds sample data before PHPUnit. Do not run functional tests directly against an unprepared database.

```bash
APP_ENV=test bin/run-tests.sh                                  # everything: PHPUnit, JavaScript, browser
APP_ENV=test bin/run-tests.sh tests/Functional/InvoiceTest.php  # PHPUnit only, one file
```

Agents may run these commands without asking again. Verify `APP_ENV=test`: the wrapper accepts an
environment override and **drops the selected database**. Never use development or production, and
never run two wrappers concurrently. Allow enough time for setup and execution to finish.

### 9.3 JavaScript and browser tests

Both run on Node.js alone, without packages or a build: `node:test`, and for the browser tests a
headless Chromium driven over the DevTools protocol (`tests/Browser/support/`).

- `tests/JavaScript/*.test.mjs` test pure logic of controllers and modules (Node.js 22+). They
  need no database: `bin/run-tests.sh --js`.
- `tests/Browser/*.test.mjs` use the app like a person, signed in as the test admin on the prepared
  test database: clicks, drags, dialogs, the colour scheme. `bin/run-tests.sh --browser` resets
  the database, starts the app on a free port and runs them (or the files given); they need
  Node.js 22+ and Chromium or Chrome (on the PATH or `CHROME_BIN`). A failed test leaves a
  screenshot in `var/browser-tests/`, the server's log is `var/log/browser-tests-server.log`.
- The full run (`bin/run-tests.sh` without arguments) runs both after PHPUnit and skips a stage
  with a notice when its tools are missing.

Add a browser test for interaction that only exists in the browser (pointer and touch handling,
dialogs, views a controller builds) and before restructuring a controller. Write them with
`uiTest()`, which also fails on JavaScript errors of the page; find elements by stable markup
(ids, `data-*` attributes, Stimulus actions), not by visible text or layout classes; and leave
nothing behind that other tests would see (settings changed by a test are changed back).

### 9.4 Test conventions and checks

- Use final test classes with `TestCase`, `WebTestCase` or `KernelTestCase` as appropriate.
- Name tests by behaviour, follow arrange–act–assert and cover meaningful failure paths,
  especially denied access and invalid input.
- Find elements by what they are, never by a Bootstrap class or an icon: ids, `name`, `data-*`,
  `role` and `aria-*` (`[aria-current="page"]`, `[aria-expanded="false"]`), a field's error by its
  id (`#<field id>_error1`), a flash message by its type (`[data-flash="warning"]`). Only where
  nothing of that exists, name the element with `data-test="…"` in the template.
- Run affected checks; broaden the suite when shared behaviour or migration changes warrant it.
  Report skipped or unavailable checks and remaining limitations.
- PHPStan runs at level 6. Analyse changed PHP files and add no new findings:

  ```bash
  vendor/bin/phpstan analyse --memory-limit=1G src/Service/FooService.php tests/Unit/FooServiceTest.php
  ```

  Existing findings on the target branch are not introduced by your change. Do not suppress real
  problems with `@phpstan-ignore`; keep unrelated cleanup separate.

## 10. Code style and documentation

- Use `declare(strict_types=1);`, PSR-12 formatting and PSR-4 autoloading (`App\` → `src/`).
- Type parameters, returns and properties. Use generics/array shapes where needed for PHPStan;
  reserve `mixed` for genuinely open contracts.
- Prefer constructor promotion and `private readonly` dependencies, `final` classes unless
  extension is intended, and enums for closed value sets.
- Preserve existing license headers and follow neighbouring files for new ones.
- Write comments and docblocks in English. Explain a class's responsibility when its name and
  interface do not make it clear; self-explanatory classes do not need boilerplate comments.
- Document non-obvious method contracts: business/legal rules, hidden side effects, date
  boundaries, units, meaningful null/empty results and relevant exceptions. Add type annotations
  for structured results. Trivial accessors and obvious framework methods need no prose docblock.
- Comment the reasoning behind complex logic or workarounds, not each instruction. Keep comments
  accurate when behaviour changes.

## 11. Database and migrations

- Ship schema changes through Doctrine migrations in `migrations/`. Generate with
  `doctrine:migrations:diff` where appropriate, then review and edit the SQL.
- **Never modify or delete a released migration.** Fix released behaviour with a new migration.
- During development of an unreleased version, consolidate related changes into existing
  migration files instead of adding a file for every small adjustment. Check the last release tag,
  dependencies and execution order first. Keep an existing filename and remove redundant files.
  Separate substantial data conversions or migrations with distinct rollback guards when useful.
- Consolidation must preserve the resulting schema and data from the last release. Check both
  fresh installation and upgrade paths, including rollback. Already-migrated development databases
  need explicit reconciliation; editing a migration does not execute it again. Never silently reset
  a development database to accommodate a rewritten migration.
- Protect live data: use defaults/nullability that keep existing rows valid, consider table locks,
  and document deliberate destructive changes. Provide a working `down()` where safe; explicitly
  refuse a rollback that would discard data the old schema cannot represent.
- Geo entities live in `src/GeoEntity/` on the separate `geo` connection. Their namespace must not
  start with `App\Entity`, because Doctrine matches mapping prefixes. The connection falls back
  to `DATABASE_URL` when `GEO_DATABASE_URL` is unset.

## 11a. Release notes

- Write concise German notes in `docs/release-notes/<version>.de.md`, preserving upgrade steps
  and user-visible changes. Do not repeat the version in the body. Optional YAML front matter
  can set `date: YYYY-MM-DD`.
- English is generated by the release-notes translation workflow on release pull requests.
  **Do not manually create or update the English file unless explicitly requested.** Both locales
  must be present and reviewed before release; the application has a locale fallback.
- Update `version` in `config/services.yaml` with the release notes. It is exposed as `app_version`;
  the version, both note filenames and release tag must agree.
- `.github/workflows/release-notes-translate.yml` defines translation triggers;
  `.github/workflows/release.yml` builds and validates the GitHub release from these files.
  Do not maintain a separate release body in the GitHub editor.
- New versions appear in the notification bell, without an automatic popup. Opening and closing
  the notes records `users.last_seen_version`.

## 12. Frontend

This section holds the rules. How a building block works is documented where it lives (the head
of each component, controller and stylesheet) and shown in the styleguide at `/_styleguide`
(debug only, both schemes of every theme). A new page starts from the model page of its kind:

- a list with pages, search and rows that open: guests (`templates/Customers/index.html.twig`);
- a list on one page, filtered in the browser: templates (`templates/Templates/index.html.twig`);
- a page with several topics and one form over them: `templates/Settings/AppSettings/index.html.twig`;
- a day paged with arrows and swipes: housekeeping (`templates/Operations/Housekeeping/index.html.twig`).

JavaScript:

- Add dependencies with `php bin/console importmap:require <package>` (AssetMapper, no build).
- Behaviour lives in Stimulus controllers, not inline scripts. Listeners on `document` or
  `window` are added in `connect()` and removed in `disconnect()`, never guarded by a flag on
  `document`: Turbo keeps the document across visits. What an instance needs (a debounced
  search, its targets) is set up in every `connect()`, never behind a once-per-page guard: after
  "back" a new instance connects on the page restored. Turbo's link prefetch stays off
  (`base.html.twig`): many GET routes remember state in the session.
- Content from the server opens in the shared dialog: `click->remote-dialog#open` with
  `data-url`, `data-title` and optionally `data-modal-size`, or `openDialog()` from
  `assets/js/dialog.js` where code acts on the loaded content; never load into
  `#modal-content-ajax` by hand. The loaded content brings its own controllers.
- A dialog whose content loads anew (a change saved, a row deleted, back from a dialog of its
  own) keeps what the user chose in it, such as a mode or the open tab, until it closes: as a
  property of `#modal-content-ajax`, restored in `connect()` of the content and dropped on
  `hidden.bs.modal` (example: `editInvoice()` in `invoices_controller.js`).
- A form sent without leaving the page uses `ajax-form` (`ajax_form_controller.js`); the server
  answers with the form again, with `feedback.html.twig` for a refusal, or with nothing once saved.
- HTTP calls use `assets/js/http.js` (`send()`, `request()`), not a raw `fetch`; pass an
  `AbortSignal` where a newer request makes an older one pointless.
- Tooltips (`data-bs-toggle="tooltip"`) need no code (`assets/js/tooltips.js`). Deletions are
  confirmed with the delete popover (`data-popover="delete"`), never `confirm()`.
- A controller that grows large hands whole areas to modules under `assets/js/<area>/`, which
  attach their listeners with an `AbortSignal` (e.g. `assets/js/reservations/`).

Styles and themes:

- Stylesheets are layered in `assets/styles/` in the order `assets/app.js` imports them; a new
  area gets its own file in `views/`. Production deploys need `asset-map:compile`.
- Never write a colour, radius, shadow or font outside a theme file: use the tokens (`--feb-*`)
  or Bootstrap's variables, which follow them. A theme sets token values only, never markup or
  selectors (`assets/styles/tokens.css`, `App\Service\Theme\ThemeRegistry`).
- Every page works in the light and the dark scheme of every theme, on a phone, a tablet and a
  desktop.

Building blocks and patterns:

- Stay close to standard Bootstrap (grid, utilities, `list-group`, responsive `d-*`) and the Twig
  components in `templates/components/`; use a component rather than writing its markup, and
  add CSS only when neither can express the result. A new component covers a pattern that
  recurs on several pages, has no logic beyond presentation and goes into the styleguide.
- Inside a component's content, blocks pulled in with `{% use %}` / `block()` and macros
  imported by the page are not reachable: write such markup out (`card data-card` instead of
  `<twig:DataCard>`).
- Alike actions look alike: actions in a row are icons without a frame (`<twig:IconButton>`:
  `pen`, `copy`, `trash-alt` in `text-danger`; on/off `<twig:ActiveToggle>`); `btn-secondary`
  for labelled secondary actions and cancel, `btn-primary` for the one main action,
  `btn-outline-danger` for a labelled delete in a dialog footer or page header. Muted text is
  `text-body-secondary`.
- Colours chosen by the operator (status, origin, calendar) are shown only with
  `<twig:StatusBadge>` or `<twig:ColorDot>`, never as a text colour.
- On phones the interface feels like an app (the model pages show how):
  - where entries are created, `<twig:AddButton>`: the round button on touch screens;
  - where a view pages through a sequence, a sideways swipe pages too (`swipe-nav`,
    `<twig:Pager>`, `<twig:DatePager>`, `'swipe_nav': true` on the paginator), next to visible
    arrows;
  - stacked lists (`data-table-stack`) rather than tables that scroll sideways; where the name
    opens a row, the whole row opens (`row-link`);
  - filters and the period sit in a `.page-toolbar` below the page header.
- The brand's honeycomb (`honeycomb.css`) appears only where FewohBee itself greets someone or
  shows something new (login, setup checklist, release notes dialog): never on working pages,
  empty lists or the guest pages.
- A page names itself in the `page_title` block. Navigation entries are in
  `templates/layout/_app_nav.html.twig`; a new settings page goes into the settings overview
  (`templates/Settings/index.html.twig`), not into the navigation.
- A page with several topics shows each as a `section.card` headed by `<twig:SectionHeader>`;
  one form over several cards ends with `<twig:SaveBar>`, and such a page has no round add button.
- Forms are rendered through the form theme `templates/form/fewohbee_bootstrap_5_layout.html.twig`;
  forms written by hand use its grid (`col-sm-4 col-form-label text-sm-end` + `col-sm`) and mark
  required fields with " *".
- The guest pages (online booking, online check-in) have their own layouts and stylesheets under
  `public/resources/` and are not part of this system.

## 13. Before reporting completion

Check the parts relevant to the change and report any gaps:

- Existing architecture and services reused; scope stays focused and useful across installations.
- Applicable security, privacy and translation requirements met.
- Affected behaviour verified at the appropriate test layer; no new PHPStan findings.
- Non-obvious behaviour documented; migrations and upgrade/rollback paths reviewed when affected.
- User/developer documentation and `docs/openapi.yaml` updated when behaviour or contracts change.

## 14. Scope boundaries

Do not commit runtime-generated artifacts, environment files containing secrets, dumps, personal
data or local setup notes. Avoid unrelated refactors and cleanup in a feature change.

## 15. When you are unsure

For routine implementation choices, follow existing patterns and use judgment. State consequential
assumptions and explain why a departure from a guideline fits the task.

Ask before proceeding when an unresolved choice materially changes the data model, security model,
public interface or risks existing data beyond the agreed scope. **Do not ask again for a change
already explicitly requested or approved.** If the requested outcome is clear and the remaining
choice is ordinary implementation detail, proceed and make the result reviewable.
