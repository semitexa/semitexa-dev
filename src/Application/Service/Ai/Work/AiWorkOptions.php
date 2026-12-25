<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Work;

use Semitexa\Dev\Application\Service\Ai\Decision\Stabilization;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * ai:work's options: what each one is, and how start and update read the ones
 * whose reading is more than a cast (tk-ai-work-command-options-split). They
 * lived in AiWorkCommand, which grew with each option (685 -> 691 -> 707).
 * No behaviour moved: the command still decides, this only defines and reads.
 */
final class AiWorkOptions
{
    public const ALLOWED_RISK = ['low', 'medium', 'high'];

    public static function define(Command $command): void
    {
        $command
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Task id (a-z, 0-9, -, _)')
            ->addOption('epic', null, InputOption::VALUE_REQUIRED, 'Epic id (required on start; on update, re-parents the task)')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Task title')
            ->addOption('recipe', null, InputOption::VALUE_REQUIRED, 'Recipe id (see ai:task)')
            ->addOption('risk', null, InputOption::VALUE_REQUIRED, 'Risk: ' . implode('|', self::ALLOWED_RISK))
            ->addOption('phase', null, InputOption::VALUE_REQUIRED, 'work | right | fast. Filed under right or fast, or under a bug recipe, it counts at once; other new work is an idea until ai:work:approve. In the stabilization mode (an active ai:decision ' . Stabilization::ID_PREFIX . '*) only a --blocker with --evidence counts at once')
            ->addOption('area', null, InputOption::VALUE_REQUIRED, 'The part of the project it belongs to, a word of your own (billing, shop): start and update set it, --area="" on update takes it away. list shows only the areas named (a comma list), ai:make-it --area takes only theirs')
            ->addOption('blocker', null, InputOption::VALUE_REQUIRED, 'The failed release criterion a finding is (start): ' . implode('|', TaskFiling::BLOCKERS) . '; needs --evidence')
            ->addOption('evidence', null, InputOption::VALUE_REQUIRED, 'The proof of a finding (start): "<command> => <its output>"; kept on the task\'s trace, and in its approval when it is a blocker')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Status: ' . implode('|', TaskStatus::all()) . ' (list accepts a comma list)')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED, 'List filter: ' . implode('|', BacklogScope::all()) . ' (default: active)')
            ->addOption('take-over', null, InputOption::VALUE_NONE, 'Take an in_progress task another live agent holds (update)')
            ->addOption('context-ref', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Path or symbol the task is anchored to (repeatable)')
            ->addOption('spec', null, InputOption::VALUE_REQUIRED, 'What done means, apart from the next step (start sets it, update replaces it, --spec="" takes it away; --next-step never touches it). The owner approves this text: once it changes, the task is flagged spec_changed_since_approval until ai:work:approve is run again')
            ->addOption('accept', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'An acceptance scenario, "when <trigger> -> then <outcome>" (repeatable; numbered from 1 in the order given). The owner approves them with the spec. On update the ones given replace the list; a lone blank one clears it')
            ->addOption('proves', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Closing a task that has scenarios: <n>=<test target that passed in its ai:verify run, e.g. phpunit:SomeTest>, for each scenario (repeatable)')
            ->addOption('unproved', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Closing a task that has scenarios: <n>=<why no test can answer it, 20 characters or more>, for a scenario that has no --proves (repeatable)')
            ->addOption('next-step', null, InputOption::VALUE_REQUIRED, 'One-line next step for the resuming agent')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Free-form note (appended to the linked trace)')
            ->addOption('no-proof-because', null, InputOption::VALUE_REQUIRED, 'Close a task no test can prove, with the reason: at least 20 characters, only with update --status=done, refused after a failing ai:verify run; kept on the task')
            ->addOption('tail', null, InputOption::VALUE_REQUIRED, 'How many trailing trace events to surface on resume (default 5)')
            ->addOption('trace', null, InputOption::VALUE_REQUIRED, 'Trace id for this task (defaults to the task id on start)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit a single JSON envelope instead of NDJSON');
    }

    /** A string option, or null when it is absent or empty. */
    public static function optional(InputInterface $input, string $name): ?string
    {
        if (!$input->hasOption($name)) {
            return null;
        }
        $value = $input->getOption($name);
        if (!is_scalar($value)) {
            return null; // absent; a string option is never an array here
        }
        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    /** @return list<string> the --context-ref values given, trimmed, blanks dropped */
    public static function contextRefs(InputInterface $input): array
    {
        $raw = $input->getOption('context-ref');
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $ref) {
            $trimmed = is_scalar($ref) ? trim((string) $ref) : '';
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    /** On update: the new spec, '' to take it away (--spec=""), null when the option was not given. */
    public static function specEdit(InputInterface $input): ?string
    {
        $given = $input->getOption('spec');

        return is_string($given) ? (trim($given) === '' ? '' : $given) : null;
    }

    /**
     * The area a task is given, '' to take it away (--area=""), null when the option was not given.
     *
     * @throws \InvalidArgumentException when it is no word
     */
    public static function area(InputInterface $input): ?string
    {
        $given = $input->getOption('area');
        if (!is_string($given)) {
            return null;
        }
        $given === '' || WorkId::assertValid($given, 'area');

        return $given;
    }

    /**
     * The areas a listing, or ai:make-it, is asked for, by a comma list or the option repeated; [] for all.
     *
     * @return list<string>
     * @throws \InvalidArgumentException when one is no word
     */
    public static function areas(InputInterface $input): array
    {
        $given = array_filter((array) $input->getOption('area'), is_string(...));
        $areas = array_values(array_unique(array_filter(array_map(trim(...), explode(',', implode(',', $given))), static fn (string $area): bool => $area !== '')));
        array_walk($areas, static fn (string $area) => WorkId::assertValid($area, 'area'));

        return $areas;
    }

    /**
     * On update: the scenarios that replace the list, [] to clear it (a lone
     * blank --accept), null when none was given.
     *
     * @return list<string>|null
     */
    public static function acceptEdit(InputInterface $input): ?array
    {
        $given = AcceptanceClaims::strings($input->getOption('accept'));

        return $given === [] ? null : TaskAcceptance::normalise($given);
    }

    /** @return list<string> on start: the scenarios given, none when none was */
    public static function acceptOnStart(InputInterface $input): array
    {
        return TaskAcceptance::normalise(AcceptanceClaims::strings($input->getOption('accept')));
    }

    /** On closing: --proves and --unproved, read together. */
    public static function claims(InputInterface $input): AcceptanceClaims
    {
        return AcceptanceClaims::parse(AcceptanceClaims::strings($input->getOption('proves')), AcceptanceClaims::strings($input->getOption('unproved')));
    }
}
