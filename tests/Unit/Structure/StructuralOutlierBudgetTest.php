<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Structure;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A ratchet on the biggest classes in the monorepo.
 *
 * The god-class work has been declared done more than once while the class was
 * still the largest thing in the repository. MEASURED 2026-09-06, unchanged
 * since the 2026-09-02 re-measurement: SseServer is 102 methods and 2082 lines,
 * against 59 and 1126 for the next class by methods — 1.7x and 1.85x. A record
 * saying otherwise was not lying on purpose; nothing was counting.
 *
 * So this counts, and it moves in one direction. A class that grows past its
 * recorded size fails. A class that SHRINKS past it also fails, and says to
 * lower the number — otherwise a real refactor leaves behind a budget with room
 * to regrow into, which is how the last one came back.
 *
 * No complexity tool is installed and this is deliberately not one. Method and
 * line counts are crude, but they are reproducible by anyone with grep, which
 * is what a number in a backlog entry has to be.
 */
final class StructuralOutlierBudgetTest extends TestCase
{
    /** Why this guard exists; ai:verify prints it when the guard fails (PhpunitFailureHeadline). */
    public const RATIONALE = 'Why: god-class work was declared done more than once while the class was still the largest in the repository, because nothing was counting. Learned 2026-09-06: SseServer measured 102 methods and 2082 lines, 1.7x the next class, after it had been reported fixed. A class that shrinks must lower its budget, or the next regrowth is invisible.';

