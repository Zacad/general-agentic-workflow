<?php

declare(strict_types=1);

namespace Workflow\Store;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Yaml\Yaml;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Approval;
use Workflow\Domain\AutomatedEvent;
use Workflow\Domain\InvalidItemException;
use Workflow\Domain\Item;
use Workflow\Domain\ItemLifecycle;
use Workflow\Domain\Kind;
use Workflow\Domain\Phase;
use Workflow\Domain\RoutineAssessment;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Validate\StructureValidator;
use Workflow\Support\ChangeDetector;

final class ItemStore
{
    public function __construct(private readonly string $root)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    public function workflowDir(): string
    {
        return $this->root.'/.workflow';
    }

    public function itemsDir(): string
    {
        return $this->workflowDir().'/items';
    }

    public function itemPath(string $id): string
    {
        // First try nested path
        $nestedPath = $this->itemsDir().'/'.$this->relativeItemPath($id);
        if (is_file($nestedPath)) {
            return $nestedPath;
        }

        // Fallback to flat path (for backward compatibility before migration)
        $flatPath = $this->itemsDir().'/'.$id.'/item.md';
        if (is_file($flatPath)) {
            return $flatPath;
        }

        // Return nested path as default (for new items)
        return $nestedPath;
    }

    /**
     * Compute the relative path for an item based on its parent hierarchy.
     * This traverses the parent chain to build the nested structure.
     */
    public function relativeItemPath(string $id): string
    {
        $chain = $this->parentChain($id);
        $chain[] = $id;

        return implode('/', $chain).'/item.md';
    }

    /**
     * Build the parent chain for an item (ancestors only, not including the item itself).
     *
     * @return list<string>
     */
    private function parentChain(string $id): array
    {
        $chain = [];
        $current = $id;
        $visited = [$id => true];

        while (true) {
            // Find the item file (could be flat or nested)
            $itemPath = $this->findItemFile($current);
            if ($itemPath === null) {
                // Item doesn't exist
                break;
            }

            $raw = file_get_contents($itemPath);
            if ($raw === false) {
                break;
            }

            try {
                self::assertProofTimestampLoadable($raw);
                $parsed = FrontMatter::parse($raw);
                $parent = $parsed['data']['parent'] ?? null;
            } catch (\Exception) {
                // Malformed item, stop traversing
                break;
            }

            if ($parent === null || !is_string($parent) || $parent === '') {
                break;
            }

            if (isset($visited[$parent])) {
                // Circular reference detected
                break;
            }

            $visited[$parent] = true;
            array_unshift($chain, $parent);
            $current = $parent;
        }

        return $chain;
    }

    /**
     * Find the item.md file for a given ID, searching both flat and nested structures.
     */
    private function findItemFile(string $id): ?string
    {
        // Try flat path first (fastest)
        $flatPath = $this->itemsDir().'/'.$id.'/item.md';
        if (is_file($flatPath)) {
            return $flatPath;
        }

        // Search recursively in nested structure
        $found = null;
        $this->findItemRecursive($this->itemsDir(), $id, $found);
        
        return $found;
    }

    /**
     * Recursively search for an item file.
     */
    private function findItemRecursive(string $directory, string $targetId, ?string &$found): void
    {
        if ($found !== null) {
            return; // Already found
        }

        foreach (glob($directory.'/*', GLOB_ONLYDIR) ?: [] as $subdir) {
            $basename = basename($subdir);
            $itemFile = $subdir.'/item.md';

            if ($basename === $targetId && is_file($itemFile)) {
                $found = $itemFile;
                return;
            }

            // Recurse into subdirectories
            $this->findItemRecursive($subdir, $targetId, $found);
        }
    }

    public function exists(string $id): bool
    {
        return is_file($this->itemPath($id));
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = [];
        $this->collectIds($this->itemsDir(), $ids);
        sort($ids, SORT_NATURAL);

        return $ids;
    }

    /**
     * Recursively collect item IDs from nested directory structure.
     *
     * @param list<string> $ids
     */
    private function collectIds(string $directory, array &$ids): void
    {
        foreach (glob($directory.'/*', GLOB_ONLYDIR) ?: [] as $subdir) {
            $basename = basename($subdir);
            $itemFile = $subdir.'/item.md';

            if (is_file($itemFile)) {
                $ids[] = $basename;
            }

            // Recurse into subdirectories (for nested items)
            $this->collectIds($subdir, $ids);
        }
    }

    /**
     * @return list<Item>
     */
    public function all(): array
    {
        $items = [];
        foreach ($this->ids() as $id) {
            $items[] = $this->load($id);
        }

        return $items;
    }

    public function load(string $id): Item
    {
        $path = $this->itemPath($id);
        if (!is_file($path)) {
            throw new WorkflowException(sprintf('Item not found: %s', $id));
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new WorkflowException(sprintf('Cannot read item: %s', $path));
        }

        self::assertProofTimestampLoadable($raw);
        $parsed = FrontMatter::parse($raw);
        if (array_intersect(RoutineAssessment::FIELDS, array_keys($parsed['data'])) !== []
            && RoutineAssessment::malformedRawApprovals($parsed['data'])) {
            throw new InvalidItemException(sprintf('%s: malformed approval metadata on routine item.', $id));
        }
        $item = Item::fromArray($parsed['data'], $parsed['body']);

        if ($item->id !== $id) {
            throw new InvalidItemException(sprintf('Item %s declares id %s.', $id, $item->id));
        }

        return $item;
    }

    public function save(Item $item): void
    {
        $this->withLock(function () use ($item): void {
            $before = $this->exists($item->id) ? $this->load($item->id) : null;
            $this->persist($item, $before);
        });
    }

    public function create(Item $item): void
    {
        $this->withLock(function () use ($item): void {
            if ($this->exists($item->id)) {
                throw new WorkflowException(sprintf('Item already exists: %s', $item->id));
            }
            $this->persist($item);
        });
    }

    /**
     * Fixed-purpose creation: the declaration does not grant permission or
     * replace any independently applicable gate.
     */
    public function createRoutine(Item $item): void
    {
        $this->withLock(function () use ($item): void {
            if ($this->exists($item->id)) {
                throw new WorkflowException(sprintf('Item already exists: %s', $item->id));
            }
            if (!in_array($item->kind, [Kind::Task, Kind::Subtask], true) || $item->status !== Status::Draft
                || $item->approval !== null || $item->designApproval !== null
                || $item->automatedEvents !== null || $item->lastResult !== null || $item->verifiedAt !== null
                || array_intersect(RoutineAssessment::FIELDS, array_keys($item->extra)) !== []) {
                throw new WorkflowException('Routine creation requires a new, unassessed task or subtask without proof or approvals.');
            }
            $item->status = Status::Todo;
            $item->extra['routine_origin'] = ['version' => 1, 'mode' => 'routine', 'created_at' => gmdate('Y-m-d\TH:i:s\Z')];
            $item->extra['routine_assessments'] = [RoutineAssessment::newEntry($item)];
            $this->persist($item, routineIntent: true);
        });
    }

