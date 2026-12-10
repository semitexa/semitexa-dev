#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * The backward-compatibility gate of the stability contract.
 *
 * The contract (docs: get-started/stability) promises what is marked `@api`,
 * and a deprecated `@api` part 90 days before it may go. roave/backward-
 * compatibility-check finds every break between two versions, but checks every
 * public symbol and skips only `@internal`: it has no `@api`-only mode. So it
 * runs per package against the package's previous tag, and its breaks are
 * kept only when they touch a symbol that was `@api` at that tag — the class,
 * or the member itself — and are refused unless that symbol had been
 * deprecated at least 90 days before this release.
 *
 * A package with no `@api` at its previous tag promised nothing and is not
 * checked, so the gate costs nothing until a package marks its surface.
 *
 * ## Usage
 *
 *   php release-bc-gate.php [--version=<release version>] [--package=<dir name>]...
 *
 * --package limits the check to those packages; SEMITEXA_BC_TO is what each
 * is compared with instead of HEAD: ai:verify passes `git stash create`, a
 * commit of the working tree that moves no ref (tk-stab-bc-check-gate).
 *
 * RELEASE_ROOT selects the tree; SEMITEXA_AUTOLOAD the autoloader with
 * nikic/php-parser (default RELEASE_ROOT/vendor/autoload.php); SEMITEXA_BC_CHECK
 * the command that runs roave inside a package directory, given
 * `--from=<the tag, readable> --to=HEAD --format=json` (default
 * `vendor/bin/roave-backward-compatibility-check` of RELEASE_ROOT). Prints each
 * break it keeps; exit 1 when one is not allowed, or when a package, a tag or
 * roave's answer could not be read — a gate that cannot check must not pass.
 *
 * Roave finds the old side's classes through composer.json's autoload alone,
 * and through PSR-4 a class declared in another class's file does not exist:
 * one such class at a tag stopped the whole package, @api or not, and a tag
 * cannot change (project-graph 2026.11.19.0527, 20.11). So `--from` is not the
 * tag but a commit of the tag's tree with `"classmap": ["src/"]` added to that
 * autoload (readableFrom()): an object in the package's repository that no ref
 * points to. Only roave reads it; the surface, the comparison, the exemptions
 * and every message are the tag's. `--to` is given as it is, so a class the
 * new side declares outside its PSR-4 file still reads as removed.
 *
 * The one way past an unreadable tag is an exemption the operator decided,
 * declared in release-bc-gate-exemptions.json next to this script
 * (SEMITEXA_BC_EXEMPTIONS another file):
 * `{"<package dir>": {"<tag>": {"reason": "<why>", "error": "<text>"}}}`.
 * It forgives only roave failing to read that package at that tag with the
 * error it names: its console error must contain that text. Any other failure
 * there (the container, composer, a different roave error) fails as before,
 * whatever its exit code; breaks roave does report are judged as always. It names one tag, so it stops
 * applying once the package is released again, and an entry no package used
 * is printed for removal.
 */

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

const WINDOW_DAYS = 90;

$options = getopt('', ['version:', 'package:']);
$onlyPackages = array_values(array_filter((array) ($options['package'] ?? []), 'is_string'));
$to = getenv('SEMITEXA_BC_TO') ?: 'HEAD';
if (str_starts_with($to, '-')) {
    fail("SEMITEXA_BC_TO {$to} is not a git revision.");
}
$version = is_string($options['version'] ?? null) ? $options['version'] : (getenv('RELEASE_VERSION') ?: gmdate('Y.m.d.Hi'));
$releaseRoot = rtrim(getenv('RELEASE_ROOT') ?: '/home/taras/Documents/Projects/semitexa.rls', DIRECTORY_SEPARATOR);
$autoload = getenv('SEMITEXA_AUTOLOAD') ?: $releaseRoot . '/vendor/autoload.php';
$check = getenv('SEMITEXA_BC_CHECK') ?: escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($releaseRoot . '/vendor/bin/roave-backward-compatibility-check');
$exemptions = exemptions(getenv('SEMITEXA_BC_EXEMPTIONS') ?: __DIR__ . '/release-bc-gate-exemptions.json');

if (!is_file($autoload)) {
    fail("No autoloader at {$autoload}: the gate needs nikic/php-parser.");
}
require $autoload;
if (!class_exists(ParserFactory::class)) {
    fail("{$autoload} does not provide nikic/php-parser.");
}
$today = cutDate($version);
if ($today === null) {
    fail("--version {$version} is not a release version (YYYY.MM.DD or YYYY.MM.DD.HHMM).");
}

