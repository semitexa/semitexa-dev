<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Capability;

/**
 * What an ai:* command answers, for the agent choosing one.
 *
 * `ai:ask capabilities` derives every command's inputs from its definition,
 * but when to use it and what its JSON envelope holds were prose nobody wrote:
 * measured 2026-12-01, 42 of 43 ai entries had both empty, so an agent had to
 * run a command to learn what it returns (tk-ai-commands-declare-outputs).
 *
 * Each entry gives `use_when` and `outputs`: the top-level keys of the
 * command's success envelope (`--json`), each with what it holds. `optional`
 * names the keys that appear only in some runs. `list` marks a command whose
 * JSON is a bare list, not an envelope: its `outputs` are the keys of each
 * item, and every item holds them. `no_json` says why a command prints no
 * JSON at all (interactive, text only, runs until stopped): its `outputs` are
 * empty, and the test holds that it has no JSON option. AiCommandsDeclareOutputsTest
 * runs every declared command and compares the keys, so a declaration cannot
 * drift from the envelope; the commands not declared yet are listed there and
 * the list may only shrink.
 */
final class AiCommandContracts
{
    /**
     * @return array<string, array{use_when: string, outputs: array<string, string>, optional?: list<string>, list?: bool, no_json?: string}>
     */
    public static function all(): array
    {
        return [
            'ai' => [
                'use_when' => 'A person talking to the project in a terminal: an interactive assistant on a local LLM that proposes #[AsAiSkill] skills and runs them once confirmed (`--yes` skips the confirmation, `--dry-run` only shows the plan). An agent calls the skills\' own commands instead.',
                'no_json' => 'Interactive: it holds a conversation, it prints no JSON.',
                'outputs' => [],
            ],
            'ai:agent' => [
                'use_when' => 'Seeing who else works in this project and on which repositories before editing: `list` shows the live agent sessions (--all: ended ones too), the repositories with uncommitted work and who claims them, and recent stack events; `join`, `beat` and `leave` keep this session\'s own entry. The outputs below are those of `list --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.ai-agent/v1',
                    'action' => 'The action run: list',
                    'agents' => 'Each session this project can see: id, agent, intent, repos, task, joined, last beat, live, silent_s, you and elsewhere',
                    'agents_elsewhere' => 'How many sessions work on other projects (counted, not listed)',
                    'activity' => 'The repositories with uncommitted changes: how many files, the last edit, a sample, and the sessions that claim each (readable false when git could not read one)',
                    'stack' => 'The latest five server:start, server:stop and server:restart runs on the shared dev stack, and who ran each'
                ],
            ],
            'ai:ask' => [
                'use_when' => 'Asking the project instead of guessing, before reading code: `capabilities` lists every command with when to use it (`--name=<command>` shows one in full, `--search` finds by a word), `mechanisms` the framework mechanisms with when to use and avoid each, and `project`, `module`, `route`, `event`, `api`, `components`, `logs`, `ui-flow` and `path` answer about those. The outputs below are those of `capabilities --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-capabilities-index/v1',
                    'generated_at' => 'When the index was built',
                    'detail' => 'The command that shows one entry in full: its inputs, outputs, flags and when not to use it',
                    'commands' => 'Every command: name, kind, summary and use_when',
                ],
            ],
            'ai:audit' => [
                'use_when' => 'Telling a clean right or fast phase from an unread one: `list` shows each recorded audit (phase, when, by whom, what it covered, with or without the framework); `record` adds one after reading the source. The outputs below are those of `list`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-audit/v1',
                    'audits' => 'Each recorded audit: phase, at, by, covered and with_framework',
                ],
            ],
            'ai:backlog' => [
                'use_when' => 'Seeing the shape of the whole backlog at once: `stats` counts epics and tasks by status and by quality, and warns about entries that break a backlog rule; `clean` archives what the rules say is finished. The outputs below are those of `stats --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-work.backlog-stats/v1',
                    'epics' => 'Epics counted by_quality, by_status and by_status_quality',
                    'tasks' => 'Tasks counted the same three ways',
                    'warnings' => 'Each backlog rule broken, with the ids that break it',
                ],
            ],
            'ai:charter' => [
                'use_when' => 'Reading what the project is for (goal, audience, problem, signs of success, constraints, non-goals, what the owner decides) and what the interview still asks: `show`; `next` asks the next question, `answer` records it, `check` lists what is missing. The outputs below are those of `show`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-charter/v1',
                    'complete' => 'Whether every charter question is answered',
                    'open' => 'How many questions are still unanswered',
                    'next_question' => 'The next question to ask the owner, else null',
                    'how_to_ask' => 'How to put that question to the owner, else null',
                    'charter' => 'The charter\'s fields as recorded',
                ],
            ],
            'ai:context' => [
                'use_when' => 'Before making something with a recipe (the id ai:task names): the project\'s conventions and prior art for that recipe, packed as records. Appends a summary to the active trace, if any.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.ai-context/v1',
                    'status' => 'ok, or error (an unknown recipe, in a record of kind error)',
                    'records' => 'The NDJSON records: a summary, what the framework ships for the task (shipped), conventions, prior_art and notes',
                ],
            ],
            'ai:decision' => [
                'use_when' => 'Checking what the owner has already decided before asking again (a release word, a standing rule, a one-time permission): `list` shows the active decisions, `--applies-to=<tag>` narrows them, `--all` adds spent and revoked ones; `record`, `consume` and `revoke` change them. The outputs below are those of `list`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-decision/v1',
                    'filter' => 'The applies_to tag and the status (active or all) the list was cut by',
                    'count' => 'How many decisions are listed',
                    'decisions' => 'Each decision: id, the owner\'s words, what they mean, applies_to, scope, by, when, expiry, consumption and status',
                    'owner_decides' => 'What the charter keeps for the owner to decide, else null',
                    'charter_error' => 'Why the charter could not be read (only then)',
                ],
                'optional' => ['charter_error'],
            ],
            'ai:epic' => [
                'use_when' => 'Seeing the epics of the backlog and how each is doing: `list` gives every epic in scope with its quality and a suggested status; `start`, `show` and `update` work on one. The outputs below are those of `list --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-work.epic-list/v1',
                    'scope' => 'Which epics are listed (the default is active)',
                    'epics' => 'Each epic with its quality, issues, suggested status and suggested action',
                    'epic_count' => 'How many epics are listed',
                    'hidden_by_scope' => 'How many the scope left out',
                    'total_in_store' => 'How many epics the backlog holds',
                ],
            ],
            'ai:evidence' => [
                'use_when' => 'Keeping review evidence (screenshots, traces, exports) private with a passport and an expiry: `list` shows what is kept, after first adopting whatever a tool dropped in the inbox; `add`, `show`, `prune` and `publish` (which needs the operator at a terminal) work on one. The outputs below are those of `list --json`.',
                'outputs' => [
                    'action' => 'The action run: list',
                    'evidence' => 'Each record kept, with its passport, path and whether it has expired',
                    'unreadable' => 'Evidence files whose passport could not be read',
                    'unregistered' => 'Files in the evidence store that no passport names',
                    'inbox' => 'What this run adopted from the inbox, and what it rejected and why',
                    'ok' => 'Whether the action succeeded',
                ],
            ],
            'ai:invoke' => [
                'use_when' => 'Running one payload handler from the CLI to see what it returns, skipping HTTP, auth and middleware (dev only): `--preview` names the handler, payload and resource a route or class resolves to without running it, and what the run would leave out. The outputs below are those of `--preview --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-invoke/v1',
                    'generated_at' => 'When the envelope was made',
                    'target' => 'The handler, payload and resource classes the route or --handler resolves to',
                    'omitted' => 'What a CLI run skips that a request would do (auth, middleware, validation)',
                    'verdict' => 'preview, or the outcome of a real run',
                    'note' => 'What happened, and how to run it for real',
                    'payload_input' => 'The payload given, with secrets masked',
                    'next_command' => 'The call that runs it for real',
                ],
            ],
            'ai:make-it' => [
                'use_when' => 'Deciding what to work on next: it names the next task of the make it work / right / fast cycle, or why there is none, with the steps to take it to done.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-make-it/v1',
                    'state' => 'work (a task to take), waiting, done, empty or ideas',
                    'go_on' => 'Whether an agent may continue without the owner',
                    'say' => 'One sentence to tell the owner',
                    'line' => 'The progress line, as ai:state prints it',
                    'tasks' => 'The task to take (or the ideas to show), with spec, accept, next_step and context_refs',
                    'total' => 'How many tasks are open in that state',
                    'interview' => 'The question to ask the owner when the backlog is empty, else null',
                    'steps' => 'The steps that take the named task to done',
                    'owner_decides' => 'What the charter keeps for the owner to decide',
                    'charter_error' => 'Why the charter could not be read, else null',
                    'decisions' => 'The owner\'s active decisions by tag, and a read error if any',
                    'stabilization' => 'The stabilization mode and when it ends, else null',
                    'warning' => 'An audit that could not be read, or an area no task names, else null',
                ],
            ],
            'ai:observe' => [
                'use_when' => 'Seeing what the running server is doing, from its process journal: `ps` lists the processes still open and the latest that ended, the newest failure first in next_command; `tail` prints journal rows (--follow streams them), `show --id` one process with its trace, `timeline` a page\'s UI events, `replay` and `sandbox` run a request again. The outputs below are those of `ps`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.ai-observe.ps/v1',
                    'generatedAt' => 'When the snapshot was read',
                    'live' => 'Each process begun and not ended: id, kind, name, worker, startedTs, ageS and stale',
                    'recent' => 'The latest processes that ended: id, kind, name, worker, endedTs, durationMs, trace, and failed with its exception or HTTP status',
                    'counts' => 'live, stale and workers (how many open processes, how many of them stale, on how many workers), byKind (open processes per kind) and recentFailures (how many of the recent ones failed)',
                    'truncated' => 'Whether a journal was longer than the window read, so older rows were not seen',
                    'next_command' => 'What to run next: the newest failure first, then show and tail',
                ],
            ],
            'ai:orient' => [
                'use_when' => 'A cold start: what this session is in (git, the active epic, tasks in progress and who holds them, recent traces, the last verify) and the next command to run. The default is a brief; --full gives every field.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-orient/v1',
                    'working_now' => 'This agent session and the other live ones, with what each is doing',
                    'generated_at' => 'When the dashboard was built (UTC)',
                    'cwd' => 'The directory it ran in',
                    'git' => 'Branch, head, last commit, dirty, ahead and behind of the working directory',
                    'unshipped_commits' => 'Commits in the workspace that were never pushed',
                    'backlog' => 'The active epic, tasks in progress (with who holds them) and blocked tasks; the brief gives each task as id, title, updated_at, held_by, stale and suggested',
                    'recent_traces' => 'The latest task traces: in the brief the last three with id, topic and last_at; with --full each with its last event',
                    'last_verify' => 'The latest ai:verify verdict',
                    'unread_failed_verify' => 'Red verify runs of the last day nobody read with ai:verify:receipt: in the brief their count, this_session, other_sessions and the latest three ids; with --full the list of runs',
                    'quality_next' => 'What the quality ledger says to improve next: the first target in the brief, all with --full',
                    'owner_questions' => 'What Semitexa asks the owner next, and how',
                    'quality_error' => 'Why the quality ledger could not be read, else null',
                    'suggest_next' => 'The next step in one sentence',
                    'next_command' => 'The commands that take that step',
                    'brief' => 'How to get the full dashboard (the brief only; absent with --full)',
                ],
                'optional' => ['brief'],
            ],
            'ai:plan' => [
                'use_when' => 'Before a change made with a recipe: its risk scored, with the reasons and the steps to take, packed as records. Appends the decision to the active trace, if any.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.ai-plan/v1',
                    'status' => 'ok, or error (an unknown recipe, in a record of kind error)',
                    'records' => 'The NDJSON records: a summary with the risk, its reasons and the steps',
                ],
            ],
            'ai:report' => [
                'use_when' => 'Filing a framework defect you hit and could prove, with the command and its output as evidence and the workaround you used: it scans every field for secrets, adds a sighting to an issue that already covers it, and never publishes under --json without --yes. `--draft` (or no gh) only writes the draft locally, with links to search the tracker and to file it by hand. The outputs below cover every form the envelope takes, the error one too (it exits 1).',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-report/v1',
                    'status' => 'drafted, sighting-added, published or error',
                    'repo' => 'The tracker the report is for (every form but error)',
                    'reason' => 'Why it was only drafted (drafted)',
                    'path' => 'Where the draft was written (drafted)',
                    'search_url' => 'A tracker search for the same defect, to check it is not filed already (drafted)',
                    'new_issue_url' => 'A prefilled new-issue link, to file it in a browser (drafted)',
                    'issue' => 'The existing issue the sighting went to (sighting-added)',
                    'url' => 'The issue published or commented on (sighting-added, published)',
                    'error' => 'Why nothing was filed: a field missing or too short, a secret found, the publish refused or failed (error)',
                ],
                'optional' => ['repo', 'reason', 'path', 'search_url', 'new_issue_url', 'issue', 'url', 'error'],
            ],
            'ai:quality' => [
                'use_when' => 'Choosing what to make better next, or proving a change moved a metric: `next` reads the recorded quality ledger and names the targets, measuring nothing; `check` measures every metric against its baseline, `record` keeps an improvement and `accept` a regression with a reason. The outputs below are those of `next --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.ai-quality/v1',
                    'action' => 'The action run: next',
                    'verdict' => 'pass when the ledger names targets, skipped when it names none (nothing recorded yet, or no metric with a breakdown to improve)',
                    'reason' => 'Why there are no targets, else null',
                    'targets' => 'The places to improve first: metric, key, count, total, what it sees, since when and why',
                    'next_command' => 'The commands that prove and record a change, empty without targets',
                ],
            ],
            'ai:review-graph:context' => [
                'use_when' => 'Starting a task with the graph\'s view of it: the nodes whose names match the words given, and what those depend on and what depends on them, with related flows, events and hotspots. Needs the project graph (ai:review-graph:generate). The outputs below are those of `<task> --format=json`.',
                'outputs' => [
                    'task' => 'The words the context was built for',
                    'matched_nodes' => 'Nodes whose names match them: id, fqcn, type, file and line',
                    'related_flows' => 'Business flows that pass through those nodes',
                    'related_events' => 'Events those nodes raise or listen to',
                    'dependencies' => 'What the matched nodes depend on: target and edge type',
                    'dependents' => 'What depends on the matched nodes: source and edge type',
                    'hotspots' => 'Matched nodes the graph marks as hotspots',
                ],
            ],
            'ai:review-graph:diff' => [
                'use_when' => 'Before a pull request: what the change does to the code graph against a git ref, edge by edge (`--base=origin/develop`). It shows added, removed and moved edges and classes, and orphans: a removal that leaves something pointing at nothing (`--fail-on=orphaned-removals` exits non-zero on one). `--path` narrows it to one directory of a repository. Needs no built graph: both sides are scanned from git. Without `--base` it compares graph counts with the previous run instead and saves this run as the next baseline. The outputs below are those of `--base=<ref> --format=json`.',
                'outputs' => [
                    'base' => 'The git ref compared with',
                    'repository' => 'The repository the path is in',
                    'scope' => 'What was compared: the repository or one directory of it',
                    'scope_note' => 'Null for a whole repository; for a directory, what that leaves unread',
                    'added' => 'Edges only the working tree has: type, class, source and target',
                    'removed' => 'Edges only the ref has, in the same shape',
                    'moved' => 'Classes that moved, with where from and to, their modules and the edges they kept',
                    'moved_edges' => 'How many edges moved with their class rather than changed',
                    'far_end_changed' => 'Edges of a moved class whose other end changed too: removed and added',
                    'replaced' => 'Wiring whose class was replaced by a new one: removed and added',
                    'unchanged' => 'The wiring kinds (routes, events and so on) no remaining edge touches',
                    'orphans' => 'Each removal that leaves something pointing at nothing: kind, subject, what was removed and what still uses it',
                    'unreadable' => 'Files in the working tree the scan could not parse',
                    'newly_unreadable' => 'Of those, the ones that parsed at the ref',
                ],
            ],
            'ai:review-graph:event-trace' => [
                'use_when' => 'Before changing an event or its listeners: who emits it, who listens synchronously, asynchronously or through the queue, and how it is delivered (NATS subject, JetStream, replay, dead letters, retries, idempotency). Needs the project graph (ai:review-graph:generate). The outputs below are those of `<event> --format=json`; even with it, a name that is not an event in the graph prints text and exits 1, and an event with no lifecycle data prints its basic info as text and exits 0.',
                'outputs' => [
                    'event' => 'The event class the name resolved to',
                    'emitters' => 'Graph nodes that emit it',
                    'sync_listeners' => 'Listeners run in the same request',
                    'async_listeners' => 'Listeners run after the response',
                    'queued_listeners' => 'Listeners run from the queue',
                    'nats_subject' => 'The NATS subject it is published on, else null',
                    'jetstream' => 'Its JetStream stream (EVENTS when the subject names none), else null',
                    'replay_handlers' => 'Handlers that replay it',
                    'dlq_path' => 'Not read from the graph yet: always null, which does not mean there are no dead letters',
                    'retry_config' => 'Not read from the graph yet: always null, which does not mean there are no retries',
                    'idempotency_key' => 'Always event_id, the framework\'s default, not read from the event: check the class before relying on it',
                ],
            ],
            'ai:review-graph:findings' => [
                'use_when' => 'Looking for dead code and dependency loops: unused classes graded by confidence and class cycles. `--kind=flows` and `--kind=ui` report where a business flow or a UI link stops instead. Needs the project graph (ai:review-graph:generate). The outputs below are those of `--format=json` with the default kind (all).',
                'outputs' => [
                    'unused' => 'Classes nothing reaches: id, node, fqcn, module and confidence',
                    'cycles' => 'Dependency loops: id and the member nodes',
                    'coverage' => 'What the graph could not see: whether it is complete, gaps by kind, unresolved references and exclusions',
                ],
            ],
            'ai:review-graph:flow-trace' => [
                'use_when' => 'Following one request from its route to what it touches: the steps from payload to handler and on, storage and external calls, events emitted, infrastructure used, and where the graph lost the trail. Needs the project graph (ai:review-graph:generate). The outputs below are those of `<flow> --format=json`; even with it, a name that matches no single flow, or a flow with no data, prints text and exits 1.',
                'outputs' => [
                    'id' => 'The flow node id',
                    'flow' => 'The flow name',
                    'entry_point' => 'The route it starts at',
                    'steps' => 'Each step in order: node and role',
                    'storage_touches' => 'Tables the flow\'s steps can reach, not necessarily ones a single request touches',
                    'external_calls' => 'Calls out of the application',
                    'sync_boundary' => 'Where the flow leaves the request, else null',
                    'events_emitted' => 'Events the flow may fire, not necessarily on every request',
                    'infrastructure' => 'Framework services it uses',
                    'complete' => 'Whether the graph followed the whole flow',
                    'gaps' => 'Where it could not: kind, place and detail',
                ],
            ],
            'ai:review-graph:generate' => [
                'use_when' => 'Building the project graph every ai:review-graph:* reader needs, or bringing it up to date after edits: without `--full` only the changed files are scanned. Run it once in a fresh checkout before impact, module, show, context or the traces. The outputs below are those of `--json`.',
                'outputs' => [
                    'files_scanned' => 'How many files this run scanned (0 when nothing changed)',
                    'files_errored' => 'How many of them could not be parsed',
                    'nodes_added' => 'Graph nodes the run added',
                    'nodes_removed' => 'Graph nodes the run removed',
                    'edges_added' => 'Graph edges the run added',
                    'edges_removed' => 'Graph edges the run removed',
                    'duration_ms' => 'How long the run took',
                    'errors' => 'Each file that failed to parse, with why',
                    'coverage' => 'What the graph could not see: whether it is complete, gaps by kind, unresolved references and exclusions',
                ],
            ],
            'ai:review-graph:impact' => [
                'use_when' => 'Before changing a class, file or graph node: what depends on it, how far away, and in which modules, so the change is made knowing what it reaches. `--depth` bounds the walk (default 5). Needs the project graph (ai:review-graph:generate). The outputs below are those of `<target> --json`.',
                'outputs' => [
                    'changed' => 'The graph node ids the target resolved to',
                    'impacted' => 'Each node that depends on them: id, fqcn, type, module and distance',
                    'total' => 'How many nodes are impacted',
                    'max_depth' => 'The depth the walk went to',
                    'modules' => 'Impacted nodes counted per module',
                    'coverage' => 'What the graph could not see: whether it is complete, gaps by kind, unresolved references and exclusions',
                ],
            ],
            'ai:review-graph:intelligence' => [
                'use_when' => 'Reading the graph\'s analysis as text: hotspots (`--hotspots`), documentation gaps (`--doc-gaps`), the flows of a module (`--flows=<module>`), the lifecycle of an event (`--event-lifecycle=<event>`), the intent of a class (`--intent=<class>`), or a question in words. Needs the project graph (ai:review-graph:generate). For JSON, ai:review-graph:module (hotspots, flows) and ai:review-graph:event-trace answer the same questions.',
                'no_json' => 'Prints text or markdown only (`--format=text|markdown`).',
                'outputs' => [],
            ],
            'ai:review-graph:module' => [
                'use_when' => 'Learning one module before changing it: its counts of classes, handlers, services, routes and events, its domain context, flows, events, hotspots and the edges that leave it. Needs the project graph (ai:review-graph:generate). The outputs below are those of `<module> --format=json`.',
                'outputs' => [
                    'module' => 'The module named',
                    'summary' => 'Counts: classes, events, handlers, services, routes and external dependencies',
                    'domain_context' => 'Name, description and criticality of the module\'s domain',
                    'flows' => 'Business flows in the module',
                    'events' => 'Events the module raises or handles (details with --include-events)',
                    'hotspots' => 'Nodes of the module the graph marks as hotspots',
                    'cross_module_deps' => 'Edges from the module to other modules: source, target and type',
                ],
            ],
            'ai:review-graph:query' => [
                'use_when' => 'Asking the graph one narrow question by hand: who uses a class (`--usages`), what it uses (`--dependencies`), the nodes of a type (`--type`, narrowed to one module with `--module`), names containing a text (`--search`), or edges between two modules (`--cross-module`). Prefer impact or show for a change, they answer more. With --json it prints a bare JSON list, no envelope. The outputs below are the keys of each item of `--usages=<class> --json` (and `--dependencies`); `--type` (with or without `--module`) lists nodes instead (id, type, fqcn, file, module). `--compact` prints an object instead of a list: anchor, classes (how many) and related (class, kinds, edges per counterpart class).',
                'list' => true,
                'outputs' => [
                    'source' => 'The node id the edge leaves',
                    'target' => 'The node id it reaches',
                    'type' => 'What the edge is: imports, references, accepts, extends, calls and so on',
                    'metadata' => 'What else the scan saw on the edge, by kind (an alias, the parameter, how it was referenced)',
                ],
            ],
            'ai:review-graph:show' => [
                'use_when' => 'Looking at the graph around one class, file or module: its nodes and edges with their types and modules. Other formats (dot, markdown, html) export the same slice. Needs the project graph (ai:review-graph:generate). The outputs below are those of `<focus> --format=json`.',
                'outputs' => [
                    'nodes' => 'The nodes of the slice: id, type, fqcn, file, line and more',
                    'edges' => 'The edges between them: sourceId, targetId, type and metadata',
                    'node_types' => 'Nodes counted per type',
                    'edge_types' => 'Edges counted per type',
                    'total_nodes' => 'How many nodes the slice holds',
                    'total_edges' => 'How many edges it holds',
                    'modules' => 'Nodes counted per module',
                    'truncated' => 'Whether the slice was cut short',
                ],
            ],
            'ai:review-graph:stats' => [
                'use_when' => 'Checking the project graph is built and current before asking it a question: how many files, nodes and edges it holds and when it was last generated.',
                'outputs' => [
                    'last_generated' => 'When the graph was last generated, else null',
                    'indexed_files' => 'How many source files it read',
                    'total_nodes' => 'Nodes recorded, current or not',
                    'live_nodes' => 'Nodes of the current code',
                    'total_edges' => 'Edges recorded, current or not',
                    'live_edges' => 'Edges of the current code',
                    'node_counts' => 'Nodes by kind',
                ],
            ],
            'ai:review-graph:ui-flow' => [
                'use_when' => 'Seeing how a user moves through the app: the screens (GET routes that render a template) of each module and the links and forms between them. `--module` shows one module and its wires, `--screen` one screen with its links and forms. Needs the project graph (ai:review-graph:generate). The outputs below are those of the overview (no option).',
                'outputs' => [
                    'kind' => 'ui_flow',
                    'view' => 'Which view this is: overview, module or screen',
                    'status' => 'ok, or why the flow is partial',
                    'message' => 'What a partial status means, else null',
                    'project_root' => 'The project the graph was built from',
                    'layers' => 'Each layer (navigation, action, data, access): whether the graph has it and whether it is shown',
                    'modules' => 'Each module with screens: how many screens, ways between them and unresolved ways',
                    'totals' => 'Screens, ways, unresolved ways and unresolved templates over the project',
                    'next_command' => 'The command that opens one module, with why',
                ],
            ],
            'ai:review-graph:watch' => [
                'use_when' => 'Keeping the project graph current while editing, in a terminal of its own: it polls every `--interval` seconds and updates the graph incrementally until stopped (`--full-on-start` builds it first). For one update, ai:review-graph:generate.',
                'no_json' => 'Runs until stopped, printing a line per update; no JSON.',
                'outputs' => [],
            ],
            'ai:tools' => [
                'use_when' => 'Finding which tools agents may call here: every #[AsTool] with its surfaces, MCP hints (read-only, destructive, idempotent, open-world) and confirmation; --surface narrows to one surface.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.tools/v1',
                    'tools' => 'Each tool: name, title, description, input_schema, annotations, confirmation, supports_dry_run, argument_policy, surfaces, operator_only, class and command',
                ],
            ],
            'ai:skills' => [
                'use_when' => 'Finding what an AI skill can do here: the #[AsAiSkill] skills the project exposes, with their inputs, and the channels they are offered on.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-skills/v1',
                    'generated_at' => 'When the manifest was built',
                    'skills' => 'Each skill: name, source command, summary, use_when, risk level, confirmation, inputs and channels',
                    'channels' => 'The channels the skills are offered on, else null',
                ],
            ],
            'ai:state' => [
                'use_when' => 'Reporting progress: one line of how far work, right and fast have come, counted from the backlog, and the charter\'s signs of success.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-state/v2',
                    'line' => 'The progress line: work 96% (290/302, 12 open, …) · right … · fast …',
                    'backlog' => 'The counts behind the line, per phase',
                    'signs' => 'The charter\'s signs of success, not part of the percent',
                    'charter_error' => 'Why the charter could not be read (only then)',
                ],
                'optional' => ['charter_error'],
            ],
            'ai:task' => [
                'use_when' => 'Turning a request in plain words into a recipe: which one fits, how sure, the module it suggests, the make:* chain that builds it and the commands to run next. Appends the result to the active trace, if any.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-task/v1',
                    'recipe' => 'The recipe id that fits best (unknown_task when none does)',
                    'label' => 'The recipe in words',
                    'score' => 'How well it matched',
                    'confidence' => 'high (score 8 or more, 3 ahead of the next), low (a guess to clarify first) or none (unknown_task)',
                    'reason' => 'Why this recipe',
                    'suggested_module' => 'The module it would go in, else null',
                    'risk_hint' => 'The recipe\'s default risk',
                    'generator_chain' => 'The make:* commands that build it',
                    'shipped' => 'What the framework has for the task already: the id of its catalog entry, what it is, a line of code to copy and the command that shows the rest; [] when nothing fits',
                    'next' => 'The next step in one sentence',
                    'next_command' => 'The commands that take it (ai:context, ai:plan, …)',
                    'alternatives' => 'The other recipes that matched: recipe_id and score',
                ],
            ],
            'ai:trace' => [
                'use_when' => 'Finding what an earlier run recorded for a task: `list` shows the newest traces with their topic and when they began; `show`, `start` and `append` read or write one. The outputs below are those of `list --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.ai-trace-list/v1',
                    'action' => 'The action run: list',
                    'order' => 'How the traces are sorted: newest_first',
                    'traces' => 'Each trace\'s header: id, schema, when it was created, its topic',
                    'trace_count' => 'How many traces are listed here',
                    'total' => 'How many traces there are',
                    'limit' => 'How many a list shows at most',
                ],
            ],
            'ai:verify' => [
                'use_when' => 'After every change, before a commit or a task closes: it runs the lints, tests and structure checks the changed files select, and says whether they pass. `--files` names the files (`--git-ref`, `--diff-stdin` or `--dirty` find them), `--trace=<task>` ties the run to a task; the receipt it writes is what a push and a task close check. The outputs below are those of `--files=<paths> --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.verify-report/v1',
                    'generated_at' => 'When the run ended',
                    'requested_scope' => 'The scope asked for: standard unless --scope named another',
                    'effective_scope' => 'The scope that ran, wider when a changed file demanded it',
                    'expansions' => 'Why the scope widened, one note each',
                    'changed_files' => 'Each changed file: path, kind and git status, with its impact band when the graph has one',
                    'targets' => 'Each check selected: id, type and why the files selected it',
                    'results' => 'Each check run: id, type, status, exit code and what it said',
                    'violations' => 'Each finding a failed check reported, by file and line where it has one',
                    'verdict' => 'pass, fail, skipped (every check skipped), incomplete (no check ran, or a required one gave no answer), or nothing_to_verify',
                    'completed' => 'Whether every required check ran to an answer',
                    'counts' => 'Checks by status: pass, fail, skipped and incomplete',
                    'impact' => 'The graph\'s summary of what the change reaches, null without a graph',
                    'next_command' => 'The commands to run next, each with why',
                    'restart' => 'Whether the dev server needs a restart for what was verified, and why',
                    'headline' => 'One sentence: how many checks over how many files, and what was left unread',
                    'unchecked_files' => 'Changed files no check read',
                    'unselected_changes' => 'Other changes in the working tree the run did not include',
                    'receipt' => 'The receipt written for this run: id, path and digest of the files it saw',
                    'trace' => 'The records appended to --trace\'s task, empty without one',
                    'dirty_scan' => 'With --dirty: what the working-tree scan found and left out',
                ],
                'optional' => ['dirty_scan'],
            ],
            'ai:verify:covers' => [
                'use_when' => 'Checking before a push that a passing ai:verify receipt covers each commit (the pre-push gate runs it; --install-hook writes that gate into every workspace repository).',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.verify-covers/v1',
                    'repo' => 'The workspace-relative repository checked; empty for the project root',
                    'covered' => 'Whether every commit named has a passing receipt, and no test goes without a reason',
                    'receipts' => 'Each commit sha with the id of the passing receipt that covers it, or null (the command then exits 1)',
                    'unread' => 'Each commit sha with its files that no check of that run read; they do not refuse a push',
                    'tests_gone_unsaid' => 'The tests these commits take away with no reason on a line they add; one refuses the push',
                ],
            ],
            'ai:verify:receipt' => [
                'use_when' => 'Checking what an ai:verify run proved: with a receipt id (or none, the latest) it says whether the receipt is intact, the tree unchanged since and the verdict pass, and marks it read; `--unread` lists the receipts nobody has checked yet, failed runs first. The outputs below are those of `--unread --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.verify-receipts-unread/v1',
                    'hours' => 'How far back the list reaches',
                    'failed' => 'How many of the unread runs failed',
                    'unread' => 'Each unread receipt: id, when, verdict and who ran it (agent session, trace)',
                ],
            ],
            'ai:verify:hook' => [
                'use_when' => 'Gating an agent\'s "done": refuses while an uncommitted change has no passing ai:verify run as its bytes stand now, three times per session at most, and fails open. --agent=claude reads Claude Code\'s Stop event on stdin and answers in its hook shape; without --agent the exit code (1 = not verified) serves a git hook or any agent. The outputs below are those of `--json` without --agent.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.verify-hook/v1',
                    'verdict' => 'verified, not_verified, released (the stop let through after three refusals) or error (fail open)',
                    'reason' => 'What to do next: the ai:verify run to make, or why the stop went through',
                    'uncovered' => 'The changed paths no passing run covers',
                    'unread' => 'The changed paths a passing run covers though no check of it read them',
                    'strikes' => 'How many times in a row this session was refused',
                ],
            ],
            'ai:feature-map' => [
                'use_when' => 'Giving an agent a short map of Semitexa\'s non-obvious mechanisms to grep from instead of loading tools: writes var/ai/feature-map.md (id, what, grep anchor, what it replaces), filtered to the installed packages and kept under 3 KB; --check exits 1 when the file is missing or stale. The outputs below are those of `--json` (--check prints the same envelope).',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.feature-map/v1',
                    'file' => 'The map file, project-relative',
                    'result' => 'written, unchanged, fresh or stale (--check), or refused',
                    'lines' => 'How many entries the map holds',
                    'bytes' => 'Its size in bytes',
                    'omitted' => 'Entries left out over the byte budget',
                    'message' => 'What happened, in one sentence',
                ],
            ],
            'ai:verify:install' => [
                'use_when' => 'Wiring the turn-end gate into an agent: --hook=claude merges a Stop hook that runs ai:verify:hook into .claude/settings.json, keeping every key and hook already there; a file it cannot read is refused untouched, a second run changes nothing. The outputs below are those of `--hook=claude --dry-run --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.verify-install/v1',
                    'hook' => 'The agent whose hook was asked for',
                    'file' => 'The settings file, project-relative',
                    'result' => 'installed, already, would_install (--dry-run) or refused',
                    'message' => 'What changed, or why nothing did',
                ],
            ],
            'ai:verify:rules' => [
                'use_when' => 'Pruning or auditing ai:verify\'s rules: how often each fired over the recorded runs, and which never did.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa-dev.verify-rules/v1',
                    'runs' => 'How many recorded verify runs the counts cover',
                    'since' => 'When the first of them ran',
                    'rules' => 'Each rule with its fires and chances (--dormant=N: only never-fired ones with at least N chances)',
                    'retired' => 'Rules recorded as fired that the catalog no longer has',
                ],
            ],
            'ai:work' => [
                'use_when' => 'Finding tasks in the backlog: `list` filtered by --status, --epic, --area or --scope; `show`, `start`, `update`, `resume` and `note` work on one task. The outputs below are those of `list --json`.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-work.task-list/v1',
                    'epic' => 'The epic the list was filtered by, else null',
                    'status' => 'The status the list was filtered by, else null',
                    'area' => 'The areas of the project the list was filtered by, else null',
                    'scope' => 'Which tasks are listed (the default is active)',
                    'tasks' => 'Each task: id, title, status, epic_id, phase, area when it has one, recipe, risk, spec, next_step, context_refs, approval and proof, with its quality, issues, suggested status and suggested action',
                    'task_count' => 'How many tasks are listed',
                    'hidden_by_scope' => 'How many the scope left out',
                    'total_in_store' => 'How many tasks the other filters let through, whatever the scope hid',
                ],
            ],
            'ai:review-graph:capabilities' => [
                'use_when' => 'Choosing a semitexa command for a job from what the review graph knows of this project: each command with when to use it and when not, its inputs, outputs and follow-ups, plus a summary of the project\'s modules, routes and edges. --category and --module narrow it; ai:ask capabilities is the same list without the project. A refused --category or --module prints only {"error": ...} and exits 1; before ai:review-graph:generate it exits 1 with a warning.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.review-graph-capabilities/v3',
                    'generated_at' => 'When this answer was made (ISO 8601)',
                    'graph_version' => 'The review graph\'s version, null when the graph records none',
                    'graph_last_updated' => 'When the graph was last written (unix time)',
                    'commands' => 'The commands that fit: name, kind, summary, use_when, avoid_when, required_inputs, optional_inputs, outputs, supports, follow_up, module',
                    'project_context' => 'What the graph read: modules, route_summary, and the counts of services, contracts, events, listeners, entities, relations and cross-module edges',
                    'next_commands' => 'What to run next: ai:task to classify the request, ai:ask for the curated list or the project overview',
                ],
            ],
            'ai:work:approve' => [
                'use_when' => 'Recording the owner\'s yes to a task (--id, with --spec-hash of the spec they were shown) or to a whole epic (--epic), in their own --words; --revoke returns tasks to ideas. Approved tasks and bugs count towards progress; an idea does not.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-work.approval/v1',
                    'status' => 'ok, partial when some task could not be changed (exit 1), or error (exit 1)',
                    'action' => 'approved, or revoked with --revoke',
                    'changed' => 'The ids whose approval changed',
                    'unchanged' => 'The ids already as asked',
                    'spec_changed' => 'Of those unchanged, the ids held back because their spec changed after the owner approved it: show it again and approve with its spec hash',
                    'failed' => 'Each id that could not be changed, with why (a spec hash that is not the one now, an unreadable task file)',
                    'error' => 'Why nothing was done: no --words, no such task or epic, a discarded task, a bug to revoke',
                ],
                'optional' => ['action', 'changed', 'unchanged', 'spec_changed', 'failed', 'error'],
            ],
            'ai:work:intake' => [
                'use_when' => 'Turning the errors the running project logged into backlog ideas, one per signal: a dry run by default says what it would file; `--write` files them under ep-runtime-intake. With no log to read it says why in `note` and nothing else.',
                'outputs' => [
                    'artifact' => 'Envelope id, semitexa.ai-work.intake/v1',
                    'mode' => 'dry-run, or write with --write',
                    'source' => 'Where the log was read: the sink and the file',
                    'note' => 'Why there was nothing to read (no log file, or the log goes to stderr)',
                    'read' => 'How many lines and errors were read, and how many lines could not be',
                    'signals' => 'How many distinct error signals the log holds',
                    'epic' => 'The epic the ideas go under',
                    'new' => 'The signals no idea holds yet: the idea each would become, its count and when it was last seen',
                    'seen_again' => 'Signals already filed that came back',
                    'kept' => 'Filed signals whose idea is kept as it is',
                    'closed' => 'Filed signals whose idea is closed',
                    'unchanged' => 'How many filed signals did not change',
                    'over_limit' => 'How many new signals were left for a later run by --limit',
                    'epic_created' => 'Whether this run made the epic',
                    'skipped_environment' => 'Errors of the environment (Redis down, say), counted and not filed',
                    'next_command' => 'The call that files them',
                ],
                'optional' => ['note', 'read', 'signals', 'epic', 'new', 'seen_again', 'kept', 'closed', 'unchanged', 'over_limit', 'epic_created', 'skipped_environment', 'next_command'],
            ],
        ];
    }
}