    /** Classes at or above 30 methods or 700 lines: path => [methods, lines]. */
    private const BUDGETS = [
        // NEW on 2026-09-16, at 655 -> 756 lines, and recorded rather than
        // trimmed. A page's body can now be a PAGE — an ordered list of
        // passages and pictures, each with its own layout — so this class
        // renders one more kind of body and had to learn which control a body's
        // kind asks for. The rendering of the blocks themselves is NOT here: it
        // was extracted to ContentBlocksControl precisely because folding it in
        // made the biggest class in the package bigger still. What remains is
        // the seam (bodyControl), the two predicates it needs, and the comments
        // saying why a page of blocks belongs on the canvas and not behind
        // «Властивості» — a mistake this file already made once, invisibly.
        // 756 -> 764 after a review pass: BLOCKS joins HTML and IMAGE in the
        // plain-<div> wrapper condition, plus the five lines saying why. A
        // <label> around this control forwards a click anywhere in the page
        // body to the first labelable thing inside it, which is a move-up
        // button — the same class of defect as the Trix toolbar the
        // condition was written for, so it belongs in the same comment.
        // 764 -> 748 on 2026-10-21: the console's strings moved to locale
        // catalogs; the metadata label table left for ContentSeoLabels and
        // the appearance-note constant folded into its one use.
        'semitexa-cms/src/Application/Service/ContentEditorPage.php' => [15, 748],
        // 2082 -> 2087 on 2026-09-06: serveResourceStream()'s initial frame may
        // now arrive as a Closure resolved AFTER the connection caps, so an
        // over-cap attempt no longer pays for a full graphql document execution
        // before being answered 429. The union type, the resolution line and the
        // comment saying why it sits below the caps are the whole increase.
        // +1/+2/+3 lines on 2026-09-13, adopting Semitexa\Core\Support\Row:
        // reading a loosely-typed row (a Swoole\Table row, a backtrace frame, a
        // DB row) went from `(string) ($row['col'] ?? '')` at the call site to
        // one narrowing that can be read and tested. That was the largest
        // phpstan cluster in the project — 83 "Cannot cast mixed to X" — and it
        // also removed a fatal: casting an ARRAY value that way raises "Array
        // to string conversion" rather than yielding the default, so a
        // malformed row took the worker down. NO NEW METHODS in any of the three.
        // 2088 -> 2093 on 2026-09-22, recorded rather than trimmed. NO new
        // method: one injected SemitexaContainer (two imports, the attribute,
        // the property, one comment line) handed to SseSessionCoroutines, so a
        // spawned SSE coroutine replays the request's execution context. Without
        // it a deferred slot handler injecting AuthContextInterface was refused
        // and its region rendered empty on every page. The spawn point lives in
        // SseSessionCoroutines; this class only owns the container.
        // 2093 -> 2098, 102 -> 100 methods on 2026-10-04 (feeds over KISS/HUG):
        // submitSubscribe takes the feed's route name and stamps the HUG
        // request's tenant, and the class implements FeedStreamSinkInterface.
        // No new method; step 7 of the feeds design deletes the per-feed
        // held-open serve and should take this back down.
        // 2098 -> 2103 on 2026-10-06 (ep-platform-live-state), recorded: the
        // stream resumes (Last-Event-ID replay, done in ReplayingSseTransport —
        // the resume method was moved there to keep the count at 100), the
        // deferred door is handed the visitor's request, a subscribe carries
        // its patches opt-in. No new method.
        // +1 on 2026-10-16: the stream tells the exit drain it is one (InFlightRequests::streaming()).
        // +3 on 2026-10-17, recorded: the deferred door's two closures say their frame is
        // array<string, mixed> and assert the Swoole response; three phpstan errors, no new method.
        // +14 on 2026-10-17, recorded (ep-make-it-work mw-2): a reconnect reuses the
        // session id, so the held-open loop stops once a newer connection owns the
        // session, deliver() queues locally only on the owning worker, and
        // closeSession() reaps only the superseded connection's rows; no new method.
        // +1 on 2026-10-19, recorded (tk-soak-recycle-drops-inflight, found by the 72h
        // soak): the held-open loop ends when the worker drains (its condition, no new
        // line) and its teardown is spared by the drain (one call); no new method.
        'semitexa-ssr/src/Application/Service/Async/SseServer.php' => [100, 2124],
        // 1128 -> 1131 on 2026-09-17, recorded rather than trimmed. NO new
        // method: resolveTenantColumnName() stopped chaining
        // `tenantColumn()?->columnName ?? throw` and names the null case in an
        // if instead. phpstan called the nullsafe unnecessary on the left of
        // `??`, and the three lines are what makes the missing-metadata branch
        // readable rather than a suffix on a return.
        // 1131 -> 1132 on 2026-09-18, one line, NO new method: the SqlIdentifier
        // sweep. Every `%s` in a SQL format string lost its backticks and the
        // argument gained SqlIdentifier::quote(), which is one line wider where
        // the sprintf was already wrapped. Wrapping a name in backticks is not
        // escaping it, and countBy() was shown emitting
        //   SELECT `name` , (SELECT 1) AS x -- ` AS __g ... GROUP BY ...
        // from a hand-built ColumnRef.
        // 1132 -> 1147 on 2026-09-18, all docblock and no code: whereRaw() now
        // states its contract where somebody reaching for it reads it — the
        // bindings are bound, the FRAGMENT is concatenated verbatim, so this is
        // the one door in the ORM an injection can still arrive through, and it
        // arrives from the caller. An Aikido finding was refuted on exactly
        // this distinction and the method said nothing about it either way.
        // 59/1147 -> 56/1062 on 2026-09-26: the WHERE builders moved into
        // WhereTrait so UPDATE/DELETE group OR conditions the same way SELECT
        // does (orm aadea92). Lowered, not left as room to regrow into.
        // 56/1062 -> 57/1092 on 2026-10-06 (tk-rs-dashboard): countByDay(), one
        // GROUP BY DATE() for a dashboard trend instead of a COUNT per day. It
        // needs the private WHERE builder, so it cannot live outside this class.
        // 1092 -> 1144 on 2026-10-30, recorded: docblocks only. The query
        // builder joins the @api surface (stability contract), one mark per
        // promised method; no method or code line was added.
        // 57/1144 -> 58/1177 on 2026-11-01 (orm-gap-3-locking-read): forUpdate(),
        // the locking read a check-then-book needs. Its rules (transaction-aware
        // adapter, inside run(), FOR UPDATE where the server locks rows, no
        // aggregates) live in Query/LockingRead; here only the flag and the
        // calls into it, which need the private SQL builders.
        // 57/1134 -> 59/1187 on 2026-11-18 (orm-gap-5-expression-order-group),
        // recorded on Fable's design: orderByValues() is ordering state and sits
        // beside orderBy(); aggregate() is the one entry to the grouped and
        // distinct reads, which live on Query/ResourceModelAggregate, and the
        // ORDER BY CASE in Query/ValueRankOrdering. Here the two methods, their
        // docblocks, and binding the CASE values next to the WHERE's.
        // 59 -> 60 methods on 2026-12-11, NO NEW LINE: where() and orWhere()
        // shared one body, now comparison(), which also marks a LikePattern's
        // clause for its ESCAPE '!' (SQLite has no default LIKE escape, so an
        // escaped search matched nothing).
        'semitexa-orm/src/Query/ResourceModelQuery.php' => [60, 1187],
        // 917 -> 934 on 2026-09-26, NO NEW METHOD: the connect circuit breaker
        // (fail fast while the database is down) is wired through here, and
        // shutdown() now resets it so the next connect is a real attempt.
        // 41/934 -> 42/953 on 2026-10-06 (tk-rs-feed): query($resourceModelClass),
        // a read with no domain model. It needs the private transaction-aware
        // adapter, so it cannot live outside this class.
        'semitexa-orm/src/OrmManager.php' => [41, 874],
        // A UI skill can now be raised AT a record: handleUiSkill takes the
        // planner's arguments, and the pipeline path keeps which step the first
        // UI skill came from instead of discarding it. Methods are unchanged —
        // the four decisions that came with it (which arguments may reach the
        // entry URL, what that URL becomes, what the window is called, whether
        // one onto the same thing is already open) went to UiSkillDialog rather
        // than in here, which is what this budget caught them doing.
        // +6 from a review finding: the DialogExists branch returned neither
        // arguments nor pipeline while the OpenDialog branch beside it did, so
        // a caller learned that SOMETHING was already open and not which
        // record. Two constructor arguments and the sentence saying why.
        // NEW on 2026-09-18, and the shape is the point rather than the size.
        // These three were anaemic records with public fields; closing them
        // over their own data means a getter and a setter per field, so method
        // count tracks field count and nothing else. They sit beside
        // OutboundDelivery and InboundDelivery below, which crossed the same
        // threshold the same way. A class that is 53 accessors over 352 lines
        // is not a god class; splitting it would only scatter one record.
        'semitexa-scheduler/src/Domain/Model/ScheduledRun.php' => [53, 352],
        'semitexa-scheduler/src/Domain/Model/ScheduleDefinition.php' => [37, 248],
        'semitexa-workflow/src/Domain/Model/WorkflowInstance.php' => [36, 208],
        // NEW on 2026-12-23 with withEmail(): one account's fields, a getter and
        // a with*() each, the same shape as the three above.
        // 30/308 -> 31/314 on 2026-12-29: isLetInAnew() reads a field that was public.
        // 31/314 -> 32/320 on 2026-12-29: getTokensCountFrom(), the moment a password was reset.
        'semitexa-platform-user/src/Domain/Model/PlatformUser.php' => [32, 320],
        // 1272 -> 1275 on 2026-10-27, NO new method: the injected
        // OsConsoleAccess, so the planner's manifest leaves out a window the
        // person's role is refused (an editor was proposed Prompts).
        // 1275 -> 1130 on 2026-12-24: what a turn has run, and how the chat and
        // the planner are told, moved to SkillTrail.
        // 1130 -> 904 on 2026-12-26: what the model is told of the
        // conversation before a message moved to ConversationMemory.
        'semitexa-os/src/Application/Service/SkillLoopRunner.php' => [30, 904],
        'semitexa-webhooks/src/Domain/Model/OutboundDelivery.php' => [35, 155],
        // 932 -> 935 on 2026-10-04: the route's `exposure` (Public | Hug) is read
        // and passed through like sseGateModel. No new method.
        // 34/954 -> 32/881 on 2026-10-07: the route bucket key and the
        // override-chain election moved to RouteOverrideChain.
        'semitexa-core/src/Discovery/AttributeDiscovery.php' => [32, 881],
        'semitexa-media/src/Domain/Model/MediaVariant.php' => [33, 261],
        'semitexa-weave/src/Application/Service/GraphStore.php' => [32, 685],
        'semitexa-webhooks/src/Domain/Model/InboundDelivery.php' => [32, 122],
        'semitexa-platform-settings/src/Application/Service/SettingsStore.php' => [26, 439],
        // 31/443 -> 32/471 on 2026-09-18, and this one DOES add a method, so it
        // is a decision rather than a recording.
        //
        // refusedForwardedProto() reports the scheme a proxy claimed and this
        // request did not believe. It belongs here and nowhere else: the trust
        // check it depends on, isTrustedForwardedRequest(), is private to this
        // class, and moving the accessor out would mean exposing the trust
        // decision itself — a worse API for a smaller file.
        //
        // Most of the 28 lines are the docblock, because the thing worth
        // recording is WHY a silent refusal needed a name: core#102 documented
        // this exact failure mode, shipped TRUSTED_PROXIES as the remedy, and
        // production was still serving Secure-less cookies over HTTPS months
        // later because nothing ever said the remedy was needed.
        // 32/471 -> 33/501 on 2026-09-18: getServedPath(), the path the client
        // asked for, beside getPath(), the path the ROUTER matched. They part
        // company as soon as the locale layer strips a URL prefix, and the
        // shell envelope was reporting the second — so /ka/gallery answered
        // url=/gallery, the client pushState'd it, and the visitor's next
        // reload came back in another language. Most of the 30 lines are the
        // docblock saying which question each method answers, because getting
        // that wrong is silent until somebody reloads.
        // 33/501 -> 34/541 on 2026-09-18, from code review:
        // isUsableTrustedProxyEntry(). A doctor check was calling a
        // TRUSTED_PROXIES list healthy because it COUNTED the entries — and
        // `not-an-ip,172.18.0.0/99` is two entries that match no peer, ever,
        // while the app goes on dropping X-Forwarded-Proto. The shape test now
        // lives beside the matcher that has to agree with it, and
        // ipMatchesEntry() calls it first so the two cannot drift.
        'semitexa-core/src/Request.php' => [33, 470],
        // 206 -> 207: one @param line for the same Closure-or-array contract.
        // +6/+2 lines on 2026-09-13, ep-phpstan-baseline-burndown: `@param
        // array<...>` on methods that had none. These are DOCBLOCKS, and they
        // pay for themselves at a 2:1 rate — AsyncResourceSseServer is six thin
        // delegates whose targets already declared the shape, so each missing
        // annotation was TWO errors: the annotation itself and the argument
        // type at the delegation. Six lines, twelve errors, no new methods.
        // +1 on 2026-10-17: the same @param on deliver(), the last delegate without it.
        'semitexa-ssr/src/Application/Service/Async/AsyncResourceSseServer.php' => [31, 214],
        // 762 -> 216, 29 -> 10 on 2026-10-04: the per-feed held-open stream and
        // its subscribe/unsubscribe/re-hydrate header intake are gone — feeds
        // ride KISS and are controlled through HUG (FeedStreamControl).
        'semitexa-ssr/src/Application/Handler/PayloadHandler/AbstractSseFeedHandler.php' => [10, 216],
        // Newly recorded on 2026-09-11, at 24/709: it crossed the 700-line
        // threshold by nine lines, and every one of them is the guard that
        // stops a partial write from RESURRECTING a deleted row. Table::set()
        // creates a row on a key it does not have, all four writers here check
        // and write as two steps, and no lock spans the two — so a remove()
        // landing between them used to leave a fragment holding a slot in a
        // fixed-size table forever.
        //
        // Recorded rather than trimmed to fit. The class is a genuine outlier
        // and extracting the row lifecycle out of it is worth doing, but not by
        // deleting the explanation of a correctness guard to buy nine lines —
        // that is how the guard gets removed by the next reader who cannot see
        // what it is for.
        // 709 -> 718 on 2026-09-11, still 24 methods. Review pointed out that
        // the guard reported a row that VANISHED mid-update and a write that
        // FAILED with the same `false`, and all four writers turned both into a
        // DeferredRenderingException — so a consumed request racing its own
        // last slot made the renderer log a failed finalisation and abandon the
        // rest. The three outcomes are now distinct and the nine lines are the
        // sentence explaining which is which.
        // 24/718 -> 25/747 on 2026-11-03: fits() lets the renderers ask whether a
        // deferred request can be stored (context and snapshot) and render inline
        // instead of a 500 on a long request URL (HTTP edge probe).
        'semitexa-ssr/src/Application/Service/Isomorphic/DeferredRequestRegistry.php' => [22, 692],
        // NEW on 2026-09-17, at 701 lines, and recorded rather than trimmed.
        // The class did not gain a method or a branch: `slot.resolve` stopped
        // being a begin/end pair and became a mark carrying its own duration,
        // because this is the path that resolves slots CONCURRENTLY — one
        // coroutine per slot, all sharing the request's tracer — and a span
        // stack matched by name cannot survive that. The increase is the
        // paragraph saying so, at the one place a later reader would otherwise
        // "restore" the pair.
        // 701 -> 709 on 2026-09-24, recorded deliberately: each of its seven
        // catch-alls now lets a coroutine cancellation keep unwinding (one line
        // each, SseSessionCoroutines::rethrowIfCancellation) instead of logging
        // it as a failed slot and carrying on in a cancelled coroutine.
        // 709 -> 769 on 2026-10-06, recorded: deferred components render
        // concurrently (a session coroutine each, a channel, a spawn-failure
        // guard and a pop timeout) and every render first establishes the
        // page's visitor (tk-ls-kiss-visitor). The visitor itself was split out
        // into KissVisitor and the per-instance render folded into its closure
        // to keep the count at 14.
        // 769 -> 774 the same day: each deferred component render is timed into
        // the page's timeline (tk-ls-timeline; a no-op outside development).
        'semitexa-ssr/src/Application/Service/DeferredBlockOrchestrator.php' => [14, 774],
        // 842 -> 862 on 2026-10-22, recorded: the pool joins an open test
        // transaction (pop, push, discard) — every Co\run() leaves the hooks on,
        // so in a test process it serves plain CLI code, and its own
        // connections committed. The logic lives in SharedTestTransaction.
        'semitexa-orm/src/Adapter/ConnectionPool.php' => [27, 862],
        // 765 -> 764 on 2026-09-24: page finalization moved to PageDocumentFinalizer.
        // 764 -> 786, 25 -> 26 on 2026-10-06, recorded: a page with no deferred
        // slot stores its deferred request only after rendering, and only when
        // a deferred component rendered (storeDeferredRequest, shared by both
        // paths) — instead of serializing the context on every page.
        // 786 -> 799 on 2026-10-30, recorded: docblocks only. The methods a
        // page response calls (pageTitle, seo*, render*, auto-render) join the
        // @api surface (stability contract); no code line was added.
        // 799 -> 808 on 2026-11-03, NO NEW METHOD: a context or snapshot too big to
        // store renders inline (DeferredRequestRegistry::fits) instead of a 500.
        'semitexa-ssr/src/Application/Service/Http/Response/HtmlResponse.php' => [26, 808],
        // 771 -> 779 on 2026-09-06, recorded deliberately: the trace buffer
        // became a ring that keeps the LAST events, so the capped-trace notice
        // now has to say WHICH end was cut, and the root coroutine is read from
        // the file rather than guessed from the first surviving span. No new
        // method; the class is no more tangled than it was, just eight lines
        // longer for two things it previously got wrong.
        // 24/779 -> 26/822 on 2026-09-24, recorded deliberately: the waterfall
        // now says what the request ANSWERED (a status badge in the header and
        // on each list row) and what each mark carries (the exception class,
        // the mapped status) on the row itself. A 500 read exactly like a 200
        // before. Two small presentation helpers, statusBadge() and
        // markSays(); rendering is this class's whole job, so they belong here.
        // 822 -> 824 (review, dev#107): status badges failed 4.5:1 contrast on
        // the light theme — one CSS line of light-theme hues and its comment.
        'semitexa-dev/src/Application/Service/Trace/TraceHtmlRenderer.php' => [26, 824],
        // Newly recorded on 2026-09-11 at 25/713, crossing the 700-line line
        // from 684. The command now has to report a verdict that distinguishes
        // "every required target ran" from "nothing objected", so it carries
        // completed(), an incomplete count in the trace summary, and an exit
        // code that fails on an incomplete run rather than only on a failing
        // one. That is the point of the change, and it is the part that cost
        // the lines.
        //
        // Recorded rather than split: the growth is one concern, not a second
        // one moving in. If this file is split later it should be along the
        // envelope/trace seam, which is a deliberate refactor and not something
        // to do under the pressure of a budget number.
        //
        // 25/713 -> 25/719 on 2026-09-13, in review of dev#83: an accepted
        // violation is no longer subtracted silently. The envelope now carries
        // the `accepted` block whole — which rule, in which file, and the reason
        // it was allowed — because a verdict of `pass` that quietly ignored a
        // known violation reads exactly like one with nothing to ignore. Six
        // lines, NO NEW METHOD.
        //
        // 25/719 -> 25/731 on 2026-09-13: the `--dirty` flag. The scan itself
        // is NOT here — it grew this file to 30/882 inline, the ratchet said so,
        // and it moved to DirtyWorkspaceScanner, which is where a thing that
        // knows about git repositories belongs anyway. What is left is the
        // option, two call sites and the comments explaining why the answer
        // carries its own reach. METHOD COUNT UNCHANGED at 25.
        // 25/731 -> 25/750 on 2026-09-13, in self-review of the same flag: a
        // clean tree now gets its own verdict instead of the generic "pass
        // --files, --git-ref, --diff-stdin or --dirty" error, which told the
        // caller to do the thing they had just done and exited 1 on every
        // clean checkout. Nineteen lines, most of them the comment saying why
        // it is neither a pass nor a failure. METHOD COUNT UNCHANGED at 25.
        // 750 -> 761 in review of dev#84: the empty --dirty answer now honours
        // the output mode. Default mode is NDJSON dispatched by `kind`, and
        // emitting the single-envelope shape there handed such a consumer a
        // record it could not place. Eleven lines for the second shape and the
        // comment. METHOD COUNT UNCHANGED at 25.
        //
        // 25/761 -> 19/669 in review of dev#84, the first entry here to go
        // DOWN. Two more facts had to reach both output shapes — renames, and
        // the dirty scan in NDJSON — and the pattern was by then unmistakable:
        // every one of the growth notes above is a fact added to one shape and
        // then, separately, to the other, and twice it reached only one and was
        // caught in review rather than by anyone reading the output. So the
        // five methods both builders shared moved out to
        // VerifyReportSerializer, which is pure and has one definition per
        // fact. The command is left with argument handling, dispatch and the
        // exit code.
        //
        // 669 -> 691 in the same review round: the clean `--dirty` answer
        // returned BEFORE maybeAppendToTrace(), so a workflow running
        // `ai:verify --dirty --trace=<id>` recorded nothing for the run at all
        // and the trail read as a step nobody took. It now builds an empty plan
        // and appends like every other answer, in both output modes. Twenty-two
        // lines, METHOD COUNT UNCHANGED at 19.
        //
        // 691 -> 705, same round: dedupe() was first-wins, so combining
        // `--files=<renamed destination>` with `--dirty` named one path twice
        // and the scanner's rename lost to the hand-written modification --
        // taking `originalPath` with it, which is what ContractMoveResolver
        // needs to find consumers of the old contract. It now merges the
        // richer entry in. Eighteen lines, METHOD COUNT UNCHANGED at 19.
        // 709 -> 740 in review of dev#84, three reviewer-found correctness
        // fixes and their reasons. The clean `--dirty` answer now carries
        // `completed`, `counts` and `restart` off VerifyReportSerializer — it
        // was the one answer missing them, so a consumer reading the stable v1
        // schema had to special-case it. And dedupe() learned that a deletion
        // never wins over a record of a live file: `D path` then `?? path` is
        // a file staged for deletion and written again, and keeping only the
        // deletion made the planner skip a file sitting right there.
        // METHOD COUNT UNCHANGED at 19.
        // 738 -> 745, 2026-11-02: a pass over `--files=A` held "for the tree in
        // front of you" while B beside it was never read. The rule and the
        // wording live in UnselectedChanges; the command gains its one call
        // and a parameter to the envelope and NDJSON writers, typed (review of
        // dev#187: the untyped one failed phpstan's argument.type). METHOD COUNT UNCHANGED at 19.
        // 745 -> 749, 2026-11-02 (bench-verify-bare-errors): a run that names no
        // scope verifies the working tree as --dirty instead of failing.
        // 749 -> 761, 2026-11-07 (tk-sees-page-in-browser): --list-pages, and the
        // routes it is planned from injected; the selection lives in PageCheckTargets.
        'semitexa-dev/src/Application/Console/Command/AiVerifyCommand.php' => [19, 761],
        // FIRST RECORDING, 2026-09-13: this crossed the 700-line threshold in
        // review of dev#84 and the ratchet said so. The addition is a refusal:
        // `--preview` with `--expect-field` resolved the target, returned
        // SUCCESS and evaluated no expectation, so a caller relying on the
        // documented failure exit for an assertion got a green run that
        // verified nothing. Recorded rather than extracted because the class is
        // one command with one flow; if it grows again, the envelope-building
        // half is the seam — the same one VerifyReportSerializer was cut along.
        'semitexa-dev/src/Application/Console/Command/AiInvokeCommand.php' => [18, 713],
        // FIRST RECORDING, 2026-09-16: crossed the 700-line threshold during the
        // review round on dev#90, at 20 methods — two thirds of the way to the
        // method threshold it never approached. Every line of the growth is the
        // same shape: a reviewer named a PHP construct the token scan read
        // wrongly, the guard for it is one or two lines, and the sentence saying
        // WHICH construct and what it did instead is the rest. `use function A\B,
        // C\D;` carries its kind across the comma while `use A\{function b, C};`
        // does not; `{` opens a match arm and also a closure body, and only one
        // of them is an enclosing expression; `=>` binds an array key and also a
        // match arm, and only one of them is an assignment.
        //
        // Recorded rather than trimmed, and the comments are the reason. This
        // rule's entire failure history is someone loosening a predicate that
        // looked arbitrary — `unpromptedMessage` was reported because "contains
        // prompt" read as obviously equivalent to "is a prompt". A guard whose
        // note has been deleted to buy lines is the next loosening waiting to
        // happen, and the file is already the one place in the repo that
        // remembers why each one is there.
        //
        // If it grows again the seam is real and not a budget dodge: the token
        // walking (targetBefore/assignmentTargets and the brace and `=>`
        // questions under them) is a PHP-shape reader with no opinion about
        // prompts, and detect() plus the corroboration predicates are the rule.
        // CatalogPromptDeclarations was already cut along that line.
        'semitexa-dev/src/Application/Service/Ai/Verify/Mechanism/HeredocPromptDetector.php' => [20, 715],
        'semitexa-dev/src/Application/Service/Ai/Verify/Structure/ModuleStructureValidator.php' => [22, 1092],
        // 865 -> 882 on 2026-09-18, seventeen lines, NO new method: the
        // SqlIdentifier sweep, which costs most here because the DDL builders
        // interpolate several identifiers per statement AND carry a dialect —
        // SqlIdentifier::quote($name, $q) with the ANSI quote on the SQLite
        // branch. A "CREATE TABLE `%s`" that was one interpolated string is now
        // a quote call and a concatenation.
        //
        // The last two of the seventeen came from a self-review, and are the
        // reason this number was recorded twice: the sweep left four
        // "ALTER TABLE {$q}{$name}{$q}" behind, and the rule guarding it
        // reported the tree clean because it only read String_ nodes. An
        // interpolated string is a different node, and one that carries no
        // literal backtick at all when the quote character lives in $q.
        // 20/817 -> 18/767 on 2026-12-29: ForeignKeyPlan plans the foreign keys.
        'semitexa-orm/src/Application/Service/Sync/SyncEngine.php' => [18, 767],
        // 912 -> 915 on 2026-09-06: the `?cursor=` parameter became conditional
        // on the route's declared pagination modes, and turning one unconditional
        // statement into an if costs two lines that no wording can remove. No new
        // method; the class is no more tangled than it was.
        'semitexa-api/src/OpenApi/Route/ResourceRouteSchemaGenerator.php' => [20, 915],
        // 742 -> 747 on 2026-09-26, NO NEW METHOD: worker-wide statics now
        // declare their lifetime (core 30e2b35).
        // 20/747 -> 21/795 on 2026-11-02 (tk-discovery-reports-dropped-classes):
        // unloadableClasses() and the shared set behind it, so a scan says which
        // classes it could not inspect. The two drops that recorded nothing now
        // record why. The state lives beside the attribute cache it describes.
        // 21/795 -> 22/815 on 2026-11-16 (tk-contracts-list-test-order-dependent):
        // followProjectRoot() and the root the instance's own state was read
        // under. An instance kept its classmap across a root change and answered
        // the new root from the old map, into the new root's shared bucket, so a
        // worker container first built under a test fixture root found no
        // commands for the rest of the process. The check belongs where the state is.
        // 768 -> 728 on 2026-12-28 (core#361): the walk of the tree and the rule for a test's file are SourceFiles' now.
        'semitexa-core/src/Discovery/ClassDiscovery.php' => [19, 728],
        // NEW on 2026-09-26, at 735 -> 781 lines, recorded rather than trimmed.
        // #[InjectAsFactory] now injects the generated Factory* class chosen by
        // the property's declared type, and a worker-scoped service runs
        // initialize() only AFTER its factories are injected (core #167 review).
        // Both are ordering rules of the build graph and belong where it is built.
        // 21/781 -> 22/829 on 2026-09-27: defersInitialization() (core 8192682,
        // #167 review) — a service that injects one whose initialize() waits for
        // its factories now waits too, in dependency order. Same ordering rule
        // of the build graph, so it stays where the graph is built.
        // 22/829 -> 18/679 on 2026-11-23: the resolver build left with the
        // resolvers (buildResolvers, createInstanceWithConstructor,
        // getResolverClassForContract, isResolverClass): the registry alone
        // decides the active implementation (d-20261123-di-registry-one-source).
        'semitexa-core/src/Container/GraphBuilder.php' => [18, 679],
        // 709 -> 713, 2026-11-02 (phpstan burn-down): a discovered class that
        // does not load is reported instead of a ReflectionException, and the
        // class-string guards it needs are declared. Relations became a typed
        // RelationDefinition, which took lines out. METHOD COUNT UNCHANGED at 20.
        // 20/713 -> 21/748 on 2026-11-02 (tk-discovery-reports-dropped-classes,
        // orm#105): reportUninspected() turns the classes discovery could not
        // inspect into an error (the class's own attributes declare #[FromTable],
        // on the synced connection, or its source cannot be read) or a named
        // warning. The source parsing lives in DeclaredClassAttributes.
        // 21/748 -> 20/618 on 2026-12-29: RelationKeys gives the schema its foreign keys.
        'semitexa-orm/src/Application/Service/Schema/SchemaCollector.php' => [20, 618],
        // 827 -> 831 on 2026-09-14: lint:mechanisms joined the KIND_SERVICE row
        // when the prompt.catalog detector landed, and the four lines are the
        // comment saying why — a detector no kind schedules never runs and reads
        // exactly like a passing check, which is the mistake this map has made
        // before. The row edit itself costs nothing. NO NEW METHOD: still 19.
        // 831 -> 843 the same day, from review: that row also scheduled the lint
        // for package paths it cannot scan, which is the SAME mistake from the
        // other side — a target that runs, examines nothing in the diff, and
        // passes. The guard is inlined in the loop rather than extracted, which
        // is why the method count is unchanged; a predicate this small reads
        // better where it acts than as a twentieth method on this class.
        // 843 -> 847 from review: lint:mechanisms joined the HANDLER row too,
        // since a handler can inline a heredoc straight into an LLM call and a
        // diff holding only a handler would otherwise pass standard
        // verification. Four lines of comment, no new method.
        // 847 -> 850: the listener row joined the handler and service rows for
        // the same reason — a listener can call an LLM with an inline heredoc,
        // and the execution shape decides, not the directory. Three lines of
        // comment, no new method.
        // 850 -> 859: nine lines recording WHY lint:mechanisms is not on the
        // catch-all kind. It was tried — a module console command calling an LLM
        // is a real gap — and it wedged the suite, because KIND_PHP_OTHER is what
        // the verify tooling's own fixtures classify as, so plans built in tests
        // started executing a real shell-out lint. A reverted experiment that
        // leaves no trace invites the next person to repeat it.
        // 859 -> 864: the application-root guard is anchored rather than a
        // substring, since the lint scans the REPOSITORY-ROOT src/modules and a
        // package path containing that segment is not somewhere it looks.
        // 864 -> 870: lint:inline-script joined the handler and template rows,
        // plus the six lines saying why it is scheduled by those two kinds and
        // what makes it different from every other lint here — it is the only
        // one whose subject fails in a BROWSER, on a consumer that enforces a
        // policy, and never on the server where the rest of this plan looks.
        // 870 -> 875: lint:deferred-slots joined the resource and template rows,
        // and the four lines saying why a slot resource schedules a TEMPLATE
        // audit — `deferred: true` is a claim the resource cannot make true on
        // its own, and the file that would make it true is a different one.
        // 875 -> 880: a row for KIND_COMMAND, and the four lines saying why the
        // catch-all could not carry it — putting lint:mechanisms on
        // KIND_PHP_OTHER was tried, and it wedged the suite at ~427/8500
        // because that is the kind the verify tooling's own fixtures classify
        // as. A reverted experiment that leaves no trace invites the repeat.
        // 880 -> 907: a DELETED file now still schedules the whole-tree lints.
        // The skip was a hole in the case lint:deferred-slots exists for —
        // delete the template that called layout_slot_deferred and the
        // resource still declaring `deferred: true` is a lie with no file
        // left to notice it. A CROSS_FILE_LINTS constant, its docblock, the
        // branch and the comment saying why almost nothing else applies.
        // 907 -> 939, 19 -> 20 methods: a RENAME is a deletion of the old path
        // as well as a change to the new one, and only the new one was ever
        // classified. Rename the template holding the sole
        // layout_slot_deferred() call to something that is not a template and
        // the whole-tree audit was never scheduled — the same hole as a plain
        // deletion, wearing a different status. One method for the old side,
        // and the comment saying why the status is not enough to spot it.
        // semitexa-orm's write engine crossed the threshold in the ORM audit
        // (PR #70): tenant scope now travels with every aggregate write, and
        // #[SoftDelete] finally does something. Recorded rather than trimmed —
        // the audit itself names extracting tenant guards, SQL mutation
        // compilation and relation persistence as the follow-up, and that is a
        // refactor with its own risk, not a line-count exercise to be done
        // under a security fix.
        // 886 -> 939, 34 -> 35: the version is read and locked BEFORE a
        // cascade delete removes owned children. Without a TransactionManager
        // nothing rolls back, so a stale root used to throw after the children
        // were already gone — and gone for good. One method and the paragraph
        // saying why the guarded DELETE alone was not enough.
        // 939 -> 947 on 2026-09-17, also no new method. Two sites now test
        // `$metadata->versionProperty !== null` beside the expectedVersion()
        // check, because the two being tied is a fact about that method's
        // body and not about these types — phpstan could not see it and was
        // passing `string|null` into a `string` parameter. The added lines are
        // the second condition and the paragraph saying why it is not
        // redundant, which is the thing a later reader would otherwise delete.
        // 947 -> 948 on 2026-09-18, one line, NO new method: the SqlIdentifier
        // sweep, same as ResourceModelQuery above.
        // 948 -> 956 on 2026-09-27, NO new method: owned children whose
        // relation was never loaded are left alone on save (orm 9bd9ba0) — the
        // guard and the paragraph saying why a skipped relation is not a delete.
        // 956 -> 1016 and 35 -> 37 methods on 2026-09-28: multi-master
        // replication capture (ADR 0001, semitexa-ledger). A #[Replicated]
        // root is locked and read before the write and read back after it, on
        // the write's own transaction — the two new methods are exactly those
        // two steps, because they need this class's private primary-key and
        // property access. The capture logic itself lives in
        // ReplicationCapture; what landed here is the calls and why the lock
        // orders the clocks.
        // 37/1016 -> 38/1031 on 2026-10-06 (tk-rs-crud-runtime): write(), one
        // public resource-level write that insert/update/delete now share, so a
        // CRUD screen over a model with no domain class keeps tenancy, version,
        // relations and the change event. It needs the private write path.
        // 38/1031 -> 39/1043 on 2026-10-27: boundPrimaryKey(). Delete, soft
        // delete, the version and tenant pre-checks and the cascades bound a
        // UUID key as its text against BINARY(16) and matched nothing
        // (platform_user's delete never worked); ten sites now bind it as
        // insert and update do, through one method saying why.
        // 39/1043 -> 40/1082 on 2026-11-14, deliberately: upsert() joins insert/update at
        // the one write chokepoint (tenant stamping, the transaction, the change event),
        // as a 30-line method; its key rules, statement and read-back live in
        // AggregateUpsert, not here (orm-gap-1-repository-upsert).
        'semitexa-orm/src/Application/Service/Persistence/AggregateWriteEngine.php' => [40, 1082],
        // Newly recorded on 2026-09-24 at 21/704, crossing 700 from 697. Moving a
        // task to in_progress now claims it for the agent session running the
        // command, and refuses a task another live agent holds (--take-over
        // otherwise) — the one place two agents in one checkout meet on the
        // same work. The logic is TaskClaim's; what landed here is the call,
        // its refusal, and the option. No new method.
        // 704 -> 707 on 2026-10-17: the command agents run most tells them what
        // the other agents changed in the backlog (one call, two imports). The
        // recording lives in the stores and BacklogActivity, not here.
        // 707 -> 671 on 2026-11-06: what to run next moved to TaskNextCommands to make
        // room for --phase; the rules of filing live in TaskFiling.
        // 671 -> 685 on 2026-11-21, deliberately: the stabilization mode
        // (ai:decision stabilization-2026-11). What landed here is --blocker and
        // --evidence, the injected DecisionStore and one call each in start and
        // update; the rule is TaskFiling's, the mode Stabilization's. No new method.
        // 685 -> 691 on 2026-12-01, deliberately: a task's spec is a field of its own
        // (tk-task-spec-frozen-at-approval). What landed here is the --spec option,
        // one read of it in start and in update, and its place in the trace; what
        // the spec means (its hash, the change since approval, the view) is Task's.
        // No new method.
        // 691 -> 707 on 2026-12-01, deliberately: acceptance scenarios
        // (tk-acceptance-scenarios-bound-to-proof). What landed here is three
        // options (--accept, --proves, --unproved), one read of each, and the
        // refusal of claims that are not for a close; the rules are
        // TaskAcceptance's and AcceptanceClaims'. No new method. The class has now
        // grown at every task that gave `ai:work` an option: moving the options
        // and their parsing out is the ticket tk-ai-work-command-options-split.
        // 707 -> 712 in the review of that PR: a close the proof under the lock does
        // not support is refused (the try/catch around the write), and the gate
        // judges the task as the update would write it. No new method.
        // 712 -> 713: scenarios are not edited in the call that closes a task (Fable's review).
        // 713 -> 655, 20 -> 18 methods: the options and their reads moved to
        // AiWorkOptions (tk-ai-work-command-options-split), no behaviour moved.
        'semitexa-dev/src/Application/Console/Command/AiWorkCommand.php' => [18, 655],
        // 933 -> 936 on 2026-10-07: lint:components joined the plan — one row
        // for the new component kind and one entry in each of the cross-file
        // and all-lints lists (the template row only grew a name). Data, not
        // logic: no method, no branch.
        // 936 -> 937 on 2026-10-08: lint:transport-doors joined ALL_LINTS, so a
        // broad run that promises every lint runs the KISS/HUG door guard too.
        // 937 -> 940 on 2026-10-14: lint:ui-contracts joined the template and
        // component rows and both lists, with a one-line reason. Data only.
        // 940 -> 941 on 2026-11-07: lint:css-tokens joined the template row and took
        // a row of its own for stylesheets. Data only.
        // FIRST RECORDING, 2026-11-07 (tk-sees-page-in-browser): the page check's one
        // dispatch line took it to 700. Each target type is one match arm here; the
        // checks themselves live in their own classes (E2eSpecResultCheck, PageCheckResult).
        // 700 -> 703, 2026-11-20 (tk-verify-reads-no-github-workflow), recorded
        // deliberately: the actionlint arm and the binary seam its tests use; the
        // check and the tool live in ActionlintCheck and ActionlintTool.
        // 703 -> 679, 2026-11-20 (idea-application-job-folder): the module_structure
        // result moved to ModuleStructureCheck, which also splits warnings from errors.
        // 679 -> 683, 2026-12-18 (idea-consumer-install-has-no-phpstan-so-verify-never-passes),
        // recorded deliberately: the absent-analyser branch of phpstan_di; the decision and its
        // messages live in PhpstanRunner::absence().
        'semitexa-dev/src/Application/Service/Ai/Verify/VerificationExecutor.php' => [19, 683],
        // 941 -> 943, 2026-11-07 (tk-sees-page-in-browser): the routes for the page targets.
        // 943 -> 946, same day (review dev#216): lint:css-tokens joins the cross-file and broad lists.
        'semitexa-dev/src/Application/Service/Ai/Verify/VerificationPlanner.php' => [19, 881],
        // 720 -> 728 on 2026-09-12: the mapped status is now named on the trace,
        // so an observer can tell a refusal from a crash — a gate declines by
        // throwing, and until this the two arrived as the same event. One
        // statement, one local to hold the response that was previously mapped
        // inline, and the six lines saying why. No new method; the file is no
        // more tangled than it was.
        // 730 -> 737 on 2026-09-24: the root span's end now carries the status
        // the request answered, so the observatory can count a 500 as an error
        // on untraced requests too. The rule itself lives in RequestOutcome; what
        // stays here is two locals recording which exit was taken, the escaped
        // one set before mapping so a mapper that throws still ends as a failure.
        // No new method. 737 -> 744 (review, core#147): the escape is recorded
        // only when mapping itself throws, not for every exception the mapper
        // answers — a try/catch around map + decorate. No new method.
        // 744 -> 659, 18 -> 16 on 2026-10-04: payload admission moved to
        // PayloadAdmission, shared by execute() and the new admit().
        // 659 -> 676, 16 -> 17 on 2026-10-06, recorded: establishVisitor() —
        // the visitor of an earlier request re-established for work done on
        // KISS — and reExecute() re-establishing the session BEFORE its auth
        // gate (a re-run used to resolve nobody; tk-ls-kiss-visitor).
        // 676 -> 686, 2026-11-02 (bench-html-form-validation-422): an HTML form
        // whose payload failed validation goes on to its handler's invalid()
        // when one answers it, decided once the response profile's handlers
        // are bound (review of core#214); the rules are PayloadAdmission's,
        // the run PipelineExecutor's. METHOD COUNT UNCHANGED at 17.
        'semitexa-core/src/Pipeline/RouteExecutor.php' => [17, 686],
        'semitexa-demo/src/Application/Service/DemoCatalogService.php' => [17, 825],
        'semitexa-platform-ui/src/Application/Service/Twig/PlatformUiTwigExtension.php' => [17, 806],
        'semitexa-core/src/Resource/ResourceExpansionPipeline.php' => [12, 707],
    ];

