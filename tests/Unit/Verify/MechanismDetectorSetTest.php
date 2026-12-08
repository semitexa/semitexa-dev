<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Verify;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFile;
use Semitexa\Dev\Application\Service\Ai\Verify\ChangedFileClassifier;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\HandRolledDeferredDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\HandRolledLiveTransportDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\HeredocPromptDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\InlineEventHandlerDetector;
use Semitexa\Dev\Application\Service\Ai\Verify\Mechanism\MechanismDetectorInterface;

/**
 * The detectors added after the first rule proved the shape.
 *
 * Same discipline as the first: each positive case is paired with the cases it
 * must stay quiet on, because the expensive failure here is not a missed finding
 * — it is a wrong one, which teaches everybody to skip the whole channel.
 */
final class MechanismDetectorSetTest extends TestCase
{
    /** @param list<string> $lines */
    private static function transport(array $lines): array
    {
        return (new HandRolledLiveTransportDetector())->detect('module.js', $lines);
    }

    /** @param list<string> $lines */
    private static function inline(array $lines): array
    {
        return (new InlineEventHandlerDetector())->detect('page.html.twig', $lines);
    }

    #[Test]
    public function an_event_source_opened_by_hand_is_reported(): void
    {
        // The highest-precision signal in the set: EventSource exists for one
        // purpose, so its presence in application code is not ambiguous.
        $findings = self::transport(["const es = new EventSource('/live/feed');"]);

        self::assertCount(1, $findings);
        self::assertSame('ssr.transport', $findings[0]->capabilityId);
        self::assertStringContainsString('EventSource', $findings[0]->evidence);
    }

    #[Test]
    public function a_hand_opened_web_socket_is_reported(): void
    {
        self::assertCount(1, self::transport(["const ws = new WebSocket('wss://host/x');"]));
    }

