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
 * names the keys that appear only in some runs. AiCommandsDeclareOutputsTest
 * runs every declared command and compares the keys, so a declaration cannot
 * drift from the envelope; the commands not declared yet are listed there and
 * the list may only shrink.
 */
final class AiCommandContracts
{
    /**
     * @return array<string, array{use_when: string, outputs: array<string, string>, optional?: list<string>}>
     */
    public static function all(): array
    {
        return [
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
                    'warning' => 'An audit that could not be read, else null',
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
        ];
    }
}