    /**
     * A class declaration, with modifiers in any order PHP 8.4 allows.
     *
     * The first draft matched only `final class` and `abstract class`. MEASURED
     * when that was reported: 465 classes in packages/ were invisible to this
     * guard, because `final readonly class` is the ordinary shape for a value
     * object here. A budget that cannot see most of the repository is not a
     * budget.
     */
    private const CLASS_PATTERN = '/^\\s*(?:(?:final|abstract|readonly)\\s+)*class\\s/m';

    /**
     * A method declaration. Visibility is not always first: `abstract public
     * function` and `final public static function` both appear in src/, and the
     * first draft counted neither — 26 files were undercounted, one of them
     * reporting 1 method where it has 17.
     */
    private const METHOD_PATTERN = '/^\\s*(?:(?:final|abstract|public|protected|private|static)\\s+)+function\\s/m';

    /** Slack before a shrink is treated as a real reduction rather than an edit. */
    private const SHRINK_TOLERANCE_LINES = 40;
    private const SHRINK_TOLERANCE_METHODS = 3;

    /**
     * The matchers themselves, pinned against real declaration shapes.
     *
     * Narrowing them does NOT fail the three budget tests — a blind matcher
     * sees fewer classes, so nothing new appears unlisted and everything
     * recorded looks unchanged. That is exactly how the first draft shipped
     * missing 465 classes. The patterns need their own test.
     */
    #[Test]
    public function the_matchers_recognise_the_declarations_this_codebase_uses(): void
    {
        $classes = [
            'class Plain {',
            'final class Sealed {',
            'abstract class Base {',
            'readonly class Value {',
            'final readonly class ValueObject {',
        ];

        foreach ($classes as $declaration) {
            self::assertSame(
                1,
                preg_match(self::CLASS_PATTERN, $declaration),
                $declaration . ' must be seen as a class',
            );
        }

        $methods = [
            '    public function a(): void',
            '    protected static function b(): void',
            '    private function c(): void',
            '    abstract public function d(): void',
            '    final public static function e(): void',
            '    public static function f(): void',
        ];

        foreach ($methods as $declaration) {
            self::assertSame(
                1,
                preg_match_all(self::METHOD_PATTERN, $declaration),
                trim($declaration) . ' must be counted as a method',
            );
        }
    }

