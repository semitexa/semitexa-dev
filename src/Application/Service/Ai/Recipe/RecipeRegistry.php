<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Recipe;

/**
 * Static catalog of canonical task patterns. Phase 2 ships ~10 recipes covering
 * the most common operations agents perform on a Semitexa codebase. Add a
 * recipe by appending to {@see self::recipes()} — no new file is required.
 */
final class RecipeRegistry
{
    /** For a class the container builds: how its test gets one, without a method or a constructor made for the test. */
    private const TESTED_BY = ['testing.container-managed' => 'createWithDependencies('];
    private const RECORDS = ['orm.persistence' => 'use OrmBackedStore;'];
    private const GUESTS = ['authorization.protected-page' => '#[AsProtectedPayload('];
    /** What migrate_or_upgrade and document_or_explain are asked with. */
    private const OTHER_WORK = ['migrate', 'upgrade', 'port', 'bump', 'document', 'explain', 'describe'];
    private const WORDS = ['locale.translations' => "<h1>{{ trans('"];

    /** @var list<Recipe>|null */
    private static ?array $cache = null;

    /**
     * @return list<Recipe>
     */
    public static function all(): array
    {
        return self::$cache ??= self::recipes();
    }

    public static function find(string $id): ?Recipe
    {
        foreach (self::all() as $recipe) {
            if ($recipe->id === $id) {
                return $recipe;
            }
        }
        return null;
    }