$packagesDir = $releaseRoot . '/packages';
$packageDirs = is_dir($packagesDir) ? glob($packagesDir . '/*') : false;
if ($packageDirs === false) {
    fail("Cannot list the packages in {$packagesDir}.");
}
// A package asked for that is not there is a check not made, not a pass (review, dev#250).
$present = array_map('basename', array_filter($packageDirs, static fn (string $d): bool => is_dir($d . '/.git')));
$missing = array_diff($onlyPackages, $present);
if ($missing !== []) {
    fail('--package ' . implode(', ', $missing) . ": no such package repository in {$packagesDir}.");
}

$refused = [];
$allowed = [];
$problems = [];
$unchanged = [];
$exempted = [];
$used = [];
foreach ($packageDirs as $packageDir) {
    // No src at HEAD is no reason to skip: an @api package that deleted it broke everything it promised.
    if (!is_dir($packageDir . '/.git') || ($onlyPackages !== [] && !in_array(basename($packageDir), $onlyPackages, true))) {
        continue;
    }
    $tag = previousTag($packageDir, $version, $problems);
    if ($tag === null) {
        continue;
    }
    $surface = surfaceAt($packageDir, $tag, $problems);
    if ($surface === []) {
        continue; // nothing promised at that tag
    }
    if (sourceUnchanged($packageDir, $tag, $to, $problems)) {
        // Nothing to compare, so nothing can have broken: roave is not run,
        // and a tag it cannot read (core 2026.10.31.0849 declares ThemeValue
        // in ThemeLayer.php) does not fail a cut that did not touch the code.
        $unchanged[] = basename($packageDir) . ": no source change since {$tag}";
        continue;
    }
    $from = readableFrom($packageDir, $tag, $problems);
    if ($from === null) {
        continue; // recorded: roave is not asked about a side it would misread
    }
    $unchecked = null;
    $descriptions = breaks($packageDir, $from, $check, $problems, $unchecked, $to);
    if ($descriptions === null) {
        $exemption = $exemptions[basename($packageDir)][$tag] ?? null;
        // Compared without whitespace: the console wraps roave's message at
        // its width, mid-word ("…\\Tenant\\Lay" / "er\\ThemeValue" in the clone).
        if ($exemption !== null && str_contains(unspaced((string) $unchecked), unspaced($exemption['error']))) {
            $used[basename($packageDir)][$tag] = true;
            $exempted[] = basename($packageDir) . " (since {$tag}): {$unchecked} — exempt: {$exemption['reason']}";
        } else {
            $problems[] = basename($packageDir) . ': ' . $unchecked
                . ($exemption !== null ? " (the exemption for this tag covers only \"{$exemption['error']}\")" : '');
        }
        continue;
    }
    foreach ($descriptions as $description) {
        // By reference: what shippedIn() cannot read must reach the exit code.
        $verdict = judge($description, $surface, $today, static function (string $key) use ($packageDir, $tag, &$problems): array {
            return shippedIn($packageDir, $key, $tag, $problems);
        }, symbolsAt($packageDir, $tag, $problems)['parents']);
        if ($verdict === null) {
            continue; // not on the @api surface
        }
        [$allowedBreak, $why] = $verdict;
        $line = basename($packageDir) . " (since {$tag}): {$description} — {$why}";
        if ($allowedBreak) {
            $allowed[] = $line;
        } else {
            $refused[] = $line;
        }
    }
}

foreach ($unchanged as $line) {
    echo "[SAME] {$line}\n";
}
foreach ($exempted as $line) {
    echo "[EXEMPT] {$line}\n";
}
foreach ($exemptions as $package => $tags) {
    foreach (array_keys($tags) as $tag) {
        if (!isset($used[$package][$tag])) {
            echo "[UNUSED EXEMPTION] {$package} at {$tag}: nothing needed it; remove it from the exemptions\n";
        }
    }
}
foreach ($allowed as $line) {
    echo "[ALLOWED] {$line}\n";
}
foreach ($refused as $line) {
    echo "[BREAK] {$line}\n";
}
foreach ($problems as $line) {
    fwrite(STDERR, "[UNCHECKED] {$line}\n");
}
if ($refused === [] && $problems === []) {
    echo $allowed === [] ? "No break on the @api surface.\n" : count($allowed) . " break(s), each deprecated long enough.\n";
    exit(0);
}
exit(1);

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/** The date a release version is cut on, or null. */
function cutDate(string $version): ?\DateTimeImmutable
{
    if (preg_match('/^(\d{4}\.\d{2}\.\d{2})(?:\.\d{4})?(?:-beta)?$/', $version, $m) !== 1) {
        return null;
    }
    $date = \DateTimeImmutable::createFromFormat('!Y.m.d', $m[1], new \DateTimeZone('UTC'));

    return $date !== false && $date->format('Y.m.d') === $m[1] ? $date : null;
}