    /** Reclassify an existing routine item after separately authorized changes. */
    public function reassessRoutine(string $id): array
    {
        return $this->withLock(function () use ($id): array {
            $path = $this->itemPath($id);
            $raw = @file_get_contents($path);
            if ($raw === false) {
                throw new WorkflowException('Cannot read item for routine reassessment: '.$id);
            }
            self::assertProofTimestampLoadable($raw);
            $parsed = FrontMatter::parse($raw);
            $item = $this->load($id);
            $assessment = RoutineAssessment::evaluate($item, $parsed['data']);
            if (!in_array($assessment['status'], ['current', 'stale'], true)) {
                throw new WorkflowException('Routine reassessment refused: '.$assessment['reason'].' Existing gates remain in force.');
            }
            if (!in_array($item->status, [Status::Draft, Status::Todo, Status::InProgress], true)
                || $item->hasStaleApproval() || $item->hasStaleDesignApproval()) {
                throw new WorkflowException('Routine reassessment requires open non-review work without stale approvals; existing gates remain in force.');
            }
            $before = clone $item;
            $entry = RoutineAssessment::newEntry($item);
            $item->extra['routine_assessments'][] = $entry;
            unset($item->extra['routine_current_self_check']);
            $this->persist($item, $before, targetPath: $path, routineIntent: true);
            return $entry;
        });
    }

    /**
     * @template T
     *
     * @param callable(Item): T $callback
     *
     * @return T
     */
    public function mutate(string $id, callable $callback, ?object $markerIntent = null): mixed
    {
        return $this->mutateWithIntent($id, $callback, markerIntent: $markerIntent);
    }

    /**
     * Record a scope approval under current run authority. No caller-supplied
     * mutation is accepted here: the run grants this operation only.
     *
     * @return array<string, mixed> The committed approval and scope snapshot.
     */
    public function approveScopeForRun(string $id, string $runId, bool $delta = false): array
    {
        return $this->authorizedItemMutation($id, $runId, 'scope-approve', function (Item $item) use ($id, $runId, $delta): array {
            if ($item->status === Status::Done) {
                throw new WorkflowException($id.': completed work is historical; create an approved follow-up item.');
            }
            if ($delta && (new ChangeDetector())->detect($item, $item->lastApprovedScope)['has_material']) {
                throw new WorkflowException('Cannot use --delta: material changes detected.');
            }
            $item->approval = new Approval(gmdate('c'), 'automated', $item->scopeHash(), null, 'scope_hash', ['kind' => 'automated', 'run_id' => $runId]);
            $item->lastApprovedScope = $item->snapshotScope();
            if ($item->status === Status::Draft) {
                $item->status = Status::Todo;
            }

            return ['item' => $item, 'approval' => $item->approval->toArray()];
        });
    }