    /**
     * @return list<Recipe>
     */
    private static function recipes(): array
    {
        return [
            new Recipe(
                id: 'refactor_existing_code',
                label: 'Refactor existing code',
                summary: 'Restructure, rename, split, or consolidate code that already exists. No new endpoint, no generator.',
                keywords: ['refactor', 'restructure', 'reorganize', 'cleanup', 'simplify', 'split', 'consolidate', 'inline', 'extract', 'move', 'untangle', 'dedupe', 'deduplicate', 'decouple'],
                verbs: ['refactor', 'restructure', 'reorganize', 'clean', 'simplify', 'split', 'consolidate', 'inline', 'extract', 'move', 'dedupe'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'medium',
            ),
            new Recipe(
                id: 'debug_investigate',
                label: 'Debug or investigate a problem',
                summary: 'Diagnose failing behavior, trace a bug, or understand why something works the way it does. Use ai:ask, logs:app, and ai:review-graph:impact before editing.',
                // "fix" lives here as well as on fix_template_text: it was only
                // there, so "fix the 500 error on /login" was routed to editing
                // template copy. A template fix still wins on its own nouns —
                // which is why vague words (wrong, issue, problem) and 404 (also
                // "add a 404 page") are not failure nouns here.
                keywords: ['debug', 'diagnose', 'bug', 'broken', 'failing', 'error', 'trace', 'investigate', 'why', 'reproduce', 'crash', 'hang', 'leak', 'regression', 'exception', 'fatal', 'fail', 'failure', '500'],
                verbs: ['debug', 'diagnose', 'investigate', 'trace', 'reproduce', 'find', 'understand', 'analyze', 'fix', 'repair', 'resolve'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'audit_codebase',
                label: 'Audit or review a slice of the codebase',
                summary: 'Read-only assessment of an area — security, quality, conventions, deprecations. Produces findings, not code.',
                keywords: ['audit', 'review', 'assess', 'inventory', 'survey', 'inspect', 'check', 'evaluate', 'sweep'],
                verbs: ['audit', 'review', 'assess', 'inventory', 'survey', 'inspect', 'evaluate'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'migrate_or_upgrade',
                label: 'Migrate or upgrade',
                summary: 'Schema migration, framework/package bump, API version move, or mass rewrite behind a new contract.',
                keywords: ['migrate', 'migration', 'upgrade', 'bump', 'port', 'rewrite', 'cutover', 'rollout', 'deprecate', 'sunset', 'backfill'],
                verbs: ['migrate', 'upgrade', 'bump', 'port', 'rewrite', 'cutover', 'deprecate'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'high',
            ),
            new Recipe(
                id: 'document_or_explain',
                label: 'Document or explain',
                summary: 'Write or update technical documentation, or explain how something works. Does not produce runtime code.',
                keywords: ['document', 'documentation', 'docs', 'explain', 'write-up', 'describe', 'readme', 'guide', 'tutorial'],
                verbs: ['document', 'explain', 'describe', 'write', 'write-up'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'optimize_performance',
                label: 'Optimize performance or resource usage',
                summary: 'Profile, measure, and reduce latency / memory / CPU / IO. Change must be verified against a baseline.',
                keywords: ['optimize', 'performance', 'perf', 'latency', 'slow', 'fast', 'memory', 'cpu', 'profile', 'benchmark', 'cache', 'throughput'],
                verbs: ['optimize', 'profile', 'measure', 'benchmark', 'speed'],
                read_without: ['profile page', 'profile screen', 'profile form', 'user profile', 'their profile'], // somebody's: no measurement
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'medium',
            ),
            new Recipe(
                id: 'unknown_task',
                label: 'Unknown task type — no recipe matched',
                summary: 'The classifier could not match the description to any known recipe. The next commands name what the framework already has for its words; read it with ai:ask, edit with Edit/Write, verify with ai:verify.',
                keywords: [],
                verbs: [],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'medium',
            ),
            new Recipe(
                id: 'add_authenticated_json_route',
                label: 'Add authenticated JSON route',
                summary: 'Create Payload + Handler + Resource for an auth-required JSON endpoint.',
                keywords: ['json', 'api', 'endpoint', 'route', 'auth', 'authenticated', 'token', 'bearer', 'profile', 'private', 'signed', 'logged'],
                // The sign-in words weigh as verbs: they are what sets this recipe apart from add_json_route.
                verbs: ['add', 'create', 'expose', 'introduce', 'authenticated', 'auth', 'token'],
                generator_chain: ['make:payload', 'make:handler', 'make:resource'],
                context_signals: ['Payload', 'Handler', 'Resource', 'AuthHandler', 'Auth\\'],
                arg_hints: [
                    '--module' => 'Target module (existing module name preferred).',
                    '--name'   => 'Endpoint name in StudlyCase (e.g. GetInvoice).',
                    '--path'   => 'HTTP route path with placeholders (e.g. /billing/invoices/{id}).',
                    '--method' => 'HTTP method (e.g. GET).',
                    '--response' => 'Response class base name for the payload.',
                    '--payload' => 'Payload class base name for the handler.',
                    '--resource' => 'Response class base name for the handler.',
                    '--handle' => 'Render handle for the generated resource.',
                ],
                default_risk: 'low',
                shipped: self::GUESTS + self::TESTED_BY,
            ),
            // tk-task-misses-everyday-tasks: a redirect, a mail and a plain JSON route
            // came back unknown_task, with advice to open an epic for a one-file job.
            new Recipe(
                id: 'add_json_route',
                label: 'Add JSON route',
                summary: 'Create Payload + Handler + Resource for a JSON endpoint anyone may call. '
                    . 'Behind a sign-in or a token, add_authenticated_json_route; for a versioned public API, ai:ask mechanisms --id=api.external.',
                keywords: ['json', 'api', 'endpoint', 'route', 'returns', 'return', 'public', 'health', 'status', 'ping', 'version'],
                verbs: ['add', 'create', 'expose', 'introduce', 'return'],
                generator_chain: ['make:payload', 'make:handler', 'make:resource'],
                // It builds a route anyone may call: a task that asks for a guarded one is never this.
                excluded_by: [
                    'auth', 'authenticated', 'authentication', 'authorization', 'authorized', 'token', 'bearer', 'jwt',
                    'private', 'protected', 'secured', 'restricted', 'internal', 'admin', 'member', 'signed', 'sign in',
                    'logged', 'login', 'session',
                ],
                context_signals: ['Payload', 'Handler', 'Resource'],
                arg_hints: [
                    '--module' => 'Target module (existing module name preferred).',
                    '--name'   => 'Endpoint name in StudlyCase (e.g. GetServerTime).',
                    '--path'   => 'HTTP route path (e.g. /api/time).',
                    '--method' => 'HTTP method (e.g. GET).',
                    '--response' => 'Response class base name for the payload.',
                    '--payload' => 'Payload class base name for the handler.',
                    '--resource' => 'Response class base name for the handler.',
                    '--handle' => 'Render handle for the generated resource.',
                ],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'add_redirect',
                label: 'Add a redirect',
                summary: 'Send a visitor from one path to another: a Payload on the old path whose handler calls '
                    . '$resource->setRedirect(\'/new\', 301), no template. The target is checked (RedirectTarget): '
                    . 'another site falls back to /, so an external target must be one the framework allows.',
                keywords: ['redirect', 'redirects', 'moved', 'old', 'url', 'permanent', 'permanently', '301', '302', 'forward', 'alias'],
                verbs: ['redirect', 'forward'],
                generator_chain: ['make:payload', 'make:handler'],
                context_signals: ['Payload', 'Handler', 'setRedirect'],
                arg_hints: [
                    '--module' => 'Target module (existing module name preferred).',
                    '--name'   => 'Name in StudlyCase (e.g. OldPricingRedirect).',
                    '--path'   => 'The OLD path, the one that redirects.',
                    '--method' => 'HTTP method (e.g. GET).',
                    '--response' => 'Response class base name for the payload.',
                    '--payload' => 'Payload class base name for the handler.',
                    '--resource' => 'Response class base name for the handler.',
                ],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'send_mail',
                label: 'Send an email',
                summary: 'Outbound email through semitexa/mail: SMTP transport, a Twig-rendered body, queue-safe delivery. '
                    . 'Run: ai:ask mechanisms --id=mail.outbound. A message over several channels that honours opt-outs is '
                    . 'a notification: ai:ask mechanisms --id=notifications.send.',
                keywords: ['mail', 'email', 'emails', 'e-mail', 'smtp', 'welcome', 'newsletter', 'inbox', 'attachment', 'confirmation', 'receipt'],
                verbs: ['send', 'mail', 'email'],
                generator_chain: [],
                context_signals: ['Mail', 'Mailer', 'Notification'],
                arg_hints: [],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'add_html_page',
                label: 'Add HTML page',
                summary: 'Scaffold a complete server-rendered page (Payload + Handler + Resource + Twig template).',
                keywords: ['page', 'view', 'twig', 'html', 'template', 'screen'],
                verbs: ['add', 'create', 'build', 'render', 'show', 'display'],
                generator_chain: ['make:page'],
                context_signals: ['Resource\\Response', 'View\\templates', 'HtmlResponse'],
                arg_hints: [
                    '--module' => 'Target module (existing module name preferred).',
                    '--name'   => 'Page name in StudlyCase (e.g. Dashboard).',
                    '--path'   => 'HTTP route path for the page.',
                    '--method' => 'HTTP method; GET when left out.',
                ],
                default_risk: 'low',
                shipped: self::GUESTS + self::WORDS,
            ),
            // ep-bench-rich-ui-findings: "live board that updates by itself" routed to
            // fix_template_text, and agents hand-wrote what these replace. Each summary
            // says where the worked example is, because a recipe cannot hold it.
            new Recipe(
                id: 'add_deferred_region',
                label: 'Add a region that fills in after the page loads',
                summary: 'A slow region must not hold the page back: a deferred slot, no script and no JSON route. '
                    . 'The page shows its skeleton, the slot follows by itself; page data reaches the slot handler as '
                    . '$slot->getRenderContext(). Run: ai:ask mechanisms --id=ssr.deferred',
                keywords: ['slow', 'deferred', 'widget', 'widgets', 'skeleton', 'loading', 'afterwards', 'lazy', 'expensive', 'fills', 'dashboard'],
                verbs: ['widget', 'defer', 'fill', 'stream', 'load'],
                generator_chain: [],
                context_signals: ['Resource\\Slot', 'Handler\\SlotHandler', 'View\\templates'],
                arg_hints: [],
                default_risk: 'medium',
                noun_led: true,
            ),
            new Recipe(
                id: 'add_live_region',
                label: 'Add a region that updates by itself',
                summary: 'Data changing elsewhere shows on every open page: no polling and no setInterval. '
                    . 'Signed-in visitors: a component implementing UiIslandInterface. Public pages: an SSE feed payload. '
                    . 'Run: ai:ask mechanisms --id=ssr.transport',
                keywords: ['live', 'realtime', 'real-time', 'board', 'itself', 'automatically', 'sse', 'push', 'polling', 'reload', 'viewers', 'watch', 'move'],
                verbs: ['live', 'watch', 'push', 'subscribe', 'broadcast'],
                generator_chain: [],
                context_signals: ['Component', 'UiIslandInterface', 'WatchScopes'],
                arg_hints: [],
                default_risk: 'medium',
                noun_led: true,
            ),
            new Recipe(
                id: 'add_data_grid',
                label: 'Add a grid over a table',
                summary: 'Paging, sorting, search and filters run on the server: #[AsCollectionFeed] and platform.grid, no '
                    . 'hand-written table and script. Custom markup: one #[AsComponent] with #[UiUrl] props. '
                    . 'Run: ai:ask mechanisms --id=crud.collection-feed, then ai:ask components --name=platform.grid',
                keywords: ['grid', 'table', 'sort', 'sorting', 'sortable', 'filter', 'filters', 'filtering', 'paging', 'pagination', 'paginated', 'rows', 'bulk'],
                verbs: ['grid', 'paginate'],
                generator_chain: [],
                context_signals: ['Payload\\Request', 'CollectionFeed', 'Component'],
                arg_hints: [],
                default_risk: 'medium',
                noun_led: true,
            ),
            new Recipe(
                id: 'add_wizard_form',
                label: 'Add a multi-step form',
                summary: 'The framework has no wizard: one server component holds the steps, the draft lives in the session, '
                    . 'and each step validates on the server through #[UiOn] handlers. '
                    . 'Run: ai:ask mechanisms --id=ui.event-intent, then ai:ask components --name=platform.form',
                keywords: ['wizard', 'steps', 'step', 'multistep', 'checkout', 'draft', 'guided'],
                // The telling noun weighs like a verb in these four (see noun_led): a general
                // verb such as "build" would take ordinary requests away from add_service.
                verbs: ['guide', 'wizard', 'multistep'],
                generator_chain: [],
                context_signals: ['Component', 'View\\templates'],
                arg_hints: [],
                default_risk: 'medium',
                noun_led: true,
            ),
            // tk-agents-find-shipped-tools: an agent gave a service a bindDependencies() method for its
            // test, and kept its records as JSON in a setting, with a tool shipped for each.
            new Recipe(
                id: 'add_test',
                label: 'Add a test',
                summary: 'Write a PHPUnit test. make:test scaffolds one for a payload and its handler; any other class the '
                    . 'container builds is made in the test with createWithDependencies(). Run it with bin/semitexa test:run.',
                keywords: ['test', 'tests', 'phpunit', 'unit', 'coverage', 'covered', 'assert', 'mock', 'stub', 'fake'],
                verbs: ['test', 'cover'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'low',
                excluded_by: ['fix', 'failing', 'fails', 'flaky', 'broken', 'debug', 'documentation', 'docs', 'readme'],
                shipped: self::TESTED_BY + ['http.client' => '$http = (new FakeHttpClient())'],
                not_for: self::OTHER_WORK,
            ),
            new Recipe(
                id: 'call_http_api',
                label: 'Call an external HTTP API',
                summary: 'Your code asks another service over HTTP: the injected HttpClientInterface, with a timeout and retries, and '
                    . 'FakeHttpClient in the test. A key or token comes from #[Config] and .env, never from the code.',
                keywords: ['http', 'api', 'external', 'client', 'outgoing', 'outbound', 'partner', 'remote', 'rates', 'curl'],
                verbs: ['call', 'fetch', 'consume', 'integrate', 'request'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [],
                default_risk: 'medium',
                excluded_by: ['endpoint', 'route', 'expose', 'documentation', 'docs', 'readme'],
                shipped: ['http.client' => '$this->http->get('] + self::TESTED_BY,
                not_for: self::OTHER_WORK,
            ),
            new Recipe(
                id: 'keep_records',
                label: 'Keep records in the database',
                summary: 'Records that outlive the request: a resource model that declares its table, read and written through '
                    . 'OrmBackedStore; bin/semitexa orm:sync makes the table. A list, form and dialogs over them are '
                    . 'one more declaration: ai:ask mechanisms --id=crud.screen. A setting holds one value, never records.',
                keywords: ['database', 'table', 'tables', 'record', 'records', 'entity', 'entities', 'orm', 'history', 'mysql', 'sqlite', 'persistent'],
                verbs: ['store', 'persist', 'save', 'keep', 'record'],
                generator_chain: [],
                context_signals: ['Db\\MySQL\\Model', 'Db\\MySQL\\Mapper', 'Db\\MySQL\\Repository', 'Domain\\Model'],
                arg_hints: [],
                default_risk: 'medium',
                shipped: self::RECORDS,
                not_for: self::OTHER_WORK,
            ),
            new Recipe(
                id: 'add_event_listener',
                label: 'Add event listener',
                summary: 'Wire a listener for an existing domain event.',
                keywords: ['event', 'listener', 'subscribe', 'react', 'handler', 'domain', 'on'],
                verbs: ['add', 'listen', 'subscribe', 'react', 'handle'],
                generator_chain: ['make:event-listener'],
                context_signals: ['DomainListener', 'Event\\', 'AsEventListener'],
                arg_hints: [
                    '--module' => 'Module that will own the listener.',
                    '--name'   => 'Listener name in StudlyCase.',
                    '--event'  => 'Fully-qualified event class name to subscribe to.',
                    '--execution' => 'Execution mode: Sync, Async, or Queued.',
                ],
                default_risk: 'low',
                shipped: self::TESTED_BY,
            ),
            new Recipe(
                id: 'add_service',
                label: 'Add domain service',
                summary: 'Scaffold a #[AsService] class inside a module.',
                keywords: ['service', 'helper', 'logic', 'domain'],
                verbs: ['add', 'build', 'create', 'extract', 'introduce'],
                generator_chain: ['make:service'],
                context_signals: ['Domain\\Service', 'AsService'],
                arg_hints: [
                    '--module' => 'Module to host the service.',
                    '--name'   => 'Service class name in StudlyCase.',
                ],
                default_risk: 'low',
                shipped: self::TESTED_BY,
            ),
            new Recipe(
                id: 'extract_service_contract',
                label: 'Extract service behind a contract',
                summary: 'Create a contract interface plus an implementation under #[SatisfiesServiceContract].',
                keywords: ['contract', 'interface', 'abstraction', 'extract', 'protocol'],
                verbs: ['extract', 'introduce', 'abstract', 'wrap'],
                generator_chain: ['make:contract'],
                context_signals: ['Domain\\Contract', 'SatisfiesServiceContract'],
                arg_hints: [
                    '--module' => 'Module that owns the contract.',
                    '--name'   => 'Contract base name (Foo → FooInterface + Foo).',
                    '--implementation' => 'Implementation class name.',
                ],
                default_risk: 'medium',
                shipped: self::TESTED_BY,
            ),
            new Recipe(
                id: 'add_cli_command',
                label: 'Add CLI command',
                summary: 'Scaffold a Symfony command marked with #[AsCommand].',
                keywords: ['cli', 'command', 'console', 'bin', 'script'],
                verbs: ['add', 'create', 'expose', 'introduce'],
                generator_chain: ['make:command'],
                context_signals: ['Application\\Console', 'Console\\Command', 'AsCommand'],
                arg_hints: [
                    '--module' => 'Module that will own the command.',
                    '--name'   => 'Command class name (StudlyCase).',
                    '--command-name' => 'Command CLI name (e.g. lint:foo or domain:action).',
                    '--description' => 'Command description.',
                ],
                default_risk: 'low',
                shipped: self::TESTED_BY,
            ),
            new Recipe(
                id: 'add_module',
                label: 'Bootstrap a new module',
                summary: 'Create the standard module directory layout (Application/Domain/Resource/Payload).',
                keywords: ['module', 'bounded', 'package', 'context'],
                verbs: ['add', 'create', 'bootstrap', 'introduce', 'start'],
                generator_chain: ['make:module'],
                context_signals: ['src/modules/'],
                arg_hints: [
                    '--name' => 'Module name in StudlyCase.',
                ],
                default_risk: 'medium',
            ),
            // Before add_payload_field: a field on a FORM reaches every layer
            // (bench-ai-task-misroutes-add-field: 'add a phone field to the contact
            // form' was routed to the payload-only recipe, low confidence).
            new Recipe(
                id: 'add_form_field',
                label: 'Add a field to a form, end to end',
                summary: 'A new input that is stored: the Payload property, setter and validate() rule; the domain model; '
                    . 'the ResourceModel column and its Mapper; the Twig input with its error and old value; '
                    . 'the test that posts it; then orm:sync for the column and ai:verify.',
                keywords: ['form', 'field', 'input', 'column', 'entity', 'stored', 'store', 'persist', 'save', 'saved'],
                verbs: ['add', 'extend', 'capture', 'collect', 'store', 'persist'],
                generator_chain: [],
                context_signals: ['Payload\\Request', 'Db\\MySQL\\Model', 'Db\\MySQL\\Mapper', 'Domain\\Model', 'View\\templates'],
                arg_hints: [
                    '--module' => 'Module hosting the form.',
                    '--name'   => 'The form\'s payload class (no Payload suffix).',
                ],
                default_risk: 'medium',
                shipped: self::RECORDS + ['validation.not-blank' => 'validateNotBlank('] + self::WORDS,
            ),
            new Recipe(
                id: 'add_payload_field',
                label: 'Add a field to an existing payload',
                summary: 'Add a property to an existing Payload DTO and re-run lint to verify the contract is intact.',
                keywords: ['payload', 'field', 'property', 'parameter', 'dto'],
                verbs: ['add', 'extend', 'augment'],
                generator_chain: [],
                context_signals: ['Payload\\Request'],
                arg_hints: [
                    '--module' => 'Module hosting the payload.',
                    '--name'   => 'Payload class to modify (no Payload suffix).',
                ],
                default_risk: 'low',
            ),
            new Recipe(
                id: 'rename_symbol',
                label: 'Rename a class, method, or property',
                summary: 'Rename a symbol and update all callers across the project.',
                keywords: ['rename', 'reword', 'rebrand'],
                verbs: ['rename', 'reword', 'change', 'rebrand'],
                generator_chain: [],
                context_signals: [],
                arg_hints: [
                    '--from' => 'Existing symbol name.',
                    '--to'   => 'Desired symbol name.',
                ],
                default_risk: 'medium',
            ),
            new Recipe(
                id: 'fix_template_text',
                label: 'Fix copy in a Twig template',
                summary: 'Edit Twig markup or copy in a template file. No code changes.',
                // 'error' too: "fix the error in the template" must not tie with
                // debug_investigate and lose on registry order. A real bug still
                // wins there on its own nouns (bug, 500, exception, fail...).
                keywords: ['typo', 'copy', 'text', 'twig', 'template', 'spelling', 'wording', 'error', 'translation', 'translations', 'language'],
                verbs: ['fix', 'change', 'update', 'reword', 'translate'],
                generator_chain: [],
                context_signals: ['View\\templates'],
                arg_hints: [],
                default_risk: 'low',
                shipped: self::WORDS,
            ),
        ];
    }
}