/**
 * git in $dir, stderr dropped, with this process's environment less git's
 * repository-location variables (see withoutRepositoryLocation()): run from a
 * hook, an inherited GIT_DIR read the tags and files of another repository.
 * The output as exec() gave it: lines without their trailing whitespace.
 *
 * @param list<string> $arguments
 * @param-out int $status
 */
function git(string $dir, array $arguments, ?int &$status = null): string
{
    $status = 1;
    $process = proc_open(
        ['git', '-C', $dir, '-c', 'core.quotePath=false', ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        withoutRepositoryLocation(getenv()),
    );
    if (!is_resource($process)) {
        return '';
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);

    return implode("\n", array_map('rtrim', explode("\n", rtrim($output))));
}

/**
 * git with an environment and standard input, which the plumbing of
 * readableFrom() needs and git() cannot give. $said is what it printed to stderr.
 *
 * @param list<string> $arguments
 * @param array<string, string> $env added to this process's own
 * @param-out int $status
 * @param-out string $said
 */
function gitWith(string $dir, array $arguments, array $env, string $stdin, ?int &$status = null, ?string &$said = null): string
{
    $status = 1;
    $said = '';
    $process = proc_open(
        ['git', '-C', $dir, '-c', 'core.quotePath=false', ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env + withoutRepositoryLocation(getenv()),
    );
    if (!is_resource($process)) {
        $said = 'git could not be started';

        return '';
    }
    // Small on both sides (a composer.json in, an object name out): no pipe fills.
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    $said = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    return trim($output);
}

/**
 * This process's environment without git's repository-location variables. Set
 * by a hook or a caller's own git, GIT_DIR or GIT_OBJECT_DIRECTORY sends
 * `git -C <package>` to another repository or object store: the commit is
 * written where roave, cloning the package, never finds it (review, dev#292).
 *
 * @param array<string, string> $env
 * @return array<string, string>
 */
function withoutRepositoryLocation(array $env): array
{
    foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_COMMON_DIR', 'GIT_INDEX_FILE', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_NAMESPACE', 'GIT_CEILING_DIRECTORIES', 'GIT_DISCOVERY_ACROSS_FILESYSTEM'] as $name) {
        unset($env[$name]);
    }

    return $env;
}

/**
 * What roave is given as `--from` for $tag: a commit of the tag's tree whose
 * composer.json autoload also has `"classmap": ["src/"]`, so that every class
 * the tag declares under src is found, whatever file it is in. The tag itself
 * when its autoload already says so.
 *
 * Built with plumbing that moves no ref and touches neither the index nor the
 * working tree: the commit is an unreferenced object in the package's own
 * repository, which is where roave clones from, also when it runs in a
 * container that sees the repository through a mount. Its author, committer
 * and dates are fixed: it works where no git user is configured, and the same
 * tag gives the same commit every time.
 *
 * Null when it could not be built, and then recorded: roave is not run on the
 * bare tag instead, because what it fails on there is not about the package.
 *
 * @param list<string> $problems
 */
