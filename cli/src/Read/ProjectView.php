<?php

declare(strict_types=1);

namespace Workflow\Read;

use Workflow\Domain\Item;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Kind;
use Workflow\Domain\RoutineAssessment;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Store\ItemStore;
use Workflow\Validate\ItemValidator;

final class ProjectView
{
    public const MISSING_DESIGN_WARNING = 'no syntactically present Design; participating implementation starts require one; design work remains possible.';
    public const MALFORMED_APPROVAL_NOTICE = 'malformed approval metadata; inspect the record and applicable restrictions.';

    /** @var array<string, array{approval: bool, design_approval: bool}> */
    private array $approvalIntegrity = [];

    /** @return array{design_presence: string, implementation_start_warning: ?string} */
    public static function designAdvisory(Item $item): array
    {
        $presence = !$item->status->isOpen() || !in_array($item->kind, [Kind::Task, Kind::Subtask], true)
            ? 'not-applicable' : ($item->hasPresentDesign() ? 'present' : 'missing');
        return [
            'design_presence' => $presence,
            'implementation_start_warning' => $presence === 'missing' ? self::MISSING_DESIGN_WARNING : null,
        ];
    }

    public function __construct(private readonly ItemStore $store)
    {
    }

    /**
     * @return array<string, Item>
     */
    public function items(): array
    {
        $items = [];
        foreach ($this->store->all() as $item) {
            $items[$item->id] = $item;
        }

        return $items;
    }

    /**
     * @param array<string, Item> $items
     */
    public function isReady(Item $item, array $items): bool
    {
        return $this->blockReason($item, $items) === null && $item->status === Status::Todo;
    }

    /**
     * @param array<string, Item> $items
     */
    public function blockReason(Item $item, array $items): ?string
    {
        if ($item->status !== Status::Todo) {
            return null;
        }

        $reason = in_array($item->kind, [Kind::Task, Kind::Subtask], true)
            ? $this->integrityBlockReason($item)
            : $this->approvalBlockReason($item, true);
        if ($reason !== null && $reason !== 'design not approved') {
            return $reason;
        }

        $waiting = [];
        foreach ($item->dependsOn as $dependencyId) {
            $dependency = $items[$dependencyId] ?? null;
            if ($dependency === null) {
                $waiting[] = $dependencyId.' (missing)';
            } elseif ($dependency->status !== Status::Done) {
                $waiting[] = $dependencyId.' ('.$dependency->status->value.')';
            }
        }

        if ($waiting !== []) {
            return 'waits on '.implode(', ', $waiting);
        }

        return $reason;
    }

    /** A label for store-loaded records; it is not an authorization or proof. */
    public function routineLabel(Item $item): string
    {
        $assessment = RoutineAssessment::evaluate($item);
        if ($this->malformedApproval($item, 'approval') || $this->malformedApproval($item, 'design_approval')) {
            return $assessment['status'].'; '.self::MALFORMED_APPROVAL_NOTICE;
        }
        $direct = RoutineAssessment::directProvenance($item);
        $notice = 'direct automated history recorded; the existing routine self-check closure route does not accept direct automated provenance; check any applicable run and restrictions.';
        if ($direct !== null && $assessment['status'] === 'malformed' && $assessment['reason'] === $direct) {
            return $notice;
        }
        if ($direct !== null && $assessment['status'] === 'absent') {
            return 'absent; '.$assessment['reason'].' '.$notice;
        }
        return match ($assessment['status']) {
            'current' => 'current; not approval or permission',
            'stale' => 'stale; assessment fingerprint does not match the current target; the existing self-check route may require reassessment.',
            default => $assessment['status'].'; '.$assessment['reason'],
        };
    }

    /**
     * Worker packets for ongoing legacy work remain accessible. A routine
     * record must not use a stale or malformed assessment as a substitute
     * for the standard route.
     *
     * @param array<string, Item> $items
     */
    public function workerBlockReason(Item $item, array $items): ?string
    {
        if (in_array($item->kind, [Kind::Task, Kind::Subtask], true)
            && in_array($item->status, [Status::Todo, Status::InProgress], true)) {
            return $this->integrityBlockReason($item);
        }
        if ($item->status === Status::Todo) {
            return $this->blockReason($item, $items);
        }
        if ($item->status === Status::InProgress) {
            return $this->approvalBlockReason($item, false);
        }
        return null;
    }

    private function integrityBlockReason(Item $item): ?string
    {
        $assessment = RoutineAssessment::evaluate($item);
        $direct = RoutineAssessment::directProvenance($item);
        if ($assessment['status'] === 'malformed'
            && !($direct !== null && $assessment['reason'] === $direct)) {
            return 'malformed routine assessment: '.$assessment['reason'];
        }
        return null;
    }

    /** @return list<string> */
    public function historyWarnings(Item $item): array
    {
        $warnings = [];
        if ($this->malformedApproval($item, 'approval')) {
            $warnings[] = 'malformed scope approval metadata; inspect the record and applicable restrictions.';
        } elseif ($item->hasStaleApproval()) {
            $warnings[] = 'recorded approval does not cover current scope; check applicable authority and gates.';
        } elseif ($item->approval === null) {
            $warnings[] = 'no scope approval recorded; check applicable authority and gates.';
        }
        if (in_array($item->kind, [Kind::Task, Kind::Subtask], true)) {
            if ($this->malformedApproval($item, 'design_approval')) {
                $warnings[] = 'malformed Design approval metadata; inspect the record and applicable restrictions.';
            } elseif ($item->hasStaleDesignApproval()) {
                $warnings[] = 'recorded approval does not cover current Design; check applicable authority and gates.';
            } elseif ($item->designApproval === null) {
                $warnings[] = 'no Design approval recorded; check applicable authority and gates.';
            }
        }
        if (RoutineAssessment::evaluate($item)['status'] === 'stale') {
            $warnings[] = $this->routineLabel($item);
        }
        return $warnings;
    }