    #[Test]
    public function a_timer_around_a_request_is_reported_as_polling(): void
    {
        $findings = self::transport([
            'setInterval(async () => {',
            "  const res = await fetch('/orders/count');",
            '  render(await res.json());',
            '}, 5000);',
        ]);

        self::assertCount(1, $findings);
        self::assertStringContainsString('polling', $findings[0]->evidence);
        self::assertSame(1, $findings[0]->line);
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function namedCallbacksThatFetch(): iterable
    {
        $above = array_merge(
            ['async function refresh() {', "  const res = await fetch('/events/live');", '  render(await res.json());', '}'],
            array_fill(0, 30, '// ...'),
            ['setInterval(refresh, 2000);'],
        );
        yield 'declared above, passed by name' => [$above, 35];

        $below = array_merge(
            ['setInterval(() => load(), 5000);'],
            array_fill(0, 30, '// ...'),
            ['const load = async () => {', "  const res = await fetch('/orders/count');", '  render(await res.json());', '};'],
        );
        yield 'declared below, called from an arrow' => [$below, 1];
    }

    /** @param list<string> $lines */
    #[Test]
    #[DataProvider('namedCallbacksThatFetch')]
    public function a_timer_whose_named_callback_fetches_is_reported_wherever_the_callback_is(array $lines, int $timerLine): void
    {
        $findings = self::transport($lines);

        self::assertCount(1, $findings);
        self::assertSame($timerLine, $findings[0]->line);
        self::assertStringContainsString('polling', $findings[0]->evidence);
    }

    #[Test]
    public function a_timer_whose_named_callback_only_animates_is_left_alone(): void
    {
        $lines = array_merge(
            ['function tick() {', '  seconds -= 1;', '  label.textContent = String(seconds);', '}'],
            array_fill(0, 30, '// ...'),
            ['setInterval(tick, 1000);'],
            array_fill(0, 30, '// ...'),
            ["function save() { return fetch('/save', { method: 'POST' }); }"],
        );

        self::assertSame([], self::transport($lines), 'the fetch is in another function, not the one the timer repeats');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function namedCallbacksThatDoNotFetch(): iterable
    {
        yield 'a brace in a string stretches nothing' => [[
            'function tick() {',
            "  label.textContent = '{';",
            '  seconds -= 1;',
            '}',
            "function save() { return fetch('/save'); }",
            'setInterval(tick, 1000);',
        ]];
        yield 'an expression arrow ends at its statement' => [[
            'const tick = () => render(seconds--);',
            "function save() { return fetch('/save'); }",
            'setInterval(tick, 1000);',
        ]];
        yield 'a commented-out request is no request' => [[
            'function tick() {',
            "  // fetch('/old-endpoint')",
            '  seconds -= 1;',
            '}',
            'setInterval(tick, 1000);',
        ]];
        yield 'an expression arrow with no semicolon ends at its line' => [[
            'const tick = () => render(seconds--)',
            "function save() { return fetch('/save'); }",
            'setInterval(tick, 1000);',
        ]];
        yield 'a brace in a block comment over lines opens nothing' => [[
            'function tick() {',
            '  /*',
            '  {',
            '  */',
            '}',
            "function save() { return fetch('/save'); }",
            'setInterval(tick, 1000);',
        ]];
        yield 'two declarations on one line are not guessed between' => [[
            'let seconds = 5;',
            "function setup() { function tick() { return fetch('/save'); } } function tick() { seconds--; }",
            'setInterval(tick, 1000);',
        ]];
        yield 'two declarations of the name are not guessed between' => [[
            'function panel() {',
            "  function refresh() { return fetch('/a'); }",
            '}',
            'function clock() {',
            '  function refresh() { seconds -= 1; }',
            '  setInterval(refresh, 1000);',
            '}',
        ]];
    }

    /** @param list<string> $lines */
    #[Test]
    #[DataProvider('namedCallbacksThatDoNotFetch')]
    public function a_named_callback_without_its_own_request_is_left_alone(array $lines): void
    {
        self::assertSame([], self::transport($lines));
    }

    #[Test]
    public function an_expression_arrow_chained_over_lines_that_fetches_is_reported(): void
    {
        $findings = self::transport(array_merge(
            ['const load = () => api',
             "  .get('/orders/count')",
             '  .then(() => fetch(url))',
             'function render() {}'],
            array_fill(0, 30, '// ...'),
            ['setInterval(load, 5000);'],
        ));

        self::assertCount(1, $findings);
        self::assertStringContainsString('fetch at line 3', $findings[0]->evidence);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function callbacksThatFetchPastAnAwkwardStart(): iterable
    {
        yield 'a destructured, defaulted parameter' => [[
            'function load({id} = {}) {',
            '  return fetch(url);',
            '}',
            'setInterval(load, 1000);',
        ]];
        yield 'a leading logical operator' => [[
            'const load = () => navigator.onLine',
            '  && fetch(url);',
            'setInterval(load, 1000);',
        ]];
    }

    /** @param list<string> $lines */
    #[Test]
    #[DataProvider('callbacksThatFetchPastAnAwkwardStart')]
    public function a_callback_whose_request_follows_an_awkward_start_is_reported(array $lines): void
    {
        self::assertCount(1, self::transport($lines));
    }

    #[Test]
    public function a_prefix_increment_on_the_next_line_starts_a_statement_of_its_own(): void
    {
        self::assertSame([], self::transport([
            'const tick = () => render(seconds)',
            '++updates && fetch(url);',
            'setInterval(tick, 1000);',
        ]));
        self::assertCount(1, self::transport([
            'const tick = () => render(seconds)',
            '  + fetch(url);',
            'setInterval(tick, 1000);',
        ]), 'a single + still continues');
    }

    #[Test]
    public function an_expression_arrow_that_fetches_is_reported(): void
    {
        $findings = self::transport(array_merge(
            ["const load = () => fetch('/orders/count').then(render);"],
            array_fill(0, 30, '// ...'),
            ['setInterval(load, 5000);'],
        ));

        self::assertCount(1, $findings);
        self::assertSame(32, $findings[0]->line);
    }

    #[Test]
    public function a_timer_with_no_request_is_left_alone(): void
    {
        // A countdown or an animation tick. Reporting it would be the rule
        // inventing an intent it cannot see.
        self::assertSame([], self::transport([
            'setInterval(() => {',
            '  seconds -= 1;',
            '  label.textContent = String(seconds);',
            '}, 1000);',
        ]));
    }

    #[Test]
    public function a_timer_far_from_an_unrelated_request_is_not_called_polling(): void
    {
        $lines = array_merge(
            ['setInterval(tick, 1000);'],
            array_fill(0, 30, '// ...'),
            ["submitButton.onclick = () => fetch('/save', { method: 'POST' });"],
        );

        self::assertSame([], self::transport($lines));
    }

    #[Test]
    public function an_inline_click_handler_is_reported(): void
    {
        $findings = self::inline(['<button onclick="save()">Save</button>']);

        self::assertCount(1, $findings);
        self::assertSame('ui.behavior', $findings[0]->capabilityId);
        self::assertStringContainsString('Content-Security-Policy', $findings[0]->evidence);
    }

    #[Test]
    public function any_event_attribute_is_matched_not_a_fixed_list(): void
    {
        // Regression: the first version enumerated nine event names and missed
        // `onmouseout` sitting one line below an `onmouseover` it did catch, in
        // a real module template. An enumeration of a growing vocabulary is
        // always one entry behind, so the match is generic.
        foreach (['onmouseout', 'onwheel', 'ondragstart', 'onpointerdown'] as $attribute) {
            $findings = self::inline(['<div ' . $attribute . '="go()"></div>']);
            self::assertCount(1, $findings, $attribute . ' must be reported');
        }
    }

    #[Test]
    public function short_lookalikes_are_not_mistaken_for_handlers(): void
    {
        // `once=` begins with "on" too. Requiring three more letters keeps it out
        // without reintroducing a hard-coded list.
        self::assertSame([], self::inline(['<div once="true"></div>']));
    }

    #[Test]
    public function data_attributes_that_merely_contain_on_are_not_matched(): void
    {
        // `data-onclick` and the framework's own `ui-on` are not inline
        // handlers. Matching them would fire on the correct solution.
        self::assertSame([], self::inline([
            '<button data-onclick="save">Save</button>',
            '<div ui-behavior="dropdown" ui-on:click="open"></div>',
        ]));
    }

    #[Test]
    public function every_detector_declares_the_extension_it_reads(): void
    {
        // The lint feeds files by extension; a detector that returned the wrong
        // one would simply never run, and would look like a passing check.
        $detectors = [
            new HandRolledDeferredDetector(),
            new HandRolledLiveTransportDetector(),
            new InlineEventHandlerDetector(),
            new HeredocPromptDetector(),
        ];

        foreach ($detectors as $detector) {
            self::assertInstanceOf(MechanismDetectorInterface::class, $detector);
            self::assertNotSame([], $detector->extensions());
            foreach ($detector->extensions() as $extension) {
                self::assertNotSame('', $extension);
                self::assertStringNotContainsString('.', $extension, 'extension is given without the dot');
            }
        }
    }

    #[Test]
    public function the_js_detectors_cover_every_extension_the_planner_calls_a_client_script(): void
    {
        // The planner and the detectors have to agree on what a client script
        // is. ChangedFileClassifier counts .js and .mjs alike, so a changed
        // .mjs scheduled this lint and the lint then scanned nothing — it
        // reported a pass having examined no files, which reads exactly like a
        // clean result. Pinned here because the two live in different files and
        // nothing else makes them meet.
        foreach ([new HandRolledDeferredDetector(), new HandRolledLiveTransportDetector()] as $detector) {
            self::assertSame(
                ['js', 'mjs'],
                $detector->extensions(),
                $detector::class . ' must read every extension the classifier treats as a client script',
            );
        }

        self::assertSame(
            ChangedFile::KIND_CLIENT_SCRIPT,
            (new ChangedFileClassifier())->classify('src/modules/Foo/public/js/app.mjs', 'M')->kind,
            'the premise of this test: the planner does treat .mjs as a client script',
        );
    }
}