function readableFrom(string $packageDir, string $tag, array &$problems): ?string
{
    $cannot = basename($packageDir) . ": {$tag} could not be made readable for roave";
    $raw = git($packageDir, ['show', $tag . ':composer.json'], $shown);
    // As objects: read as arrays, an empty `{}` would be written back as `[]`.
    $composer = $shown === 0 ? json_decode($raw) : null;
    if (!$composer instanceof \stdClass) {
        $problems[] = "{$cannot}: its composer.json is not a JSON object";

        return null;
    }
    $autoload = $composer->autoload ?? new \stdClass();
    if ($autoload === []) {
        $autoload = new \stdClass();
    }
    $classmap = $autoload instanceof \stdClass ? ($autoload->classmap ?? []) : null;
    if (!$autoload instanceof \stdClass || !is_array($classmap)) {
        $problems[] = "{$cannot}: the autoload of its composer.json is not what composer reads";

        return null;
    }
    if (in_array('src/', $classmap, true) || in_array('src', $classmap, true)) {
        return $tag;
    }
    $autoload->classmap = [...array_values($classmap), 'src/'];
    $composer->autoload = $autoload;
    $json = json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $index = tempnam(sys_get_temp_dir(), 'semitexa-bc-index-');
    if ($json === false || $index === false) {
        $problems[] = "{$cannot}: " . ($json === false ? 'its composer.json could not be written again' : 'no temporary file for a git index');

        return null;
    }
    // git reads an empty file as a broken index: it gets the name only.
    @unlink($index);
    $env = [
        'GIT_INDEX_FILE' => $index,
        'GIT_AUTHOR_NAME' => 'Semitexa BC gate',
        'GIT_AUTHOR_EMAIL' => 'bc-gate@semitexa.invalid',
        'GIT_AUTHOR_DATE' => '2000-01-01T00:00:00Z',
        'GIT_COMMITTER_NAME' => 'Semitexa BC gate',
        'GIT_COMMITTER_EMAIL' => 'bc-gate@semitexa.invalid',
        'GIT_COMMITTER_DATE' => '2000-01-01T00:00:00Z',
    ];
    $object = '/^[0-9a-f]{40,64}$/';
    $step = 'hash-object';
    $commit = null;
    $blob = gitWith($packageDir, ['hash-object', '-w', '--stdin'], $env, $json . "\n", $status, $said);
    if ($status === 0 && preg_match($object, $blob) === 1) {
        $step = 'read-tree';
        gitWith($packageDir, ['read-tree', $tag], $env, '', $status, $said);
    }
    if ($status === 0 && $step === 'read-tree') {
        $step = 'update-index';
        gitWith($packageDir, ['update-index', '--add', '--cacheinfo', '100644,' . $blob . ',composer.json'], $env, '', $status, $said);
    }
    if ($status === 0 && $step === 'update-index') {
        $step = 'write-tree';
        $tree = gitWith($packageDir, ['write-tree'], $env, '', $status, $said);
        if ($status === 0 && preg_match($object, $tree) === 1) {
            $step = 'commit-tree';
            $made = gitWith($packageDir, ['commit-tree', $tree, '-p', $tag . '^{commit}', '-m', "{$tag} with src/ as a classmap, for the BC gate to read"], $env, '', $status, $said);
            $commit = $status === 0 && preg_match($object, $made) === 1 ? $made : null;
        }
    }
    @unlink($index);
    @unlink($index . '.lock');
    if ($commit === null) {
        $problems[] = "{$cannot}: git {$step} failed" . ($said === '' ? '' : " ({$said})");
    }

    return $commit;
}

/**
 * Whether src and composer.json's autoload are exactly as they were at $tag:
 * the only things a class's API can come from. A comparison git cannot make
 * is recorded and counts as changed, so roave still runs.
 *
 * @param list<string> $problems
 */
function sourceUnchanged(string $packageDir, string $tag, string $to, array &$problems): bool
{
    git($packageDir, ['diff', '--quiet', $tag, $to, '--', 'src'], $status);
    if ($status === 1) {
        return false;
    }
    if ($status !== 0) {
        $problems[] = basename($packageDir) . ": src could not be compared with {$tag}";

        return false;
    }
    $before = json_decode(git($packageDir, ['show', $tag . ':composer.json'], $shown), true);
    $now = json_decode(git($packageDir, ['show', $to . ':composer.json'], $current), true);
    if ($shown !== 0 || $current !== 0 || !is_array($before) || !is_array($now)) {
        return false;
    }

    return ($before['autoload'] ?? null) === ($now['autoload'] ?? null);
}

/**
 * The newest release tag before this one; null when there is none, or when the
 * listing failed (then recorded).
 *
 * @param list<string> $problems
 */
function previousTag(string $packageDir, string $version, array &$problems): ?string
{
    $out = git($packageDir, ['tag', '--sort=-creatordate', '--list', '20*'], $status);
    if ($status !== 0) {
        $problems[] = basename($packageDir) . ': its tags could not be listed';

        return null;
    }
    foreach (array_map('trim', explode("\n", $out)) as $tag) {
        if ($tag !== '' && $tag !== $version) {
            return $tag;
        }
    }

    return null;
}

/**
 * What was promised at $tag: every class-like marked @api, and every member of
 * one that is public or marked itself (a promoted property too), each with the
 * date its deprecation gives, or null when it was not deprecated.
 *
 * @param list<string> $problems
 * @return array<string, string|null> "Class" or "Class::member" => deprecation date written, or null
 */