    /**
     * The same thing against a real file, because a fixture only proves the
     * regex reads its own examples. This class declares seventeen methods and
     * the first draft counted one.
     */
    #[Test]
    public function a_real_file_is_measured_the_way_a_reader_would_count_it(): void
    {
        $path = $this->packagesDir()
            . '/semitexa-platform-ui/src/Application/Service/Twig/PlatformUiTwigExtension.php';

        self::assertFileExists($path);
        [$methods] = $this->measureFile($path);

        self::assertGreaterThanOrEqual(
            17,
            $methods,
            'the method matcher is missing declarations a reader would count',
        );
    }

    #[Test]
    public function no_recorded_outlier_has_grown(): void
    {
        $grown = [];

        foreach (self::BUDGETS as $path => [$methods, $lines]) {
            $actual = $this->measure($path);
            if ($actual === null) {
                continue; // a deleted class is covered by the test below
            }

            if ($actual[0] > $methods || $actual[1] > $lines) {
                $grown[] = sprintf(
                    '%s: %d methods / %d lines, budget %d / %d',
                    $path,
                    $actual[0],
                    $actual[1],
                    $methods,
                    $lines,
                );
            }
        }

        self::assertSame(
            [],
            $grown,
            "These classes grew past their recorded size. Split them, or record the new number "
            . "deliberately (a package checked out from before its record fails here too: update it first):\n  - "
            . implode("\n  - ", $grown),
        );
    }