    /**
     * The legacy Item parser can discard or coerce invalid approval fields.
     * Inspect raw fields before describing them as valid history; do not
     * change the store's existing routine/non-routine load boundary.
     */
    public function malformedApproval(Item $item, string $field): bool
    {
        if (!isset($this->approvalIntegrity[$item->id])) {
            $raw = file_get_contents($this->store->itemPath($item->id));
            if ($raw === false) {
                throw new WorkflowException('Cannot read item approval metadata: '.$item->id);
            }
            $data = FrontMatter::parse($raw)['data'];
            $this->approvalIntegrity[$item->id] = [
                'approval' => RoutineAssessment::malformedRawApprovals(['approval' => $data['approval'] ?? null]),
                'design_approval' => RoutineAssessment::malformedRawApprovals(['design_approval' => $data['design_approval'] ?? null]),
            ];
        }
        return $this->approvalIntegrity[$item->id][$field];
    }

    private function approvalBlockReason(Item $item, bool $todo): ?string
    {
        if ($item->hasStaleApproval()) {
            return 'stale approval';
        }
        if (in_array($item->kind, [Kind::Task, Kind::Subtask], true) && $item->hasStaleDesignApproval()) {
            return 'stale design approval';
        }
        $assessment = RoutineAssessment::evaluate($item);
        $direct = RoutineAssessment::directProvenance($item);
        $directCase = $direct !== null && $assessment['status'] === 'malformed' && $assessment['reason'] === $direct;
        if ($assessment['status'] === 'malformed' && !$directCase) {
            return 'malformed routine assessment: '.$assessment['reason'];
        }
        $candidate = $assessment['status'] === 'current';
        $needsStandard = $todo || $assessment['status'] === 'stale' || $directCase;
        if (!$needsStandard || $candidate) {
            return null;
        }
        $missingScope = $item->approval === null;
        $missingDesign = in_array($item->kind, [Kind::Task, Kind::Subtask], true) && $item->designApproval === null;
        if ($assessment['status'] === 'stale' && ($missingScope || $missingDesign)) {
            return 'stale routine assessment: '.$assessment['reason'];
        }
        if ($missingScope) {
            return 'not approved';
        }
        return $missingDesign ? 'design not approved' : null;
    }

    /**
     * Design-gate reason for a dispatch-ready task/subtask: 'design not
     * approved' when the block is missing, 'stale design approval' on a hash
     * mismatch, null when current. Epics keep scope approval only, and the
     * gate applies to todo items — the design approval is the last gate
     * before worker dispatch, after scope approval and dependencies.
     */
    public function designGateReason(Item $item): ?string
    {
        if ($item->status !== Status::Todo || !in_array($item->kind, [Kind::Task, Kind::Subtask], true)) {
            return null;
        }

        if ($item->designApproval === null) {
            return 'design not approved';
        }

        if ($item->hasStaleDesignApproval()) {
            return 'stale design approval';
        }

        return null;
    }

    /**
     * Advisory parent-scope-map warnings for a ready child item.
     *
     * @param array<string, Item> $items
     *
     * @return list<string>
     */
    public function parentDesignWarnings(Item $item, array $items): array
    {
        if ($item->parent === null) {
            return [];
        }

        $parent = $items[$item->parent] ?? null;
        if ($parent === null || trim($parent->section('Design')) !== '') {
            return [];
        }

        return ['parent '.$item->parent.' has no recorded Design (canonical scope map)'];
    }

    /**
     * Items that can start, with owned-path overlaps against active or other ready work.
     *
     * @param array<string, Item> $items
     *
     * @return list<array{item: Item, overlaps: list<string>, warnings: list<string>}>
     */
    public function ready(array $items): array
    {
        $ready = [];
        foreach ($items as $item) {
            if ($this->isReady($item, $items)) {
                $ready[$item->id] = $item;
            }
        }

        $rows = [];
        foreach ($ready as $item) {
            $overlaps = $this->overlapsWithActive($item, $items);
            foreach ($ready as $other) {
                if ($other->id === $item->id) {
                    continue;
                }
                if ($this->sharesOwnedPath($item, $other, $items)) {
                    $overlaps[] = $other->id;
                }
            }
            $overlaps = array_values(array_unique($overlaps));
            sort($overlaps, SORT_NATURAL);
            $rows[] = ['item' => $item, 'overlaps' => $overlaps, 'warnings' => array_merge($this->parentDesignWarnings($item, $items), $this->historyWarnings($item))];
        }

        usort($rows, static fn (array $a, array $b): int => $a['item']->id <=> $b['item']->id);

        return $rows;
    }

    /**
     * @param array<string, Item> $items
     *
     * @return list<string>
     */
    public function overlapsWithActive(Item $item, array $items): array
    {
        $overlaps = [];
        foreach ($items as $other) {
            if ($other->id === $item->id || $other->status !== Status::InProgress) {
                continue;
            }
            if ($this->sharesOwnedPath($item, $other, $items)) {
                $overlaps[] = $other->id;
            }
        }

        sort($overlaps, SORT_NATURAL);

        return array_values(array_unique($overlaps));
    }

    /** @param array<string, Item> $items */
    private function sharesOwnedPath(Item $left, Item $right, array $items): bool
    {
        if (ItemValidator::dependencyOrdered($left, $right, $items)) {
            return false;
        }
        foreach ($left->owns as $leftPath) {
            foreach ($right->owns as $rightPath) {
                if (ItemValidator::pathsOverlap($leftPath, $rightPath)) {
                    return true;
                }
            }
        }

        return false;
    }
}
