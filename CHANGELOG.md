# Changelog

Changes to `semitexa/dev` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2027.01.02.0615 — 2027-01-02

### Fixed
- Traces, the Observatory and `ai:invoke` show `[redacted]` for the one-time code of a sign-in through an outside provider: `code` and `state` beside each other, and `code` where it is spent (beside `code_verifier`, `grant_type` or `redirect_uri`). Alone, a `code` or a `state` is shown as before.

## 2027.01.01.1608 — 2027-01-01

### Changed
- The `release-readiness` skill signs the commits and tags of a release with the private GitHub address of the account `gh` is signed in to, not with the address in the machine's git settings. The `review-prep` skill refuses to commit in a Semitexa repository that has no author of its own.

## 2026.12.31.2212 — 2026-12-31

### Added
- The catalogue of capabilities that agents search names `semitexa/essential`, the light project skeleton for a small site: core, ORM and server-rendered pages on SQLite and Redis.
- `ai:verify` says what to do with a report of the new rule `semitexa.cliOnly` (`semitexa/core`): a request that draws a picture, starts a process or builds a class marked `#[CliOnly]` leaves that work to a command.
- `ai:verify` says what to do with a report of the new rule `semitexa.noEval` (`semitexa/core`): `eval()` in a request or in a command.

### Fixed
- On SQLite `ai:verify` ran the tests on the site's own database file. They run on `var/database/semitexa_test.sqlite` now, as `bin/semitexa test:run` does (`DB_TEST_SQLITE_PATH` moves it), and naming the site's own file there is refused.
- The `release-readiness` skill stops a release when a test skipped itself, and prints why. Without Redis or MySQL over a hundred tests skip, and the stage used to pass.

## 2026.12.31.0130 — 2026-12-31

### Added
- The part that takes pictures of a change: each page in light and dark before it and after it, with what differs marked. What only moved down because of something new above it is not marked. The command that runs it comes with a newer `bin/semitexa` from `semitexa/installer`.
- The catalogue of capabilities that agents search names `semitexa/os-apps`, the Apps window of Semitexa OS, so that access to an app is not built again by hand.
- `ai:task` and `ai:context` name what the framework already has for a task, with a line of code to copy and the command that shows the whole example. `ai:task` also knows three more kinds of task: writing a test, calling another service over HTTP, and keeping records in the database.
- `ai:verify` opens a page behind a sign-in as a guest when `CMS_E2E_EMAIL` and `CMS_E2E_PASSWORD` are not set; it was left out without a word before. The check fails when the guest gets the page itself, an error or an empty refusal. When it passes, it says that the change itself was not seen. At most three such pages are opened in one run.
- `ai:verify` fails on a changed page that is public on a path that sounds private, such as `/profile` or `/account`, and gives no reason. Protect it with `#[AsProtectedPayload]`, or say why it is public: `#[AsPublicPayload(…, reason: '…')]`. This needs a `semitexa/authorization` whose `lint:access` has `--path`. `make:page --access=public` asks the same when it makes the page.
- `lint:mechanisms` fails on a list of records kept in one setting: the list is read and written whole, so two requests at once lose a record. Keep them in a table. One object kept in a setting is only remarked on, and nothing fails.
- `lint:css-tokens` has `--path`: for a changed page template with more than 12 fixed `style=""` attributes it says to move them to classes in the module's CSS, where a skin and dark mode reach them. `ai:verify` shows this remark. The check still passes; mails, and styles that print a value, are not counted.

### Changed
- The page check of `ai:verify` fails on a page drawn with any `--ui-*` token that is not set, and says how many there are and the first of them. It asked about `--ui-surface-page` alone before, so a page without a skin passed when it set that one by hand. Link the skin: extend a theme layout, or include `partials/head/base-head.html.twig`.
- `lint:mechanisms` fails when a file it scans cannot be read. It passed over such a file before.

### Fixed
- `ai:verify` said that it had opened a page in light and dark although an account's theme, or one kept by the browser, had shown it in one of them both times. The page is now held in the mode it is checked in. A site with one mode names it in its HTML, `<html data-skin-mode="light">`; the result then says that only this mode was seen.
- Where two routes have one address, as with several tenants, `ai:verify` could open the page of the other route and pass a change that nobody had looked at. It asks which page the router gives there now. A changed page that visitors do not get at its address is reported as not opened, with the reason and, for a tenant without a known domain, the variable to set.
- The page check sent the account of `CMS_E2E_EMAIL` over plain http to any private address, so also to another machine of an office network. Plain http is for this machine and, where the check runs in a container, for its containers' network. **Check** `PLAYWRIGHT_BASE_URL`: a site on another machine needs https now, or its pages behind a sign-in are reported as not checked.

## 2026.12.30.0435 — 2026-12-30

### Added
- `lint:dependencies` fails on a call of a function that the installed polyfill of its extension does not have, such as `mb_strcut()`: on a PHP without that extension the request ends there. Do without the function, ask `function_exists()` in the same file, or add the extension to `require`. The lint reads the Semitexa packages under `packages/`, not an application's modules. Run it on a PHP that has those extensions; without one it stops and says which.

### Changed
- `make:os-app` marks the form and the tool it writes with `#[PartOfApp]`, so a window left open cannot write after the site turned the app off. The generated test checks it. The command asks for newer `core`, `platform-user` and `platform-ui`, and says what to install. **Check** apps you generated before: they are not changed, so add the attribute to their form and tool.
- `ai:verify` gives a whole directory of tests ten minutes; a single test file still has two. A suite of three minutes that passes was stopped on every run, and the check stayed incomplete. A check that is stopped now says after how long.
- `ai:ask mechanisms` says that a Twig extension gets its services with `#[InjectAsReadonly]` alone. `#[AsService]` is needed only for `#[Config]` and `#[InjectAsMutable]`.

### Fixed
- `make:os-app` wrote an app under a name that another app of the project has, such as `Notes` of the OS, and then neither of the two opened. It refuses such a name now, and one whose window would be at another app's address, and names the class that has it. Nothing is written.
- `make:os-app` refuses the names `As` and `PartOf`: the files it would write could not be loaded.