function surfaceAt(string $packageDir, string $tag, array &$problems): array
{
    // Cheap first: a tag without one @api in src promised nothing.
    git($packageDir, ['grep', '-q', '-e', '@api', $tag, '--', 'src'], $grep);
    if ($grep === 1) {
        return [];
    }
    if ($grep !== 0) {
        $problems[] = basename($packageDir) . ": its sources at {$tag} could not be searched";

        return [];
    }
    $symbols = symbolsAt($packageDir, $tag, $problems);
    $surface = [];
    foreach ($symbols['api'] as $key) {
        $surface[$key] = $symbols['deprecated'][$key] ?? null;
    }

    return $surface;
}

/**
 * Every class-like and member in src at $tag: which are on the @api surface,
 * and which are deprecated (a member of a deprecated class is), with the date
 * written. Read once per tag.
 *
 * @param list<string> $problems
 * @return array{api: list<string>, deprecated: array<string, string>, parents: array<string, string>}
 */
function symbolsAt(string $packageDir, string $tag, array &$problems): array
{
    /** @var array<string, array{api: list<string>, deprecated: array<string, string>, parents: array<string, string>}> $cache */
    static $cache = [];
    if (isset($cache[$packageDir . '@' . $tag])) {
        return $cache[$packageDir . '@' . $tag];
    }
    $symbols = ['api' => [], 'deprecated' => [], 'parents' => []];
    $files = git($packageDir, ['ls-tree', '-r', '--name-only', $tag, '--', 'src'], $status);
    if ($status !== 0) {
        $problems[] = basename($packageDir) . ": its sources at {$tag} could not be listed";

        return $symbols;
    }
    foreach (array_filter(explode("\n", $files), static fn (string $f): bool => str_ends_with($f, '.php')) as $file) {
        $source = git($packageDir, ['show', $tag . ':' . $file], $show);
        if ($show !== 0) {
            $problems[] = basename($packageDir) . ": {$file} at {$tag} could not be read";
            continue;
        }
        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        } catch (\PhpParser\Error $e) {
            $problems[] = basename($packageDir) . ": {$file} at {$tag} does not parse ({$e->getMessage()})";
            continue;
        }
        $ast = (new NodeTraverser(new NameResolver()))->traverse($ast);
        foreach ((new NodeFinder())->findInstanceOf($ast, Stmt\ClassLike::class) as $class) {
            if ($class->namespacedName === null) {
                continue;
            }
            $name = $class->namespacedName->toString();
            if ($class instanceof Stmt\Class_ && $class->extends !== null) {
                $symbols['parents'][$name] = $class->extends->toString();
            }
            $classIsApi = hasTag($class->getDocComment(), 'api');
            $classWritten = deprecatedSince($class->getDocComment());
            if ($classIsApi) {
                $symbols['api'][] = $name;
            }
            if ($classWritten !== null) {
                $symbols['deprecated'][$name] = $classWritten;
            }
            foreach (members($class) as [$member, $doc, $public]) {
                $key = $name . '::' . $member;
                if (hasTag($doc, 'api') || ($classIsApi && $public)) {
                    $symbols['api'][] = $key;
                }
                $written = deprecatedSince($doc) ?? $classWritten;
                if ($written !== null) {
                    $symbols['deprecated'][$key] = $written;
                }
            }
        }
    }

    return $cache[$packageDir . '@' . $tag] = $symbols;
}

/**
 * The release that first shipped the deprecation of $key: the earliest tag,
 * by its version's date, at which that very declaration is deprecated. The
 * 90 days count from it, as the contract says; not from the date written in
 * the tag, which could be backdated, and not from another declaration that
 * happens to carry the same line. The previous tag when none is found (the
 * latest the deprecation can have shipped in).
 *
 * @param list<string> $problems
 * @return array{string, \DateTimeImmutable}
 */
function shippedIn(string $packageDir, string $key, string $previousTag, array &$problems): array
{
    $until = cutDate($previousTag);
    $listed = git($packageDir, ['tag', '--list', '20*'], $status);
    if ($status !== 0) {
        $problems[] = basename($packageDir) . ": its tags could not be listed to date the deprecation of {$key}";
    }
    $tags = [];
    foreach ($status === 0 ? array_filter(array_map('trim', explode("\n", $listed))) : [] as $tag) {
        $date = cutDate($tag);
        // By name as well as by day: cutDate() drops the time, so a later tag
        // of the same day (this release's own, say) would otherwise end the run
        // the comparison is about (review, semitexa-dev#269). Tag names are
        // dated, so they sort as the cuts did.
        if ($date !== null && $until !== null && $date <= $until && strcmp($tag, $previousTag) <= 0) {
            $tags[$tag] = $date;
        }
    }
    uksort($tags, static fn (string $a, string $b): int => [$tags[$a], $a] <=> [$tags[$b], $b]);
    // The start of the deprecation that is in force: the earliest tag of the
    // last unbroken run. A member removed, or undeprecated, and brought back
    // later was promised again from its return (tk-bc-gate-reintroduced-member).
    $since = null;
    foreach ($tags as $tag => $date) {
        if (isset(symbolsAt($packageDir, $tag, $problems)['deprecated'][$key])) {
            $since ??= [$tag, $date];
        } else {
            $since = null;
        }
    }

    return $since ?? [$previousTag, $until ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))];
}

