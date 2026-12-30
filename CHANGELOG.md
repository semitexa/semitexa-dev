# Changelog

Changes to `semitexa/dev` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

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