    /** Replace exactly the Design section and approve the resulting hash. */
    public function approveDesignForRun(string $id, string $runId, string $content): array
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        if (preg_match('/^ {0,3}##(?!#)(?:[ \t]|$)/m', $content)) {
            throw new WorkflowException('Design content must not contain top-level headings.');
        }
        return $this->authorizedItemMutation($id, $runId, 'design-approve', function (Item $item) use ($id, $runId, $content): array {
            if (!in_array($item->kind, [Kind::Task, Kind::Subtask], true)
                || !in_array($item->status, [Status::Draft, Status::Todo, Status::InProgress], true)
                || !$item->isApproved()) {
                throw new WorkflowException('Automated design approval requires an open task or subtask with current scope approval.');
            }
            $body = str_replace(["\r\n", "\r"], "\n", $item->body);
            preg_match_all('/^ {0,3}##(?!#)(?:[ \t]|$).*$/m', $body, $headings);
            $seen = [];
            foreach ($headings[0] as $heading) {
                if (!preg_match('/^##[ \t]+(Plan|Design|Decisions|Progress)[ \t]*$/', $heading, $match) || isset($seen[$match[1]])) {
                    throw new WorkflowException('Ambiguous item section layout.');
                }
                $seen[$match[1]] = true;
            }
            $before = clone $item;
            $before->body = $body;
            $item->body = self::replaceSection($body, 'Design', trim($content), $item->id);
            foreach (['Plan', 'Decisions', 'Progress'] as $section) {
                if ($before->section($section) !== $item->section($section)) {
                    throw new WorkflowException('Design replacement would change another section.');
                }
            }
            $item->designApproval = new Approval(gmdate('c'), 'automated', $item->designHash(), null, 'design_hash', ['kind' => 'automated', 'run_id' => $runId]);
            $old = $before->toArray(); $new = $item->toArray();
            unset($old['design_approval'], $new['design_approval']);
            if ($old !== $new) {
                throw new WorkflowException('Design replacement would change unrelated fields.');
            }
            return ['item' => $item, 'approval' => $item->designApproval->toArray()];
        });
    }

    public function decideForRun(string $id, string $runId, string $text): array
    {
        return $this->authorizedItemMutation($id, $runId, 'decide', static function (Item $item) use ($runId, $text): array {
            if ($item->status === Status::Done) {
                throw new WorkflowException('Completed work is historical; create an approved follow-up item.');
            }
            $event = AutomatedEvent::create('decide', $runId, $text);
            $item->automatedEvents ??= [];
            $item->automatedEvents[] = $event;
            return $event;
        });
    }

    public function acceptReviewForRun(string $id, string $runId, string $text): array
    {
        return $this->authorizedItemMutation($id, $runId, 'accept-review', static function (Item $item) use ($runId, $text): array {
            if (!in_array($item->kind, [Kind::Task, Kind::Subtask], true) || $item->status !== Status::Review
                || !ItemLifecycle::hasCurrentVerification($item)) {
                throw new WorkflowException('Automated acceptance requires a task or subtask in review with current verification.');
            }
            $event = AutomatedEvent::create('accept-review', $runId, $text);
            $item->automatedEvents ??= [];
            $item->automatedEvents[] = $event;
            $item->status = Status::Done;
            return $event;
        });
    }

    /** Shared lock-held path; only fixed internal operations may supply a callback. */
    private function authorizedItemMutation(string $id, string $runId, string $action, callable $change): mixed
    {
        return $this->withLock(function () use ($id, $runId, $action, $change): mixed {
            [$path, $chain, $item] = $this->strictAncestry($id);
            $runs = new RunStore($this->root);
            $runs->loadForUpdate($runId)->assertAuthorized($action, $chain, new \DateTimeImmutable('@'.time()));
            $acceptanceRaw = null;
            $acceptanceClock = null;
            if ($action === 'accept-review') {
                $acceptanceRaw = @file_get_contents($path);
                if ($acceptanceRaw === false) {
                    throw new WorkflowException('Cannot read item for automated acceptance.');
                }
                self::assertProofTimestampLoadable($acceptanceRaw);
                $parsed = FrontMatter::parse($acceptanceRaw);
                $captured = Item::fromArray($parsed['data'], $parsed['body']);
                if ($captured->toArray() !== $item->toArray() || $captured->body !== $item->body) {
                    throw new WorkflowException('Item changed while preparing automated acceptance.');
                }
                if (self::malformedCompletionApprovals($parsed['data'], $item)) {
                    throw new WorkflowException('Cannot safely preserve malformed approval metadata during automated acceptance.');
                }
                $typed = self::typedMetadata($acceptanceRaw);
                if (!self::rawStructureMatches($typed, $item)) {
                    throw new WorkflowException('Cannot safely validate raw item ancestry or dependencies during automated acceptance.');
                }
                $acceptanceClock = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                if (ItemLifecycle::classifyRawVerification($typed, $acceptanceClock) !== 'current') {
                    throw new WorkflowException('Automated acceptance requires a task or subtask in review with current verification.');
                }
            }
            $check = function () use ($runs, $runId, $id, $chain, $path, $action, $acceptanceRaw): void {
                [$currentPath, $currentChain] = $this->strictAncestry($id);
                if ($currentPath !== $path || $currentChain !== $chain) {
                    throw new WorkflowException('Item ancestry changed during authorization.');
                }
                if ($acceptanceRaw !== null && @file_get_contents($path) !== $acceptanceRaw) {
                    throw new WorkflowException('Item changed while preparing automated acceptance.');
                }
                $runs->loadForUpdate($runId)->assertAuthorized($action, $currentChain, new \DateTimeImmutable('@'.time()));
            };
            $before = clone $item;
            $result = $change($item);
            if ($item->id !== $before->id || $item->kind !== $before->kind || $item->parent !== $before->parent) {
                throw new WorkflowException('Run authority does not permit changing identity or ancestry.');
            }
            $eventIntent = in_array($action, ['decide', 'accept-review'], true) ? ['action' => $action, 'run_id' => $runId] : null;
            $this->persist($item, $before, targetPath: $path, beforeRename: $check, eventIntent: $eventIntent,
                completionIntent: $action === 'accept-review', approvalIntent: $action, acceptanceRaw: $acceptanceRaw, acceptanceClock: $acceptanceClock);

            return $result;
        });
    }

    /**
     * The model string-casts verified_at. Refuse collections before the v2
     * parser constructs that model, rather than emit a warning or lose type.
     * This preflight does not replace FrontMatter's full validation.
     */
    public static function assertProofTimestampLoadable(string $raw): void
    {
        $yaml = null;
        if (str_starts_with($raw, "<!-- workflow-item-v2 -->\n")) {
            if (preg_match('/\n<!-- workflow-end-v2 (\d+) (\d+) (\d+) -->\n\z/', $raw, $m)) {
                $offset = (int) $m[1] + strlen("\n<!-- workflow-body-v2 -->\n")
                    + (int) $m[2] + strlen("\n## Workflow metadata\n\n");
                $length = (int) $m[3];
                if ($offset >= 0 && $length >= 0 && $offset <= strlen($raw) && $length <= strlen($raw) - $offset) {
                    $yaml = substr($raw, $offset, $length);
                }
            }
        } else {
            $normalized = str_replace("\r\n", "\n", $raw);
            if (str_starts_with($normalized, "---\n")) {
                $end = strpos($normalized, "\n---\n", 4);
                if ($end === false && str_ends_with($normalized, "\n---")) {
                    $end = strlen($normalized) - 4;
                }
                if ($end !== false) {
                    $yaml = substr($normalized, 4, $end - 3);
                }
            }
        }
        if ($yaml === null) {
            return;
        }
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (\Throwable) {
            return; // Normal parser reports the malformed representation.
        }
        if ($data instanceof \stdClass && property_exists($data, 'verified_at')
            && (is_array($data->verified_at) || is_object($data->verified_at))) {
            throw new InvalidItemException('Cannot safely load a collection-valued verification timestamp; inspect the original record.');
        }
    }

    /** Preserve harmless extensions on legacy human approvals, not automated provenance. */
    public static function malformedCompletionApprovals(array $raw, Item $item): bool
    {
        if (array_intersect(RoutineAssessment::FIELDS, array_keys($item->extra)) !== []) {
            return RoutineAssessment::malformedRawApprovals($raw);
        }
        foreach (['approval' => 'scope_hash', 'design_approval' => 'design_hash'] as $key => $hash) {
            $value = $raw[$key] ?? null;
            if (!is_array($value) || array_is_list($value)
                || ($value['by'] ?? null) === 'automated' || array_key_exists('provenance', $value)) {
                if (RoutineAssessment::malformedRawApprovals([$key => $value])) {
                    return true;
                }
                continue;
            }
            $known = array_intersect_key($value, array_flip(['at', 'by', $hash, 'confirmation']));
            if (RoutineAssessment::malformedRawApprovals([$key => $known])) {
                return true;
            }
        }
        return false;
    }

    private static function rawStructureMatches(\stdClass $typed, Item $item): bool
    {
        if (property_exists($typed, 'parent') && $typed->parent !== $item->parent) {
            return false;
        }
        if (!property_exists($typed, 'depends_on')) {
            return true;
        }
        if (!is_array($typed->depends_on) || !array_is_list($typed->depends_on)) {
            return false;
        }
        $normalized = [];
        foreach ($typed->depends_on as $dependency) {
            if (!is_string($dependency) || trim($dependency) === '') {
                return false;
            }
            $normalized[] = trim($dependency);
        }
        return $normalized === $item->dependsOn;
    }

    /** Parse validated legacy/v2 metadata with YAML mapping shape retained. */
    public static function typedMetadata(string $raw, bool $forPreservation = true): \stdClass
    {
        self::assertProofTimestampLoadable($raw);
        FrontMatter::parse($raw);
        if (str_starts_with($raw, "<!-- workflow-item-v2 -->\n")) {
            preg_match('/\n<!-- workflow-end-v2 (\d+) (\d+) (\d+) -->\n\z/', $raw, $m);
            $offset = (int) $m[1] + strlen("\n<!-- workflow-body-v2 -->\n")
                + (int) $m[2] + strlen("\n## Workflow metadata\n\n");
            $yaml = substr($raw, $offset, (int) $m[3]);
        } else {
            $normalized = str_replace("\r\n", "\n", $raw);
            $end = strpos($normalized, "\n---\n", 4);
            if ($end === false) {
                $end = strlen($normalized) - 4;
            }
            $yaml = substr($normalized, 4, $end - 3);
        }
        // Aliases and tags need representation-aware handling beyond a parsed
        // value comparison. Do not confuse quoted or block-scalar text for syntax.
        if ($forPreservation && self::hasUnsupportedYamlReferences($yaml)) {
            throw new WorkflowException('Cannot safely preserve YAML aliases, anchors or tags.');
        }
        try {
            $typed = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (\Throwable $exception) {
            throw new WorkflowException('Cannot safely read typed item metadata.', 0, $exception);
        }
        if (!$typed instanceof \stdClass) {
            throw new WorkflowException('Cannot safely read typed item metadata mapping.');
        }
        return $typed;
    }

    private static function hasUnsupportedYamlReferences(string $yaml): bool
    {
        $quote = null;
        $blockIndent = null;
        foreach (explode("\n", $yaml) as $line) {
            preg_match('/^ */', $line, $indentMatch);
            $indent = strlen($indentMatch[0]);
            if ($blockIndent !== null) {
                if (trim($line) === '' || $indent > $blockIndent) {
                    continue;
                }
                $blockIndent = null;
            }
            $visible = '';
            $length = strlen($line);
            for ($i = 0; $i < $length; $i++) {
                $ch = $line[$i];
                if ($quote === "'") {
                    if ($ch === "'" && ($line[$i + 1] ?? '') === "'") {
                        $visible .= '  ';
                        $i++;
                    } else {
                        $visible .= ' ';
                        if ($ch === "'") $quote = null;
                    }
                } elseif ($quote === '"') {
                    if ($ch === '\\' && $i + 1 < $length) {
                        $visible .= '  ';
                        $i++;
                    } else {
                        $visible .= ' ';
                        if ($ch === '"') $quote = null;
                    }
                } elseif (($ch === "'" || $ch === '"') && preg_match('/(?:^|[:\[\]{},-])\s*$/', $visible)) {
                    $quote = $ch;
                    $visible .= ' ';
                } elseif ($ch === '#' && ($i === 0 || ctype_space($line[$i - 1]))) {
                    break;
                } else {
                    $visible .= $ch;
                }
            }
            if (preg_match('/(?:^\s*|[:\[\]{},]\s*|(?:^|\s)-\s+)(?:!|[&*](?=[^\s,\[\]{}]))/', $visible)) {
                return true;
            }
            if ($quote === null && preg_match('/(?:^|:\s*|-\s+)[|>](?:[1-9][+-]?|[+-][1-9]?)?\s*$/', $visible)) {
                $blockIndent = $indent;
            }
        }
        return false;
    }

    /** Strict recursive comparison; mapping order is not significant. */
    private static function sameTypedValue(mixed $left, mixed $right): bool
    {
        if ($left instanceof \stdClass && $right instanceof \stdClass) {
            $a = get_object_vars($left);
            $b = get_object_vars($right);
            if (count($a) !== count($b) || array_diff_key($a, $b) !== [] || array_diff_key($b, $a) !== []) {
                return false;
            }
            foreach ($a as $key => $value) {
                if (!self::sameTypedValue($value, $b[$key])) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($left) && is_array($right)) {
            if (array_keys($left) !== array_keys($right)) {
                return false;
            }
            foreach ($left as $key => $value) {
                if (!self::sameTypedValue($value, $right[$key])) {
                    return false;
                }
            }
            return true;
        }
        return $left === $right;
    }

    private static function rawBody(string $raw): string
    {
        FrontMatter::parse($raw);
        if (str_starts_with($raw, "<!-- workflow-item-v2 -->\n")) {
            preg_match('/\n<!-- workflow-end-v2 (\d+) (\d+) (\d+) -->\n\z/', $raw, $m);
            return substr($raw, (int) $m[1] + strlen("\n<!-- workflow-body-v2 -->\n"), (int) $m[2]);
        }
        if (preg_match('/\A---\r?\n.*?\r?\n---(?:\r?\n|\z)/s', $raw, $m) !== 1) {
            throw new WorkflowException('Cannot safely identify legacy item body.');
        }
        return substr($raw, strlen($m[0]));
    }

    /** Render the typed overlay without normalizing the original narrative. */
    private static function renderCompletionOverlay(\stdClass $data, string $body, bool $v2): string
    {
        try {
            $yaml = Yaml::dump($data, 64, 2, Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
            if (!str_ends_with($yaml, "\n")) {
                $yaml .= "\n";
            }
            if (!$v2) {
                return "---\n".$yaml."---\n".$body;
            }
            $parsed = Yaml::parse($yaml);
            if (!is_array($parsed)) {
                throw new WorkflowException('Cannot render completion metadata mapping.');
            }
            $intro = \Workflow\Read\HumanItemView::introduction(Item::fromArray($parsed, $body));
            return $intro."\n<!-- workflow-body-v2 -->\n".$body."\n## Workflow metadata\n\n".$yaml
                ."\n<!-- workflow-end-v2 ".strlen($intro).' '.strlen($body).' '.strlen($yaml)." -->\n";
        } catch (\Throwable $exception) {
            throw new WorkflowException('Cannot safely render typed completion metadata.', 0, $exception);
        }
    }

    /** Add one progress insertion without discarding existing narrative bytes. */
    private static function insertCompletionProgress(string $body, string $entry): string
    {
        $entry = str_replace(["\r\n", "\r"], "\n", $entry);
        $entry = trim($entry, "\n");
        if (preg_match('/^##[ \t]+Progress[ \t]*(?:\r?\n|\z)/m', $body, $match, PREG_OFFSET_CAPTURE)) {
            $start = $match[0][1] + strlen($match[0][0]);
            $offset = preg_match('/^##[ \t]+[^\r\n]*(?:\r?\n|\z)/m', $body, $next, PREG_OFFSET_CAPTURE, $start)
                ? $next[0][1] : strlen($body);
            $prefix = substr($body, 0, $offset);
            if (!str_ends_with($prefix, "\n")) {
                $prefix .= "\n";
            }
            return $prefix."\n".$entry."\n\n".substr($body, $offset);
        }
        return $body."\n\n## Progress\n\n".$entry."\n";
    }

    /**
     * Resolve every ancestor by unique physical item path, not by inferred
     * layout. Caller holds the project write lock.
     * @return array{string, list<string>, Item}
     */
    private function strictAncestry(string $target): array
    {
        $id = $target;
        $visited = [];
        $childKind = null;
        $targetPath = null;
        $targetItem = null;
        while ($id !== null) {
            if (!preg_match('/\A[ETS]-[0-9]+\z/', $id) || isset($visited[$id])) {
                throw new WorkflowException('Invalid or cyclic item ancestry.');
            }
            $visited[$id] = true;
            $paths = [];
            if (is_dir($this->itemsDir())) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->itemsDir(), \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if ($file->getFilename() === 'item.md' && basename($file->getPath()) === $id && $file->isFile()) {
                        $paths[] = $file->getPathname();
                    }
                }
            }
            if (count($paths) !== 1) {
                throw new WorkflowException('Missing or ambiguous item ancestry: '.$id);
            }
            $raw = @file_get_contents($paths[0]);
            if ($raw === false) {
                throw new WorkflowException('Cannot read item ancestry: '.$id);
            }
            self::assertProofTimestampLoadable($raw);
            $parsed = FrontMatter::parse($raw);
            $data = $parsed['data'];
            $kinds = ['E' => 'epic', 'T' => 'task', 'S' => 'subtask'];
            if (($data['id'] ?? null) !== $id || ($data['kind'] ?? null) !== $kinds[$id[0]] || !array_key_exists('parent', $data)) {
                throw new WorkflowException('Malformed item ancestry: '.$id);
            }
            $kind = $data['kind'];
            if ($childKind !== null && !(($childKind === 'task' && $kind === 'epic') || ($childKind === 'subtask' && $kind === 'task'))) {
                throw new WorkflowException('Invalid parent kind.');
            }
            $parent = $data['parent'];
            if (($parent !== null && (!is_string($parent) || $kind === 'epic')) || ($parent === null && $kind === 'subtask')) {
                throw new WorkflowException('Invalid parent.');
            }
            $item = Item::fromArray($data, $parsed['body']);
            if ($targetItem === null) {
                $targetPath = $paths[0];
                $targetItem = $item;
            }
            $childKind = $kind;
            $id = $parent;
        }

        return [$targetPath, array_keys($visited), $targetItem];
    }

    /**
     * Record explicit receipt intent, including identical receipts in one second.
     *
     * @param array<string, mixed> $receipt
     * @param list<string> $artifacts
     */
    public function recordReceipt(string $id, array $receipt, array $artifacts, string $progress): void
    {
        $this->mutateWithIntent($id, function (Item $item) use ($receipt, $artifacts, $progress): void {
            $item->lastResult = $receipt;
            $item->addArtifacts($artifacts);
            $this->appendProgress($item, $progress);
        }, $receipt);
    }

    /** Explicit completion route; generic writes cannot use its intent. */
    public function close(string $id, Status $status, string $reason, string $at, bool $force = false, ?callable $prepareReason = null, ?string &$proofClassification = null): bool
    {
        if (!in_array($status, [Status::Done, Status::Cancelled], true)) {
            throw new WorkflowException('Close requires status done or cancelled.');
        }

        return $this->withLock(function () use ($id, $status, $reason, $at, $force, $prepareReason, &$proofClassification): bool {
            $path = $this->itemPath($id);
            $raw = @file_get_contents($path);
            if ($raw === false) {
                throw new WorkflowException('Cannot read item for completion.');
            }
            self::assertProofTimestampLoadable($raw);
            $parsed = FrontMatter::parse($raw);
            $item = $this->load($id);
            $captured = Item::fromArray($parsed['data'], $parsed['body']);
            if ($captured->toArray() !== $item->toArray() || $captured->body !== $item->body) {
                throw new WorkflowException('Item changed while preparing completion.');
            }
            if (self::malformedCompletionApprovals($parsed['data'], $item)) {
                throw new WorkflowException('Cannot safely preserve malformed approval metadata during completion.');
            }
            $typed = self::typedMetadata($raw);
            if (!self::rawStructureMatches($typed, $item)) {
                throw new WorkflowException('Cannot safely validate raw item ancestry or dependencies during completion.');
            }
            $clock = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $proofClassification = ItemLifecycle::classifyRawVerification($typed, $clock);
            $verified = $proofClassification === 'current';
            $before = clone $item;
            if ($prepareReason !== null) {
                $original = $item->toArray();
                $body = $item->body;
                $reason = $prepareReason($item, $reason);
                if ($item->toArray() !== $original || $item->body !== $body) {
                    throw new WorkflowException('Close preparation cannot change the item target or metadata.');
                }
            }
            $item->status = $status;
            $safeAt = str_replace(["\r\n", "\r", "\n"], ["\n    ", "\n    ", "\n    "], $at);
            $entry = sprintf('- %s · closed as %s', $safeAt, $status->value);
            if ($reason !== '') {
                $entry .= "\n  Reason: ".str_replace(["\r\n", "\r", "\n"], ["\n    ", "\n    ", "\n    "], $reason);
            }
            if ($status === Status::Done && $before->status !== Status::Done && $force && !$verified) {
                $entry .= "\n- Verification exception: explicit --force; closed without a current successful verifier receipt.";
            }
            $item->body = self::insertCompletionProgress(self::rawBody($raw), $entry);
            $check = function () use ($id, $path, $raw): void {
                if ($this->itemPath($id) !== $path || @file_get_contents($path) !== $raw) {
                    throw new WorkflowException('Item changed while preparing completion.');
                }
            };
            $this->persist($item, $before, forceClose: $force, targetPath: $path, beforeRename: $check,
                completionIntent: true, ordinaryRaw: $raw, ordinaryClock: $clock, ordinaryProof: $verified);
            return $verified;
        });
    }

    /**
     * Record self-attested evidence and, only for a current passing snapshot,
     * close in the same item replacement. This does not authenticate the actor,
     * their coverage assertion, permissions or external non-file state.
     *
     * @return array{status: string, completion_basis: ?string, self_checked: bool, verified: bool, attempt_id: string, result: string}
     */
    public function closeWithSelfCheck(string $id, string $label, ?string $checkedSha256 = null, ?array $structured = null, string $reason = ''): array
    {
        if (trim($label) === '' || !preg_match('//u', $label) || ($checkedSha256 === null) === ($structured === null)) {
            throw new WorkflowException('A self-check label and exactly one evidence form are required.');
        }
        return $this->withLock(function () use ($id, $label, $checkedSha256, $structured, $reason): array {
            $path = $this->itemPath($id);
            $raw = @file_get_contents($path);
            if ($raw === false) {
                throw new WorkflowException('Cannot read item for self-check closure.');
            }
            self::assertProofTimestampLoadable($raw);
            $parsed = FrontMatter::parse($raw);
            $item = $this->load($id);
            $captured = Item::fromArray($parsed['data'], $parsed['body']);
            if ($captured->toArray() !== $item->toArray() || $captured->body !== $item->body) {
                throw new WorkflowException('Item changed while preparing self-check.');
            }
            $typed = self::typedMetadata($raw);
            if (!self::rawStructureMatches($typed, $item)) {
                throw new WorkflowException('Cannot safely validate raw item ancestry or dependencies during self-check.');
            }
            $priorTimestamp = $typed->verified_at ?? null;
            if ($priorTimestamp !== null && !is_string($priorTimestamp)) {
                throw new WorkflowException('Cannot safely preserve non-string prior verification timestamp during self-check.');
            }
            $assessment = RoutineAssessment::evaluate($item, $parsed['data']);
            if ($assessment['status'] !== 'current' || !in_array($item->status, [Status::Draft, Status::Todo, Status::InProgress], true)
                || $item->hasStaleApproval() || $item->hasStaleDesignApproval()) {
                throw new WorkflowException('Self-check closure refused: '.$assessment['reason'].' Existing approval, review and independent gates remain in force.');
            }
            if ($structured === null) {
                RoutineAssessment::hashValue($checkedSha256);
                if (count($item->owns) !== 1 || array_diff($item->artifacts, $item->owns) !== []) {
                    throw new WorkflowException('Simple self-check requires one owned file and no other artifact targets; use structured evidence.');
                }
                $target = $item->owns[0];
                RoutineAssessment::path($target);
                $evidence = ['version' => 1, 'form' => 'simple', 'text' => $label, 'path' => $target, 'sha256' => $checkedSha256];
                $snapshots = [['type' => 'file', 'path' => $target, 'sha256' => $checkedSha256]];
                $exclusions = [];
                $result = 'pass';
            } else {
                $normalized = RoutineAssessment::structuredEvidence($item, $structured);
                $evidence = $normalized['evidence'];
                $result = $normalized['result'];
                $snapshots = $evidence['snapshots'];
                $exclusions = $evidence['exclusions'];
                if ($result === 'pass' && !$this->snapshotsCoverTargets($item, $snapshots, $exclusions)) {
                    $result = 'incomplete';
                }
            }
            $before = clone $item;
            $entries = $item->extra['routine_assessments'];
            $entry = ['version' => 1, 'id' => 'SC-'.bin2hex(random_bytes(16)), 'recorded_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'assessment_id' => end($entries)['id'], 'item_fingerprint' => RoutineAssessment::fingerprint($item),
                'label' => $label, 'result' => $result, 'evidence' => $evidence, 'evidence_hash' => RoutineAssessment::evidenceHash($evidence)];
            $item->extra['routine_self_checks'] ??= [];
            $item->extra['routine_self_checks'][] = $entry;
            unset($item->extra['routine_current_self_check']);
            $check = function () use ($id, $path, $raw, $snapshots, $exclusions, $result, $before): void {
                $current = @file_get_contents($path);
                if ($current === false || $current !== $raw || $this->itemPath($id) !== $path) {
                    throw new WorkflowException('Item changed while recording self-check; recheck before closing.');
                }
                if ($result === 'pass') {
                    foreach ($before->dependsOn as $dependencyId) {
                        if ($this->load($dependencyId)->status !== Status::Done) {
                            throw new WorkflowException('Self-check closure requires completed dependency: '.$dependencyId);
                        }
                    }
                    $this->assertSnapshotsCurrent($snapshots, $exclusions);
                }
            };
            if ($result === 'pass') {
                $check();
                $item->extra['routine_current_self_check'] = $entry['id'];
                $item->status = Status::Done;
                $progress = '- '.$entry['recorded_at'].' · closed with self-attested self-check (not independent verification or user acceptance).';
            } else {
                $progress = '- '.$entry['recorded_at'].' · self-check '.$result.'; item remains open.';
            }
            if ($reason !== '') {
                $progress .= "\n- Self-check reason: ".str_replace(["\r\n", "\r", "\n"], [' ', ' ', ' '], $reason);
            }
            if ($priorTimestamp !== null) {
                try {
                    $encoded = json_encode($priorTimestamp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } catch (\JsonException $exception) {
                    throw new WorkflowException('Cannot safely preserve prior verification timestamp.', 0, $exception);
                }
                $progress .= "\n- Historical, no longer current verification: ".$encoded;
            }
            $item->body = self::insertCompletionProgress(self::rawBody($raw), $progress);
            $this->persist($item, $before, targetPath: $path, beforeRename: $check, routineIntent: true,
                selfCheckClose: $result === 'pass', selfCheckAttempt: true, selfCheckRaw: $raw);
            return ['status' => $item->status->value, 'completion_basis' => $result === 'pass' ? 'self-check' : null,
                'self_checked' => $result === 'pass', 'verified' => false, 'attempt_id' => $entry['id'], 'result' => $result];
        });
    }

    private function snapshotsCoverTargets(Item $item, array $snapshots, array $exclusions): bool
    {
        $targets = array_unique(array_merge($item->owns, $item->artifacts));
        foreach ($snapshots as $snapshot) {
            $withinTarget = false;
            foreach ($targets as $target) {
                if ($snapshot['path'] === $target || str_starts_with($snapshot['path'], $target.'/')) {
                    $withinTarget = true;
                }
            }
            if (!$withinTarget) {
                throw new WorkflowException('Snapshot is outside owned paths and artifact targets.');
            }
        }
        foreach ($targets as $target) {
            RoutineAssessment::path($target);
            $covered = false;
            foreach ($snapshots as $snapshot) {
                if ($snapshot['path'] === $target) {
                    $covered = true;
                } elseif ($snapshot['type'] === 'directory' && str_starts_with($target, $snapshot['path'].'/')) {
                    $member = substr($target, strlen($snapshot['path']) + 1);
                    $covered = $covered || in_array($member, array_column($snapshot['members'], 'path'), true);
                }
            }
            foreach ($exclusions as $exclusion) {
                if ($target === $exclusion['path'] || str_starts_with($target, $exclusion['path'].'/')) {
                    $covered = false;
                }
            }
            if (!$covered) {
                return false;
            }
        }
        return true;
    }

    private function assertSnapshotsCurrent(array $snapshots, array $exclusions): void
    {
        $excluded = array_column($exclusions, 'path');
        foreach ($snapshots as $snapshot) {
            $path = $snapshot['path'];
            foreach ($excluded as $excludedPath) {
                if ($path === $excludedPath || str_starts_with($path, $excludedPath.'/')) {
                    throw new WorkflowException('A snapshot root cannot be inside an exclusion.');
                }
            }
            $stat = $this->safeTargetStat($path);
            if ($snapshot['type'] === 'absent') {
                if ($stat !== null) {
                    throw new WorkflowException('A checked-absent target now exists: '.$path);
                }
            } elseif ($snapshot['type'] === 'file') {
                if ($stat === null || ($stat['mode'] & 0170000) !== 0100000
                    || !hash_equals($snapshot['sha256'], $this->safeFileHash($path, $stat))) {
                    throw new WorkflowException('Checked file is missing, unsupported or changed: '.$path);
                }
            } else {
                if ($stat === null || ($stat['mode'] & 0170000) !== 0040000) {
                    throw new WorkflowException('Checked directory is missing or unsupported: '.$path);
                }
                $members = [];
                $this->snapshotMembers($path, '', $excluded, $members);
                usort($members, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
                if ($members !== $snapshot['members']) {
                    throw new WorkflowException('Checked directory membership or contents changed: '.$path);
                }
            }
        }
    }

    /** Return lstat metadata, or null only after checking readable parent membership. */
    private function safeTargetStat(string $relative): ?array
    {
        RoutineAssessment::path($relative);
        $current = rtrim($this->root, '/');
        $parts = explode('/', $relative);
        foreach ($parts as $index => $part) {
            $entries = @scandir($current);
            if ($entries === false) {
                throw new WorkflowException('Cannot inspect snapshot parent directory.');
            }
            if (!in_array($part, $entries, true)) {
                return null;
            }
            $current .= '/'.$part;
            clearstatcache(true, $current);
            $stat = @lstat($current);
            if ($stat === false || ($stat['mode'] & 0170000) === 0120000) {
                throw new WorkflowException('Snapshot path is unreadable or contains a symlink.');
            }
            if ($index < count($parts) - 1 && ($stat['mode'] & 0170000) !== 0040000) {
                throw new WorkflowException('Snapshot parent is not a directory.');
            }
        }
        return $stat;
    }

    private function safeFileHash(string $relative, array $expected): string
    {
        $full = rtrim($this->root, '/').'/'.$relative;
        $handle = @fopen($full, 'rb');
        if ($handle === false) {
            throw new WorkflowException('Cannot read checked file: '.$relative);
        }
        try {
            $actual = fstat($handle);
            if ($actual === false || $actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']
                || ($actual['mode'] & 0170000) !== 0100000) {
                throw new WorkflowException('Checked file changed while opening: '.$relative);
            }
            $context = hash_init('sha256');
            $read = hash_update_stream($context, $handle);
            if ($read === false || $read !== $actual['size']) {
                throw new WorkflowException('Cannot hash checked file: '.$relative);
            }
            $hash = hash_final($context);
            $after = $this->safeTargetStat($relative);
            if ($after === null || $after['dev'] !== $expected['dev'] || $after['ino'] !== $expected['ino']
                || $after['size'] !== $actual['size'] || $after['mtime'] !== $actual['mtime']) {
                throw new WorkflowException('Checked file changed while hashing: '.$relative);
            }
            return $hash;
        } finally {
            fclose($handle);
        }
    }

    private function snapshotMembers(string $root, string $prefix, array $excluded, array &$members): void
    {
        $directory = $root.($prefix === '' ? '' : '/'.$prefix);
        $entries = @scandir(rtrim($this->root, '/').'/'.$directory);
        if ($entries === false) {
            throw new WorkflowException('Cannot inspect checked directory: '.$directory);
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $relative = $prefix === '' ? $name : $prefix.'/'.$name;
            $fullRelative = $root.'/'.$relative;
            if (in_array($fullRelative, $excluded, true)) {
                continue;
            }
            $stat = $this->safeTargetStat($fullRelative);
            if ($stat === null) {
                throw new WorkflowException('Directory membership changed while checking.');
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                $members[] = ['path' => $relative, 'type' => 'directory'];
                $this->snapshotMembers($root, $relative, $excluded, $members);
            } elseif ($type === 0100000) {
                $members[] = ['path' => $relative, 'type' => 'file', 'sha256' => $this->safeFileHash($fullRelative, $stat)];
            } else {
                throw new WorkflowException('Unsupported checked directory member: '.$fullRelative);
            }
        }
    }

    /** @param array<string, mixed>|null $receipt */
    private function mutateWithIntent(string $id, callable $callback, ?array $receipt = null, bool $forceClose = false, bool $completionIntent = false, ?object $markerIntent = null): mixed
    {
        return $this->withLock(function () use ($id, $callback, $receipt, $forceClose, $completionIntent, $markerIntent): mixed {
            $item = $this->load($id);
            $before = clone $item;
            $result = $callback($item);
            if ($item->id !== $id) {
                throw new InvalidItemException(sprintf('Cannot change item id %s to %s.', $id, $item->id));
            }
            $this->persist($item, $before, $receipt, $forceClose, completionIntent: $completionIntent, markerIntent: $markerIntent);

            return $result;
        });
    }

    public function nextId(Kind $kind): string
    {
        $prefix = $kind->prefix();
        $max = 0;

        foreach ($this->ids() as $id) {
            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/', $id, $match) === 1) {
                $max = max($max, (int) $match[1]);
            }
        }

        return sprintf('%s-%03d', $prefix, $max + 1);
    }

    public function appendProgress(Item $item, string $entry): void
    {
        $item->body = self::appendToSection($item->body, 'Progress', $entry);
    }

    public static function replaceSection(string $body, string $heading, string $content, ?string $id = null): string
    {
        if ($heading === 'Design') {
            $layout = Item::designLayout($body);
            $body = $layout['body'];
            if ($layout['start'] !== null) {
                if (!$layout['eligible']) {
                    throw new WorkflowException(self::ambiguousDesignMessage($id));
                }
                return substr($body, 0, $layout['content_start'])."\n\n".rtrim($content)."\n\n".substr($body, $layout['end']);
            }
            $candidate = rtrim($body)."\n\n## Design\n\n".rtrim($content)."\n";
            if (!Item::designLayout($candidate)['eligible']) {
                throw new WorkflowException(self::ambiguousDesignMessage($id));
            }
            return $candidate;
        }
        $pattern = '/(^##[ \t]+'.preg_quote($heading, '/').'[ \t]*$\n)(.*?)(?='.Item::sectionBoundary($heading).'|\z)/ms';

        if (preg_match($pattern, $body) === 1) {
            return (string) preg_replace_callback(
                $pattern,
                static fn (array $match): string => $match[1]."\n".rtrim($content)."\n\n",
                $body,
                1,
            );
        }

        return rtrim($body)."\n\n## ".$heading."\n\n".rtrim($content)."\n";
    }

    private static function ambiguousDesignMessage(?string $id): string
    {
        return ($id !== null ? $id.': ' : '').'ambiguous Design layout: the first Design heading is inside a comment or code fence; inspect the record and arrange an authorized repair.';
    }

    public function withLock(callable $callback): mixed
    {
        $lockDirectory = $this->workflowDir().'/.locks';
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0777, true) && !is_dir($lockDirectory)) {
            throw new WorkflowException(sprintf('Cannot create lock directory: %s', $lockDirectory));
        }

        $factory = new LockFactory(new FlockStore($lockDirectory));
        $lock = $factory->createLock('workflow-write');

        if (!$lock->acquire(false)) {
            throw new WorkflowException('Another workflow write is in progress; retry.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed>|null $receipt */
    private function persist(Item $item, ?Item $before = null, ?array $receipt = null, bool $forceClose = false, ?string $targetPath = null, ?callable $beforeRename = null, ?array $eventIntent = null, bool $routineIntent = false, bool $selfCheckClose = false, bool $completionIntent = false, bool $selfCheckAttempt = false, ?string $approvalIntent = null, ?object $markerIntent = null, ?string $acceptanceRaw = null, ?\DateTimeImmutable $acceptanceClock = null, ?string $selfCheckRaw = null, ?string $ordinaryRaw = null, ?\DateTimeImmutable $ordinaryClock = null, ?bool $ordinaryProof = null): void
    {
        // A routine-origin item with direct run provenance must stay on the
        // gated path. Ordinary approvals and generic writes cannot erase or
        // rewrite that provenance; only the corresponding authorized run
        // approval operation can replace it with another automated approval.
        if ($before !== null && array_key_exists('routine_origin', $before->extra)) {
            foreach (['approval' => 'scope-approve', 'designApproval' => 'design-approve'] as $field => $action) {
                $oldApproval = $before->{$field};
                $newApproval = $item->{$field};
                if ($oldApproval !== null && ($oldApproval->provenance !== null || $oldApproval->by === 'automated')
                    && $oldApproval->toArray() !== $newApproval?->toArray()
                    && !($approvalIntent === $action && $newApproval?->provenance !== null)) {
                    throw new WorkflowException('Direct automated approval provenance cannot be removed or replaced by an ordinary write; applicable run gates remain in force.');
                }
            }
        }
        if ($before?->status === Status::Done && isset($before->extra['routine_current_self_check']) && $receipt !== null) {
            throw new WorkflowException('Completed self-check evidence is historical; create an approved follow-up item.');
        }
        if ($before?->status !== Status::Done && $item->status === Status::Done
            && !$completionIntent && !$selfCheckClose) {
            throw new WorkflowException('Use workflow close to enter done; generic writes cannot complete an item.');
        }
        if ($before !== null && array_intersect(RoutineAssessment::FIELDS, array_keys($before->extra)) !== []) {
            $raw = @file_get_contents($targetPath ?? $this->itemPath($before->id));
            if ($raw === false || RoutineAssessment::malformedRawApprovals(FrontMatter::parse($raw)['data'])) {
                throw new WorkflowException('Cannot rewrite routine item with malformed approval metadata.');
            }
        }
        if (!$routineIntent) {
            foreach (RoutineAssessment::FIELDS as $field) {
                if (array_key_exists($field, $item->extra) !== ($before !== null && array_key_exists($field, $before->extra))
                    || ($item->extra[$field] ?? null) !== ($before?->extra[$field] ?? null)) {
                    throw new WorkflowException('Routine records cannot be changed by this operation.');
                }
            }
            if ($before !== null && array_key_exists('routine_current_self_check', $item->extra)
                && ($receipt !== null || $before->lastResult !== $item->lastResult
                || RoutineAssessment::fingerprint($before) !== RoutineAssessment::fingerprint($item))) {
                unset($item->extra['routine_current_self_check']);
            }
        }
        if (array_key_exists('automated_events', $item->extra)) {
            throw new InvalidItemException('automated_events cannot be supplied as extra metadata.');
        }
        if ($item->automatedEvents !== null) {
            AutomatedEvent::validate($item->automatedEvents);
        }
        $oldEvents = $before?->automatedEvents;
        if ($eventIntent === null) {
            if ($oldEvents !== $item->automatedEvents) {
                throw new WorkflowException('Automated events cannot be changed by this operation.');
            }
        } else {
            $old = $oldEvents ?? [];
            $new = $item->automatedEvents ?? [];
            $event = end($new);
            if (count($new) !== count($old) + 1 || array_slice($new, 0, -1) !== $old
                || !is_array($event) || $event['action'] !== $eventIntent['action'] || $event['run_id'] !== $eventIntent['run_id']) {
                throw new WorkflowException('Invalid automated event mutation.');
            }
        }
        $proofClock = $ordinaryClock ?? $acceptanceClock ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $beforeProof = $ordinaryProof;
        if ($before !== null && $beforeProof === null) {
            $proofRaw = $selfCheckRaw ?? $acceptanceRaw ?? @file_get_contents($targetPath ?? $this->itemPath($before->id));
            if ($proofRaw === false) {
                throw new WorkflowException('Cannot read original verification metadata.');
            }
            $beforeProof = ItemLifecycle::classifyRawVerification(
                self::typedMetadata($proofRaw),
                $proofClock,
            ) === 'current';
        }
        $unverifiedException = ItemLifecycle::apply($before, $item, $receipt, $forceClose, $selfCheckClose, $selfCheckAttempt,
            ordinaryClose: $ordinaryRaw !== null, beforeProof: $beforeProof, proofClock: $proofClock);
        if (in_array($item->kind, [Kind::Task, Kind::Subtask], true)
            && $item->status->isOpen() && $item->phase === Phase::Implement
            && ($before === null || $before->phase !== Phase::Implement || !$before->status->isOpen()
                || ($item->status === Status::InProgress && $before->status !== Status::InProgress)
                || ($markerIntent->phase ?? false)
                || (($markerIntent->status ?? false) && $item->status === Status::InProgress))) {
            $layout = Item::designLayout($item->body);
            if ($layout['start'] !== null && !$layout['eligible']) {
                throw new WorkflowException(self::ambiguousDesignMessage($item->id));
            }
            if (!$layout['present']) {
                throw new WorkflowException($before === null
                    ? 'Cannot create task in implementation phase without a recorded Design; create it in plan or design phase, record its Design, then request phase=implement.'
                    : $item->id.': implementation marker requires a syntactically present recorded Design; record one with workflow design '.$item->id.' --text ... or --file ..., then retry.');
            }
        }
        $items = [];
        foreach ($this->ids() as $id) {
            $path = $this->itemPath($id);
            if (!is_file($path)) {
                continue;
            }
            $raw = file_get_contents($path);
            if ($raw === false) {
                continue;
            }
            try {
                self::assertProofTimestampLoadable($raw);
                $data = FrontMatter::parse($raw)['data'];
                // References resolve by directory ID. Keep structural edges
                // even when declared IDs or nonstructural metadata are broken;
                // this projection is never written back as an automatic repair.
                $items[$id] = Item::fromArray([
                    'id' => $id,
                    'kind' => $data['kind'] ?? null,
                    'parent' => $data['parent'] ?? null,
                    'depends_on' => $data['depends_on'] ?? [],
                ], '');
            } catch (InvalidItemException) {
                // Unparseable structure remains a full-validate diagnostic,
                // not a gate on edits to unrelated records.
            }
        }
        $result = (new StructureValidator())->validateCandidate($item, $items);
        if (!$result->ok()) {
            throw new InvalidItemException(implode("\n", $result->errors));
        }

        if ($unverifiedException && $ordinaryRaw === null) {
            $this->appendProgress($item, '- Verification exception: explicit --force; closed without a current successful verifier receipt.');
        }
        $item->updated = gmdate('c');
        $path = $targetPath ?? $this->itemPath($item->id);
        if ($before === null) {
            $v2 = true;
        } else {
            $existing = @file_get_contents($path);
            if ($existing === false) {
                throw new WorkflowException('Cannot read existing item before writing: '.$item->id);
            }
            FrontMatter::parse($existing);
            $v2 = str_starts_with($existing, "<!-- workflow-item-v2 -->\n");
        }
        $contents = $v2 ? FrontMatter::renderV2($item->toArray(), $item->body) : FrontMatter::render($item->toArray(), $item->body);
        if ($acceptanceRaw !== null) {
            $expected = self::typedMetadata($acceptanceRaw);
            $candidate = self::typedMetadata($contents);
            $expected->status = $candidate->status ?? null;
            $expected->updated = $candidate->updated ?? null;
            $oldEvents = $expected->automated_events ?? [];
            if (!is_array($oldEvents)) {
                throw new WorkflowException('Cannot preserve automated acceptance metadata.');
            }
            $events = $candidate->automated_events ?? null;
            if (!is_array($events) || count($events) !== count($oldEvents) + 1
                || !self::sameTypedValue($oldEvents, array_slice($events, 0, -1))) {
                throw new WorkflowException('Cannot preserve automated acceptance metadata.');
            }
            $expected->automated_events = [...$oldEvents, end($events)];
            $body = self::rawBody($acceptanceRaw);
            $contents = self::renderCompletionOverlay($expected, $body, $v2);
            $candidate = self::typedMetadata($contents);
            if (!self::sameTypedValue($expected, $candidate)) {
                throw new WorkflowException('Cannot safely preserve typed item metadata during automated acceptance.');
            }
            if ($acceptanceClock === null || ItemLifecycle::classifyRawVerification($candidate, $acceptanceClock) !== 'current'
                || self::rawBody($contents) !== $body) {
                throw new WorkflowException('Cannot safely preserve verification or item narrative during automated acceptance.');
            }
        }
        if ($selfCheckRaw !== null) {
            $expected = self::typedMetadata($selfCheckRaw);
            $candidate = self::typedMetadata($contents);
            $expected->status = $candidate->status ?? null;
            $expected->updated = $candidate->updated ?? null;
            if (property_exists($expected, 'verified_at') && $expected->verified_at !== null) {
                $expected->verified_at = null;
            }
            $oldChecks = $expected->routine_self_checks ?? [];
            $checks = $candidate->routine_self_checks ?? null;
            if (!is_array($oldChecks) || !is_array($checks) || count($checks) !== count($oldChecks) + 1
                || !self::sameTypedValue($oldChecks, array_slice($checks, 0, -1))) {
                throw new WorkflowException('Cannot safely preserve self-check history.');
            }
            $expected->routine_self_checks = [...$oldChecks, end($checks)];
            if (property_exists($candidate, 'routine_current_self_check')) {
                $expected->routine_current_self_check = $candidate->routine_current_self_check;
            } else {
                unset($expected->routine_current_self_check);
            }
            $body = $item->body;
            $contents = self::renderCompletionOverlay($expected, $body, $v2);
            $rendered = self::typedMetadata($contents);
            if (!self::sameTypedValue($expected, $rendered) || self::rawBody($contents) !== $body) {
                throw new WorkflowException('Cannot safely preserve self-check item metadata or narrative.');
            }
        }
        if ($ordinaryRaw !== null) {
            $expected = self::typedMetadata($ordinaryRaw);
            $expected->status = $item->status->value;
            $expected->updated = $item->updated;
            $body = $item->body;
            $contents = self::renderCompletionOverlay($expected, $body, $v2);
            $candidate = self::typedMetadata($contents);
            if (!self::sameTypedValue($expected, $candidate) || self::rawBody($contents) !== $body
                || $ordinaryClock === null
                || (ItemLifecycle::classifyRawVerification($candidate, $ordinaryClock) === 'current') !== $ordinaryProof) {
                throw new WorkflowException('Cannot safely preserve completion metadata or narrative.');
            }
        }
        $this->atomicWrite($path, $contents, $beforeRename);
    }

    private function atomicWrite(string $path, string $contents, ?callable $beforeRename = null): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new WorkflowException(sprintf('Cannot create directory: %s', $directory));
        }

        $temporary = $directory.'/.'.basename($path).'.'.bin2hex(random_bytes(16)).'.tmp';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new WorkflowException(sprintf('Cannot write temporary file: %s', $temporary));
        }

        try {
            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = @fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    throw new WorkflowException(sprintf('Cannot write temporary file: %s', $temporary));
                }
                $offset += $written;
            }
            if (!@fflush($handle) || !@fsync($handle)) {
                throw new WorkflowException(sprintf('Cannot flush temporary file: %s', $temporary));
            }
            if (!@fclose($handle)) {
                $handle = null;
                throw new WorkflowException(sprintf('Cannot close temporary file: %s', $temporary));
            }
            $handle = null;
            if ($beforeRename !== null) {
                $beforeRename();
            }
            if (!@rename($temporary, $path)) {
                throw new WorkflowException(sprintf('Cannot replace file: %s; inspect before retrying.', $path));
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public static function appendToSection(string $body, string $heading, string $entry): string
    {
        $entry = trim($entry);
        if ($entry === '') {
            return $body;
        }

        $pattern = '/(^##[ \t]+'.preg_quote($heading, '/').'[ \t]*$\n)(.*?)(?=^##[ \t]+|\z)/ms';
        if (preg_match($pattern, $body) === 1) {
            return preg_replace_callback(
                $pattern,
                static function (array $match) use ($entry): string {
                    $content = rtrim($match[2]);

                    return $match[1].($content !== '' ? $content."\n\n" : "\n").$entry."\n\n";
                },
                $body,
                1,
            );
        }

        return rtrim($body)."\n\n## ".$heading."\n\n".$entry."\n";
    }
}