/**
 * @return list<array{string, ?Doc, bool}> member name, docblock, public
 */
function members(Stmt\ClassLike $class): array
{
    $members = [];
    foreach ($class->stmts as $stmt) {
        if ($stmt instanceof Stmt\ClassMethod) {
            $members[] = [$stmt->name->toString(), $stmt->getDocComment(), $stmt->isPublic()];
            foreach ($stmt->params as $param) {
                if ($param->isPromoted() && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $members[] = ['$' . $param->var->name, $param->getDocComment(), $param->isPublic()];
                }
            }
        } elseif ($stmt instanceof Stmt\ClassConst) {
            foreach ($stmt->consts as $const) {
                $members[] = [$const->name->toString(), $stmt->getDocComment(), $stmt->isPublic()];
            }
        } elseif ($stmt instanceof Stmt\Property) {
            foreach ($stmt->props as $property) {
                $members[] = ['$' . $property->name->toString(), $stmt->getDocComment(), $stmt->isPublic()];
            }
        } elseif ($stmt instanceof Stmt\EnumCase) {
            $members[] = [$stmt->name->toString(), $stmt->getDocComment(), true];
        }
    }

    return $members;
}

/**
 * Why roave stopped, from its stderr: the console's error block (the lines
 * after "In <File>.php line <n>:", up to the usage line that follows a blank
 * one), or else the last line. Composer's install log comes before it.
 *
 * @param list<string> $lines
 */
function whatRoaveSaid(array $lines): string
{
    $lines = array_map('trim', $lines);
    $block = [];
    foreach ($lines as $i => $line) {
        if (preg_match('/^In \S+ line \d+:$/', $line) === 1) {
            $block = [];
            for ($j = $i + 1; $j < count($lines); $j++) {
                if ($lines[$j] === '' && $block !== []) {
                    break;
                }
                if ($lines[$j] !== '') {
                    $block[] = $lines[$j];
                }
            }
        }
    }
    if ($block !== []) {
        return implode(' ', $block);
    }
    $nonEmpty = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));

    return $nonEmpty === [] ? '' : $nonEmpty[count($nonEmpty) - 1];
}

function unspaced(string $text): string
{
    return (string) preg_replace('/\s+/', '', $text);
}

/**
 * The operator's exemptions: package dir => tag => [reason, error]. No file is none; a
 * file that does not read as that shape fails, rather than exempting nothing
 * or something nobody wrote.
 *
 * @return array<string, array<string, array{reason: string, error: string}>>
 */
function exemptions(string $file): array
{
    if (!file_exists($file)) {
        return [];
    }
    $raw = file_get_contents($file);
    // An object, not a list: `[]` decodes to the same empty array as `{}`.
    $decoded = is_string($raw) && json_decode($raw) instanceof \stdClass ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        fail("{$file} is not a JSON object of exemptions.");
    }
    foreach ($decoded as $package => $tags) {
        if (!is_string($package) || !is_array($tags) || $tags === []) {
            fail("{$file}: \"{$package}\" must map tags to reasons.");
        }
        foreach ($tags as $tag => $exemption) {
            if (!is_string($tag) || !is_array($exemption)
                || !is_string($exemption['reason'] ?? null) || trim($exemption['reason']) === ''
                || !is_string($exemption['error'] ?? null) || trim($exemption['error']) === '') {
                fail("{$file}: {$package} at {$tag} needs the reason it is exempt and the error roave gives there.");
            }
        }
    }

    /** @var array<string, array<string, array{reason: string, error: string}>> $decoded */
    return $decoded;
}

/**
 * Roave's breaks for one package since $from (its previous tag as
 * readableFrom() gives it), as their descriptions; null when roave did not
 * check it, and $unchecked says how (the caller decides whether an exemption
 * covers that).
 *
 * @param list<string> $problems
 * @return list<string>|null
 */
