<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Work;

use Semitexa\Dev\Application\Service\Ai\State\Phase;

/**
 * Task: the unit of executable work an agent picks up and resumes.
 *
 * Deliberately does NOT store a notes array — free-form history belongs on
 * the linked trace ({@see \Semitexa\Dev\Application\Service\Ai\Trace\TraceStore}). The task
 * carries only the *current* next step so a resuming agent can act without
 * replaying history it doesn't need.
 *
 * `traceId` is required: every task links to a trace, created on demand by
 * {@see TaskStore::start()}. `contextRefs` is a free-form list of paths or
 * symbols the task is anchored to — these stay small (the agent doesn't
 * need everything the repo contains, only what's load-bearing for this
 * task).
 */
final readonly class Task
{
    public const SCHEMA_VERSION = 'semitexa.ai-work.task/v1';

    /**
     * @param list<string> $contextRefs
     */
    public function __construct(
        public string $id,
        public string $epicId,
        public string $title,
        public TaskStatus $status,
        public string $recipe,
        public string $risk,
        public array $contextRefs,
        public ?string $nextStep,
        public string $traceId,
        public string $createdAt,
        public string $updatedAt,
        public ?TaskApproval $approval = null,
        public ?Phase $phase = null,
        public ?TaskProof $proof = null,
        public ?TaskNoProof $noProof = null,
        public ?string $spec = null,
        /** @var list<string> the acceptance scenarios the owner approves with the spec (TaskAcceptance) */
        public array $accept = [],
        /** @var list<array{n: int, test?: string, reason?: string}> how closing answered each one */
        public array $scenarios = [],
        /** The part of the project it belongs to, a word of the project's own; null: nobody said. */
        public ?string $area = null,
    ) {}

    /**
     * What the owner approves is this text: what done means, apart from the next
     * step, which an agent rewrites every time it stops (a spec kept there was
     * overwritten once). Line endings and the edges are not part of it. The
     * acceptance scenarios, when there are any, are part of it, so a task with
     * none keeps the hash it always had. With scenarios the text and the list are
     * encoded as JSON, which cannot be read two ways (a separator inside a
     * scenario could make two scenarios one, or a spec pass for a spec with
     * scenarios), and hashed with another algorithm than the legacy form, so the
     * two forms cannot meet.
     *
     * @param list<string> $accept
     */
    public static function specHash(?string $spec, array $accept = []): ?string
    {
        $text = trim(str_replace("\r\n", "\n", (string) $spec));
        $scenarios = TaskAcceptance::normalise($accept);
        if ($scenarios !== []) {
            return hash('sha3-256', json_encode([$text, $scenarios], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $text === '' ? null : hash('sha256', $text);
    }

    /** The hash of what the owner is asked to approve for this task: its spec and its scenarios. */
    public function pinHash(): ?string
    {
        return self::specHash($this->spec, $this->accept);
    }

    /**
     * @return list<array{n: int, test?: string, reason?: string}>
     */
    private static function scenariosFrom(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || !is_int($row['n'] ?? null)) {
                continue;
            }
            $out[] = ['n' => $row['n']]
                + (is_string($row['test'] ?? null) ? ['test' => $row['test']] : [])
                + (is_string($row['reason'] ?? null) ? ['reason' => $row['reason']] : []);
        }

        return $out;
    }

    /**
     * The same task with how closing answered each scenario, or none.
     *
     * @param list<array{n: int, test?: string, reason?: string}> $scenarios
     */
    public function withScenarios(array $scenarios): self
    {
        return new self(
            id:           $this->id,
            epicId:       $this->epicId,
            title:        $this->title,
            status:       $this->status,
            recipe:       $this->recipe,
            risk:         $this->risk,
            contextRefs:  $this->contextRefs,
            nextStep:     $this->nextStep,
            traceId:      $this->traceId,
            createdAt:    $this->createdAt,
            updatedAt:    $this->updatedAt,
            approval:     $this->approval,
            phase:        $this->phase,
            proof:        $this->proof,
            noProof:      $this->noProof,
            spec:         $this->spec,
            accept:       $this->accept,
            scenarios:    $scenarios,
            area:         $this->area,
        );
    }

    /**
     * The spec is not what the owner approved: it was edited, or given, after
     * their yes. Only the owner's own approval is judged. A bug counts by rule,
     * which says nothing about its spec.
     */
    public function specChangedSinceApproval(): bool
    {
        return $this->approval !== null && TaskFiling::hasOwnersApproval($this) && $this->approval->specHash !== $this->pinHash();
    }

    /**
     * The task as an envelope shows it: its record, and a flag only when the spec
     * moved since approval. The flag is derived, so it is not in toArray(),
     * which is what is stored.
     *
     * @return array<string, mixed>
     */
    public function toView(): array
    {
        $hash = $this->pinHash();

        // spec_hash is what ai:work:approve --spec-hash is given: the text the owner saw, named.
        return $this->toArray() + ($hash === null ? [] : ['spec_hash' => $hash]) + ($this->specChangedSinceApproval() ? ['spec_changed_since_approval' => true] : []);
    }

    /** An idea until someone approves it for implementation. */
    public function isApproved(): bool
    {
        return $this->approval !== null;
    }

    /** The same task approved, or back to an idea with null ({@see with()} reads null as "keep"). */
    public function withApproval(?TaskApproval $approval, string $updatedAt): self
    {
        return new self(
            id:           $this->id,
            epicId:       $this->epicId,
            title:        $this->title,
            status:       $this->status,
            recipe:       $this->recipe,
            risk:         $this->risk,
            contextRefs:  $this->contextRefs,
            nextStep:     $this->nextStep,
            traceId:      $this->traceId,
            createdAt:    $this->createdAt,
            updatedAt:    $updatedAt,
            approval:     $approval,
            phase:        $this->phase,
            proof:        $this->proof,
            noProof:      $this->noProof,
            spec:         $this->spec,
            accept:       $this->accept,
            scenarios:    $this->scenarios,
            area:         $this->area,
        );
    }

    /** The same task with what proves it, or the reason nothing does, or neither ({@see with()} reads null as "keep"). */
    public function withProof(?TaskProof $proof, ?TaskNoProof $noProof = null): self
    {
        return new self(
            id:           $this->id,
            epicId:       $this->epicId,
            title:        $this->title,
            status:       $this->status,
            recipe:       $this->recipe,
            risk:         $this->risk,
            contextRefs:  $this->contextRefs,
            nextStep:     $this->nextStep,
            traceId:      $this->traceId,
            createdAt:    $this->createdAt,
            updatedAt:    $this->updatedAt,
            approval:     $this->approval,
            phase:        $this->phase,
            proof:        $proof,
            noProof:      $noProof,
            spec:         $this->spec,
            accept:       $this->accept,
            scenarios:    $this->scenarios,
            area:         $this->area,
        );
    }

    /**
     * The same task with some fields replaced.
     *
     * $epicId re-parents it. Epic membership is DERIVED — an epic file stores no
     * task ids, `ai:epic show` builds the list by scanning — so a move is this
     * one field and the store stays consistent by construction. Splitting an
     * epic used to mean editing epic_id in the JSON by hand, which works and
     * writes no trace event, so the reason for the move was lost every time.
     *
     * @param list<string>|null $contextRefs
     * @param list<string>|null $accept
     */
    public function with(
        ?string $title = null,
        ?TaskStatus $status = null,
        ?string $recipe = null,
        ?string $risk = null,
        ?array $contextRefs = null,
        ?string $nextStep = null,
        ?string $updatedAt = null,
        ?string $epicId = null,
        ?Phase $phase = null,
        ?string $spec = null,
        ?array $accept = null,
        ?string $area = null,
    ): self {
        // $spec, $area: null keeps it, '' takes it away, any other text replaces it. $accept: null keeps the scenarios, a list replaces them.
        return new self(
            id:           $this->id,
            epicId:       $epicId ?? $this->epicId,
            title:        $title ?? $this->title,
            status:       $status ?? $this->status,
            recipe:       $recipe ?? $this->recipe,
            risk:         $risk ?? $this->risk,
            contextRefs:  $contextRefs ?? $this->contextRefs,
            nextStep:     $nextStep ?? $this->nextStep,
            traceId:      $this->traceId,
            createdAt:    $this->createdAt,
            updatedAt:    $updatedAt ?? $this->updatedAt,
            approval:     $this->approval,
            phase:        $phase ?? $this->phase,
            proof:        $this->proof,
            noProof:      $this->noProof,
            spec:         $spec === null ? $this->spec : ($spec === '' ? null : $spec),
            accept:       $accept ?? $this->accept,
            // The answers are numbered by position: a list that changed (reordered, edited, one dropped) is not the one they answered.
            scenarios:    $accept === null || $accept === $this->accept ? $this->scenarios : [],
            area:         $area === null ? $this->area : ($area === '' ? null : $area),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind'           => 'task',
            'schema_version' => self::SCHEMA_VERSION,
            'id'             => $this->id,
            'epic_id'        => $this->epicId,
            'title'          => $this->title,
            'status'         => $this->status->value,
            'recipe'         => $this->recipe,
            'risk'           => $this->risk,
            'context_refs'   => $this->contextRefs,
            'next_step'      => $this->nextStep,
            'trace_id'       => $this->traceId,
            'created_at'     => $this->createdAt,
            'updated_at'     => $this->updatedAt,
            'approval'       => $this->approval?->toArray(),
            'phase'          => $this->phase?->value,
            'proof'          => $this->proof?->toArray(),
            'no_proof'       => $this->noProof?->toArray(),
            'spec'           => $this->spec,
        ] + ($this->accept === [] ? [] : ['accept' => $this->accept])
          + ($this->scenarios === [] ? [] : ['scenarios' => $this->scenarios])
          + ($this->area === null ? [] : ['area' => $this->area]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $refs = $row['context_refs'] ?? [];
        if (!is_array($refs)) {
            $refs = [];
        }
        $normalisedRefs = [];
        foreach ($refs as $ref) {
            if (is_string($ref) && $ref !== '') {
                $normalisedRefs[] = $ref;
            }
        }

        return new self(
            id:           (string) ($row['id'] ?? ''),
            epicId:       (string) ($row['epic_id'] ?? ''),
            title:        (string) ($row['title'] ?? ''),
            status:       TaskStatus::parse((string) ($row['status'] ?? 'new')),
            recipe:       (string) ($row['recipe'] ?? ''),
            risk:         (string) ($row['risk'] ?? 'medium'),
            contextRefs:  $normalisedRefs,
            nextStep:     isset($row['next_step']) && $row['next_step'] !== null ? (string) $row['next_step'] : null,
            traceId:      (string) ($row['trace_id'] ?? ''),
            createdAt:    (string) ($row['created_at'] ?? ''),
            updatedAt:    (string) ($row['updated_at'] ?? ''),
            approval:     TaskApproval::fromStored($row['approval'] ?? null),
            phase:        is_string($row['phase'] ?? null) ? Phase::tryFrom($row['phase']) : null,
            proof:        TaskProof::fromStored($row['proof'] ?? null),
            noProof:      TaskNoProof::fromStored($row['no_proof'] ?? null),
            spec:         isset($row['spec']) && is_string($row['spec']) && $row['spec'] !== '' ? $row['spec'] : null,
            accept:       is_array($row['accept'] ?? null) ? array_values(array_filter($row['accept'], static fn (mixed $s): bool => is_string($s) && $s !== '')) : [],
            scenarios:    self::scenariosFrom($row['scenarios'] ?? null),
            area:         is_string($row['area'] ?? null) && $row['area'] !== '' ? $row['area'] : null,
        );
    }
}