    /**
     * The half that keeps "done" honest: once a class is genuinely smaller, the
     * budget must come down with it.
     */
    #[Test]
    public function a_shrunken_outlier_lowers_its_budget(): void
    {
        $stale = [];

        foreach (self::BUDGETS as $path => [$methods, $lines]) {
            $actual = $this->measure($path);
            if ($actual === null) {
                $stale[] = $path . ': gone — remove it from the budget list';
                continue;
            }

            if ($actual[0] + self::SHRINK_TOLERANCE_METHODS < $methods
                || $actual[1] + self::SHRINK_TOLERANCE_LINES < $lines
            ) {
                $stale[] = sprintf(
                    '%s: now %d methods / %d lines, budget still %d / %d',
                    $path,
                    $actual[0],
                    $actual[1],
                    $methods,
                    $lines,
                );
            }
        }

        self::assertSame(
            [],
            $stale,
            "These budgets have room the class no longer needs — lower them, or the next "
            . "regrowth is invisible:\n  - " . implode("\n  - ", $stale),
        );
    }

    /**
     * A new class larger than everything recorded here would otherwise arrive
     * unnoticed: the two tests above only look at what is already listed.
     */
    #[Test]
    public function nothing_new_has_climbed_into_the_outliers(): void
    {
        $unlisted = [];

        foreach ($this->classFiles() as $path => [$methods, $lines]) {
            if (($methods >= 30 || $lines >= 700) && !array_key_exists($path, self::BUDGETS)) {
                $unlisted[] = sprintf('%s: %d methods / %d lines', $path, $methods, $lines);
            }
        }

        sort($unlisted);

        self::assertSame(
            [],
            $unlisted,
            "These crossed the outlier threshold without being recorded:\n  - "
            . implode("\n  - ", $unlisted),
        );
    }

    /** @return array{0: int, 1: int}|null */
    private function measure(string $path): ?array
    {
        $full = $this->packagesDir() . '/' . $path;

        return is_file($full) ? $this->measureFile($full) : null;
    }

    /** @return array<string, array{0: int, 1: int}> */
    private function classFiles(): array
    {
        $out = [];
        $dir = $this->packagesDir();

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace($dir . '/', '', $file->getPathname());
            // Source only: tests and resources carry their own shapes.
            if (!preg_match('#^[a-z0-9-]+/src/#', $path)) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match(self::CLASS_PATTERN, $source) !== 1) {
                continue;
            }
            $out[$path] = $this->measureFile($file->getPathname());
        }

        return $out;
    }

    /** @return array{0: int, 1: int} */
    private function measureFile(string $file): array
    {
        $source = (string) file_get_contents($file);

        return [
            preg_match_all(self::METHOD_PATTERN, $source),
            substr_count($source, "\n") + 1,
        ];
    }

    private function packagesDir(): string
    {
        return dirname(__DIR__, 4);
    }
}