function breaks(string $packageDir, string $from, string $check, array &$problems, ?string &$unchecked = null, string $to = 'HEAD'): ?array
{
    $unchecked = null;
    // stderr kept apart, so its last line can say why roave stopped.
    $errors = tempnam(sys_get_temp_dir(), 'semitexa-bc-');
    if ($errors === false) {
        $problems[] = basename($packageDir) . ': no temporary file for what roave prints to stderr';

        return [];
    }
    // roave installs the tag's dependencies only to READ them (no scripts, no
    // autoloader, nothing runs), so an advisory against a version the old tag
    // required must not stop it: with blocking on, every predis 2 that core's
    // previous tag needs was refused and the gate gave no verdict (10.12).
    // The release's own composer-audit gate is untouched by this.
    $command = 'cd ' . escapeshellarg($packageDir) . ' && COMPOSER_POLICY_ADVISORIES_BLOCK=0 ' . $check . ' --from=' . escapeshellarg($from) . ' --to=' . escapeshellarg($to) . ' --format=json 2>' . escapeshellarg($errors);
    $output = [];
    exec($command, $output, $status);
    $said = whatRoaveSaid(file($errors) ?: []);
    @unlink($errors);
    $said = $said === '' ? '' : ': ' . $said;
    // 0: no break; 3: breaks found. Anything else is roave failing to check.
    // The report is the last line that reads as JSON: roave checks out the
    // old tag with composer, which prints "No security vulnerability
    // advisories found." to stdout first, and the whole output never decoded.
    $report = null;
    foreach (array_reverse($output) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $report = $decoded;
            break;
        }
    }
    if (in_array($status, [125, 126, 127], true)) {
        // The shell or docker could not run the checker at all: not roave
        // failing to read a tag, so no exemption may cover it.
        $problems[] = basename($packageDir) . ": the checker could not be run (exit {$status}){$said}";

        return [];
    }
    if (!in_array($status, [0, 3], true)) {
        $unchecked = "roave did not check it (exit {$status}){$said}";

        return null;
    }
    if (!is_array($report) || !is_array($report['errors'] ?? null)) {
        // Roave did check (0 or 3) and its answer is unreadable: not a tag it
        // could not read, so no exemption covers it.
        $problems[] = basename($packageDir) . ": roave checked it (exit {$status}), but its report could not be read";

        return [];
    }
    if ($status === 3 && $report['errors'] === []) {
        // "Breaks found", and none listed: nothing here can be judged.
        $problems[] = basename($packageDir) . ': roave said it found breaks and listed none';

        return [];
    }
    $descriptions = [];
    foreach ($report['errors'] as $i => $error) {
        if (!is_array($error) || !is_string($error['description'] ?? null) || trim($error['description']) === '') {
            // A break it cannot read is not a break it can clear.
            $problems[] = basename($packageDir) . ": roave reported break #{$i} without a description";
            continue;
        }
        $descriptions[] = $error['description'];
    }

    // Once each: with src/ read through PSR-4 and through the classmap of
    // readableFrom(), roave lists every class of the old side, and so every
    // break, twice.
    return array_values(array_unique($descriptions));
}

/**
 * Whether one break touches the promised surface, and if so whether it may
 * ship: [allowed, why], or null when it touches nothing promised.
 *
 * The break is judged by its subject only: the class before `#` or `::` in
 * roave's description (Class#method(), Class#$property, Class::CONSTANT), or,
 * for a class-level break ("Class X has been deleted", "Method m() was added to
 * interface X"), the surface class it names. A class named only as a type in
 * someone else's signature is not the subject. A class removed whole takes
 * every promised member with it.
 *
 * @param array<string, string|null> $surface
 * @param callable(string): array{string, \DateTimeImmutable} $shippedIn
 * @param array<string, string> $parents class => the class it extends, at the tag
 * @return array{bool, string}|null
 */
