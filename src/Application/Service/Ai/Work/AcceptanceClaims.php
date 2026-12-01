<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Work;

/**
 * What closing a task says about each of its acceptance scenarios: the test
 * that answers it (`--proves=<n>=<test target id>`) or why none can
 * (`--unproved=<n>=<reason>`). Scenarios are numbered from 1 in the order they
 * were given.
 */
final readonly class AcceptanceClaims
{
    /**
     * @param array<int, string> $proves scenario number => the test target of a passed run, as ai:verify names it (phpunit:SomeTest)
     * @param array<int, string> $unproved scenario number => why no test answers it
     */
    private function __construct(public array $proves, public array $unproved) {}

    /**
     * The values of a repeatable console option, as the strings they are.
     *
     * @return list<string>
     */
    public static function strings(mixed $option): array
    {
        return array_values(array_filter(is_array($option) ? $option : [$option], is_string(...)));
    }

    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * @param list<string> $proves "<n>=<test target id>"
     * @param list<string> $unproved "<n>=<reason>"
     * @throws \InvalidArgumentException a claim that is not "<n>=<text>", or a scenario claimed twice
     */
    public static function parse(array $proves, array $unproved): self
    {
        $by = [];
        $claims = ['--proves' => [], '--unproved' => []];
        foreach (['--proves' => $proves, '--unproved' => $unproved] as $option => $given) {
            foreach ($given as $claim) {
                if (preg_match('/\A\s*([1-9][0-9]*)\s*=\s*(\S.*)\z/s', $claim, $found) !== 1) {
                    throw new \InvalidArgumentException("{$option} takes <scenario number>=<text>, got '{$claim}'");
                }
                $n = (int) $found[1];
                if (isset($by[$n])) {
                    throw new \InvalidArgumentException("scenario {$n} is claimed twice: once with {$by[$n]} and once with {$option}");
                }
                $by[$n] = $option;
                $claims[$option][$n] = trim($found[2]);
            }
        }
        ksort($claims['--proves']);
        ksort($claims['--unproved']);

        return new self($claims['--proves'], $claims['--unproved']);
    }

    /**
     * The answers a closed task kept, as claims again: closing it a second time says nothing new.
     *
     * @param list<array{n: int, test?: string, reason?: string}> $records
     */
    public static function fromRecords(array $records): self
    {
        $proves = [];
        $unproved = [];
        foreach ($records as $row) {
            if (isset($row['test'])) {
                $proves[$row['n']] = $row['test'];
            } elseif (isset($row['reason'])) {
                $unproved[$row['n']] = $row['reason'];
            }
        }
        ksort($proves);
        ksort($unproved);

        return new self($proves, $unproved);
    }

    public function isEmpty(): bool
    {
        return $this->proves === [] && $this->unproved === [];
    }

    /**
     * What is kept on the task: one row per scenario, with its test or its reason.
     *
     * @return list<array{n: int, test?: string, reason?: string}>
     */
    public function records(): array
    {
        $rows = [];
        foreach ($this->proves as $n => $test) {
            $rows[$n] = ['n' => $n, 'test' => $test];
        }
        foreach ($this->unproved as $n => $reason) {
            $rows[$n] = ['n' => $n, 'reason' => $reason];
        }
        ksort($rows);

        return array_values($rows);
    }
}