function judge(string $description, array $surface, \DateTimeImmutable $today, callable $shippedIn, array $parents = []): ?array
{
    // "An enum expression E::Case is not supported in class C" (or "in method C::m()", review
    // dev#250): roave could not read C, and E is
    // only what it tripped on (13.11: AcceptHeaderResolver over the @api RenderProfile::Json). The
    // subject is C: nothing when C is not promised, a refusal when it is, since it went unchecked.
    // An @api class extending C inherits what went unread (review, dev#250), so it counts as C.
    // Known limit: the "in function" and "in namespace" forms fall through to the enum, which errs
    // towards a refusal.
    if (preg_match('/ is not supported in (?:class|method) ([A-Za-z_\\\\][\w\\\\]*)/', $description, $unread) === 1) {
        // Class names compare as PHP compares them, case-insensitively (review, dev#250).
        $class = strtolower(ltrim($unread[1], '\\'));
        $up = [];
        foreach ($parents as $child => $parent) {
            $up[strtolower($child)] = strtolower(ltrim($parent, '\\'));
        }
        $owners = [$class => true];
        foreach (array_keys($up) as $child) {
            for ($at = $up[$child], $seen = 0; $at !== null && $seen < 64; $at = $up[$at] ?? null, $seen++) {
                if ($at === $class) {
                    $owners[$child] = true;
                    break;
                }
            }
        }
        $promised = array_filter(array_keys($surface), static fn (string $k): bool => isset($owners[strtolower(explode('::', $k, 2)[0])]));

        return $promised === [] ? null : [false, 'roave could not read this @api class, so its promise went unchecked'];
    }
    $classes = [];
    foreach (array_keys($surface) as $key) {
        $classes[explode('::', $key, 2)[0]] = true;
    }
    if (preg_match('/([A-Za-z_\\\\][\w\\\\]*)(?:#(\$?\w+)|::(\w+))/', $description, $m) === 1) {
        $class = ltrim($m[1], '\\');
        $member = ($m[2] ?? '') !== '' ? $m[2] : $m[3];
        if (array_key_exists($class . '::' . $member, $surface)) {
            $keys = [$class . '::' . $member];
        } elseif (array_key_exists($class, $surface)) {
            $keys = [$class];
        } else {
            return null; // the subject is not promised, whatever its signature mentions
        }
        $whole = false;
    } else {
        // The longest name that appears, so App\Clock is not taken for Clock.
        $names = array_keys($classes);
        usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $class = null;
        foreach ($names as $name) {
            if (preg_match('/(?<![\w\\\\])' . preg_quote($name, '/') . '(?![\w\\\\])/', $description) === 1) {
                $class = $name;
                break;
            }
        }
        if ($class === null) {
            return null;
        }
        $members = array_values(array_filter(array_keys($surface), static fn (string $k): bool => str_starts_with($k, $class . '::')));
        // A class deleted takes every promised member with it, a member added after
        // the class was deprecated included; a change to the class itself (a method
        // added to an interface) is the class's alone.
        $deleted = preg_match('/has been deleted|was removed/i', $description) === 1;
        if (!array_key_exists($class, $surface) && !$deleted) {
            return null; // a change to a class that is not promised itself (made final, say) changes no promised member
        }
        $keys = array_key_exists($class, $surface) ? ($deleted ? [$class, ...$members] : [$class]) : $members;
        $whole = $deleted || !array_key_exists($class, $surface);
    }
    $reasons = [];
    foreach ($keys as $key) {
        $written = $surface[$key];
        if ($written === null) {
            // Named only when the break is a whole class taking a promised member with it.
            return [false, ($whole && $key !== $class ? $key . ' ' : '') . '@api and never deprecated'];
        }
        [$in, $shipped] = $shippedIn($key);
        $days = (int) $shipped->diff($today)->format('%r%a');
        if ($days < WINDOW_DAYS) {
            return [false, ($whole && $key !== $class ? $key . ' ' : '') . "@api, deprecated {$written}, shipped in {$in}: only {$days} of " . WINDOW_DAYS . ' days ago'];
        }
        $reasons[] = "deprecated {$written}, shipped in {$in}, {$days} days ago";
    }

    return [true, implode('; ', array_unique($reasons))];
}

/** A tag opens a docblock line up to four spaces in, as semitexa.deprecatedApi reads it; further in is prose. */
function hasTag(?Doc $doc, string $tag): bool
{
    return $doc !== null && preg_match('/^[ \t]*(?:\*[ \t]{0,4}|\/\*\*[ \t]{0,4})@' . $tag . '\b/m', $doc->getText()) === 1;
}

/** The date a @deprecated tag gives ('(no date)' without one), or null without the tag. */
function deprecatedSince(?Doc $doc): ?string
{
    if ($doc === null || preg_match('/^[ \t]*(?:\*[ \t]{0,4}|\/\*\*[ \t]{0,4})@deprecated\b[ \t]*(\S*)/m', $doc->getText(), $m) !== 1) {
        return null;
    }

    return $m[1] !== '' && $m[1] !== '*/' ? $m[1] : '(no date)';
}
