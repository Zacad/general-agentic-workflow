<?php

declare(strict_types=1);

namespace Workflow\Domain;

/**
 * Routine metadata is a self-declared classification, not an approval,
 * permission, check result or independent verifier receipt.
 */
final class RoutineAssessment
{
    public const FIELDS = ['routine_origin', 'routine_assessments', 'routine_self_checks', 'routine_current_self_check'];

    /** @return array{status: string, reason: string} */
    public static function evaluate(Item $item, ?array $raw = null): array
    {
        $extra = $item->extra;
        $present = array_intersect(self::FIELDS, array_keys($extra));
        if ($present === []) {
            return ['status' => 'absent', 'reason' => 'No routine origin or assessment.'];
        }
        $origin = $extra['routine_origin'] ?? null;
        $history = $extra['routine_assessments'] ?? null;
        if (!is_array($origin) || array_keys($origin) !== ['version', 'mode', 'created_at']
            || $origin['version'] !== 1 || $origin['mode'] !== 'routine'
            || !self::timestamp($origin['created_at'])
            || !is_array($history) || !array_is_list($history) || $history === []) {
            return ['status' => 'malformed', 'reason' => 'Invalid routine origin or assessment history.'];
        }
        $ids = [];
        foreach ($history as $entry) {
            if (!is_array($entry) || array_keys($entry) !== ['version', 'id', 'recorded_at', 'fingerprint']
                || $entry['version'] !== 1 || !is_string($entry['id'])
                || !preg_match('/\ARA-[0-9a-f]{32}\z/', $entry['id'])
                || isset($ids[$entry['id']]) || !self::timestamp($entry['recorded_at'])
                || !is_string($entry['fingerprint']) || !preg_match('/\A[0-9a-f]{64}\z/', $entry['fingerprint'])) {
                return ['status' => 'malformed', 'reason' => 'Invalid routine assessment history.'];
            }
            $ids[$entry['id']] = $entry['fingerprint'];
        }
        try {
            self::validateSelfCheckHistory($item, $ids);
        } catch (WorkflowException $exception) {
            return ['status' => 'malformed', 'reason' => $exception->getMessage()];
        }
        if (!in_array($item->kind, [Kind::Task, Kind::Subtask], true)) {
            return ['status' => 'malformed', 'reason' => 'Routine origin requires a task or subtask.'];
        }
        $provenance = self::directProvenance($item, $raw);
        if ($provenance !== null) {
            return ['status' => 'malformed', 'reason' => $provenance];
        }
        if (!hash_equals(end($history)['fingerprint'], self::fingerprint($item))) {
            return ['status' => 'stale', 'reason' => 'Item target changed; reassessment is required. If the work remains routine and its gates permit, run "workflow set '.$item->id.' --reassess".'];
        }
        return ['status' => 'current', 'reason' => 'Routine assessment is current; it is not approval or permission.'];
    }

    /**
     * Raw front matter is required at persistence boundaries: Item::fromArray
     * intentionally discards scalar approval fields on legacy records.
     */
    public static function directProvenance(Item $item, ?array $raw = null): ?string
    {
        if ($raw !== null) {
            if (self::malformedRawApprovals($raw)) {
                return 'Malformed approval provenance requires the existing gated route.';
            }
            foreach (['approval' => 'scope_hash', 'design_approval' => 'design_hash'] as $key => $hashKey) {
                $value = $raw[$key] ?? null;
                if ($value === null) {
                    continue;
                }
                if (array_key_exists('provenance', $value) || $value['by'] === 'automated') {
                    return 'Direct automated approval provenance requires the existing gated route.';
                }
            }
        }
        if ($item->approval?->provenance !== null || $item->designApproval?->provenance !== null
            || $item->approval?->by === 'automated' || $item->designApproval?->by === 'automated'
            || ($item->automatedEvents ?? []) !== []) {
            return 'Direct automated provenance requires the existing gated route.';
        }
        return null;
    }

    /** Detect fields the tolerant legacy Item parser might otherwise discard. */
    public static function malformedRawApprovals(array $raw): bool
    {
        foreach (['approval' => 'scope_hash', 'design_approval' => 'design_hash'] as $key => $hashKey) {
            $value = $raw[$key] ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_array($value) || array_is_list($value)
                || array_diff(array_keys($value), ['at', 'by', $hashKey, 'confirmation', 'provenance']) !== []
                || !isset($value['at'], $value['by'], $value[$hashKey])
                || !is_string($value['at']) || trim($value['at']) === ''
                || !is_string($value['by']) || trim($value['by']) === ''
                || !is_string($value[$hashKey]) || !preg_match('/\A[0-9a-f]{64}\z/', $value[$hashKey])
                || (array_key_exists('confirmation', $value) && !is_string($value['confirmation']))) {
                return true;
            }
            try {
                Approval::fromArray($value);
            } catch (InvalidItemException) {
                return true;
            }
        }
        return false;
    }

    public static function fingerprint(Item $item): string
    {
        $body = str_replace("\r\n", "\n", $item->body);
        preg_match_all('/^##[ \t]+(Plan|Design|Decisions|Progress)[ \t]*$/m', $body, $matches, PREG_OFFSET_CAPTURE);
        $sections = ['Plan' => [], 'Design' => [], 'Decisions' => []];
        foreach ($matches[0] as $index => [$heading, $offset]) {
            $name = $matches[1][$index][0];
            if ($name === 'Progress') {
                continue;
            }
            $start = $offset + strlen($heading);
            $end = $matches[0][$index + 1][1] ?? strlen($body);
            $sections[$name][] = trim(substr($body, $start, $end - $start));
        }
        $decisions = array_values(array_filter($item->automatedEvents ?? [], static fn (array $event): bool => $event['action'] === 'decide'));
        $payload = [
            'version' => 1, 'id' => $item->id, 'kind' => $item->kind->value, 'parent' => $item->parent,
            'title' => $item->title, 'outcome' => $item->outcome, 'scope_in' => array_values($item->scopeIn),
            'scope_out' => array_values($item->scopeOut), 'acceptance' => array_values($item->acceptance),
            'depends_on' => array_values($item->dependsOn), 'owns' => array_values($item->owns),
            'artifacts' => array_values($item->artifacts), 'plan' => $sections['Plan'], 'design' => $sections['Design'],
            'decisions' => $sections['Decisions'], 'automated_decisions' => $decisions,
        ];
        return hash('sha256', "workflow:routine-assessment:v1\n".json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public static function newEntry(Item $item): array
    {
        return ['version' => 1, 'id' => 'RA-'.bin2hex(random_bytes(16)),
            'recorded_at' => gmdate('Y-m-d\TH:i:s\Z'), 'fingerprint' => self::fingerprint($item)];
    }

    /**
     * Normalize and validate caller-supplied evidence without executing checks.
     * An incomplete claimed pass is retained as incomplete, never promoted.
     *
     * @return array{evidence: array, result: string}
     */
    public static function structuredEvidence(Item $item, array $input, bool $checkMappings = true): array
    {
        self::keys($input, ['version', 'checker', 'checked_at', 'environment', 'result', 'checks', 'snapshots', 'exclusions', 'non_file_state', 'limits']);
        if ($input['version'] !== 1 || !self::text($input['checker']) || !self::checkedTimestamp($input['checked_at'])
            || !self::text($input['environment']) || !in_array($input['result'], ['pass', 'fail', 'blocked', 'unrun'], true)) {
            throw new WorkflowException('Invalid self-check evidence header.');
        }
        foreach (['checks', 'snapshots', 'exclusions', 'limits'] as $field) {
            if (!is_array($input[$field]) || !array_is_list($input[$field])) {
                throw new WorkflowException('Self-check '.$field.' must be a list.');
            }
        }
        $ids = []; $coverage = []; $complete = true; $checks = [];
        foreach ($input['checks'] as $check) {
            self::keys($check, ['id', 'required', 'method', 'result', 'observed', 'covers']);
            if (!self::text($check['id']) || isset($ids[$check['id']]) || !is_bool($check['required'])
                || !self::text($check['method']) || !self::text($check['observed'])
                || !in_array($check['result'], ['pass', 'fail', 'blocked', 'unrun'], true)
                || !is_array($check['covers']) || !array_is_list($check['covers'])) {
                throw new WorkflowException('Invalid self-check observation.');
            }
            $ids[$check['id']] = true;
            $covers = [];
            foreach ($check['covers'] as $mapping) {
                if (!is_string($mapping) || ($mapping !== 'outcome' && !preg_match('/\Aacceptance:[1-9][0-9]*\z/', $mapping))
                    || in_array($mapping, $covers, true)
                    || ($checkMappings && $mapping !== 'outcome' && (int) substr($mapping, 11) > count($item->acceptance))) {
                    throw new WorkflowException('Invalid self-check coverage mapping.');
                }
                $covers[] = $mapping;
                if ($check['result'] === 'pass') {
                    $coverage[$mapping] = true;
                }
            }
            if ($check['required'] && $check['result'] !== 'pass') {
                $complete = false;
            }
            $checks[] = ['id' => $check['id'], 'required' => $check['required'], 'method' => $check['method'],
                'result' => $check['result'], 'observed' => $check['observed'], 'covers' => $covers];
        }
        $snapshots = []; $paths = [];
        foreach ($input['snapshots'] as $snapshot) {
            if (!is_array($snapshot) || !isset($snapshot['type'], $snapshot['path'])
                || !in_array($snapshot['type'], ['file', 'directory', 'absent'], true)) {
                throw new WorkflowException('Invalid snapshot.');
            }
            self::path($snapshot['path']);
            if (isset($paths[$snapshot['path']])) {
                throw new WorkflowException('Duplicate snapshot path.');
            }
            $paths[$snapshot['path']] = true;
            if ($snapshot['type'] === 'file') {
                self::keys($snapshot, ['type', 'path', 'sha256']);
                self::hashValue($snapshot['sha256']);
                $snapshots[] = ['type' => 'file', 'path' => $snapshot['path'], 'sha256' => $snapshot['sha256']];
            } elseif ($snapshot['type'] === 'absent') {
                self::keys($snapshot, ['type', 'path']);
                $snapshots[] = ['type' => 'absent', 'path' => $snapshot['path']];
            } else {
                self::keys($snapshot, ['type', 'path', 'members']);
                if (!is_array($snapshot['members']) || !array_is_list($snapshot['members'])) {
                    throw new WorkflowException('Directory members must be a list.');
                }
                $members = []; $previous = null;
                foreach ($snapshot['members'] as $member) {
                    if (!is_array($member) || !isset($member['path'], $member['type'])
                        || !in_array($member['type'], ['file', 'directory'], true)) {
                        throw new WorkflowException('Invalid directory member.');
                    }
                    self::path($member['path']);
                    if ($previous !== null && strcmp($previous, $member['path']) >= 0) {
                        throw new WorkflowException('Directory members must be unique and sorted.');
                    }
                    $previous = $member['path'];
                    if ($member['type'] === 'file') {
                        self::keys($member, ['path', 'type', 'sha256']);
                        self::hashValue($member['sha256']);
                        $members[] = ['path' => $member['path'], 'type' => 'file', 'sha256' => $member['sha256']];
                    } else {
                        self::keys($member, ['path', 'type']);
                        $members[] = ['path' => $member['path'], 'type' => 'directory'];
                    }
                }
                $snapshots[] = ['type' => 'directory', 'path' => $snapshot['path'], 'members' => $members];
            }
        }
        $exclusions = [];
        foreach ($input['exclusions'] as $exclusion) {
            self::keys($exclusion, ['path', 'reason']);
            self::path($exclusion['path']);
            if (!self::text($exclusion['reason'])) {
                throw new WorkflowException('Exclusions require a reason.');
            }
            $exclusions[] = ['path' => $exclusion['path'], 'reason' => $exclusion['reason']];
        }
        $limits = [];
        foreach ($input['limits'] as $limit) {
            self::keys($limit, ['description', 'material']);
            if (!self::text($limit['description']) || !is_bool($limit['material'])) {
                throw new WorkflowException('Invalid self-check limit.');
            }
            $complete = $complete && !$limit['material'];
            $limits[] = ['description' => $limit['description'], 'material' => $limit['material']];
        }
        $state = $input['non_file_state'];
        if ($state !== 'none') {
            if (!is_array($state) || !array_is_list($state) || $state === []) {
                throw new WorkflowException('Non-file state must be none or a list of observations.');
            }
            $normalized = []; $names = [];
            foreach ($state as $observation) {
                self::keys($observation, ['name', 'method', 'value', 'current']);
                if (!self::text($observation['name']) || isset($names[$observation['name']])
                    || !self::text($observation['method']) || !is_string($observation['value']) || !is_string($observation['current'])
                    || !preg_match('//u', $observation['value']) || !preg_match('//u', $observation['current'])) {
                    throw new WorkflowException('Invalid non-file state observation.');
                }
                $names[$observation['name']] = true;
                $complete = $complete && $observation['value'] === $observation['current'];
                $normalized[] = ['name' => $observation['name'], 'method' => $observation['method'],
                    'value' => $observation['value'], 'current' => $observation['current']];
            }
            $state = $normalized;
        }
        $evidence = ['version' => 1, 'checker' => $input['checker'], 'checked_at' => $input['checked_at'],
            'environment' => $input['environment'], 'result' => $input['result'], 'checks' => $checks,
            'snapshots' => $snapshots, 'exclusions' => $exclusions, 'non_file_state' => $state, 'limits' => $limits];
        $complete = $complete && isset($coverage['outcome']) && $snapshots !== [];
        foreach ($item->acceptance as $index => $_) {
            $complete = $complete && isset($coverage['acceptance:'.($index + 1)]);
        }
        return ['evidence' => $evidence, 'result' => $input['result'] === 'pass' && !$complete ? 'incomplete' : $input['result']];
    }

    public static function evidenceHash(array $evidence): string
    {
        return hash('sha256', "workflow:self-check:v1\n".json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @param array<string, string> $assessments */
    private static function validateSelfCheckHistory(Item $item, array $assessments): void
    {
        $history = $item->extra['routine_self_checks'] ?? [];
        if (!is_array($history) || !array_is_list($history)) {
            throw new WorkflowException('Invalid self-check history.');
        }
        $ids = [];
        foreach ($history as $entry) {
            self::keys($entry, ['version', 'id', 'recorded_at', 'assessment_id', 'item_fingerprint', 'label', 'result', 'evidence', 'evidence_hash']);
            if ($entry['version'] !== 1 || !is_string($entry['id']) || !preg_match('/\ASC-[0-9a-f]{32}\z/', $entry['id'])
                || isset($ids[$entry['id']]) || !self::timestamp($entry['recorded_at'])
                || !is_string($entry['assessment_id']) || !isset($assessments[$entry['assessment_id']])
                || !self::text($entry['label']) || !in_array($entry['result'], ['pass', 'fail', 'blocked', 'unrun', 'incomplete'], true)
                || !is_array($entry['evidence'])) {
                throw new WorkflowException('Invalid self-check history entry.');
            }
            self::hashValue($entry['item_fingerprint']);
            self::hashValue($entry['evidence_hash']);
            if (!hash_equals($assessments[$entry['assessment_id']], $entry['item_fingerprint'])
                || !hash_equals($entry['evidence_hash'], self::evidenceHash($entry['evidence']))) {
                throw new WorkflowException('Self-check evidence hash mismatch.');
            }
            $evidence = $entry['evidence'];
            if (($evidence['form'] ?? null) === 'simple') {
                self::keys($evidence, ['version', 'form', 'text', 'path', 'sha256']);
                if ($evidence['version'] !== 1 || !self::text($evidence['text']) || $entry['result'] !== 'pass') {
                    throw new WorkflowException('Invalid simple self-check evidence.');
                }
                self::path($evidence['path']);
                self::hashValue($evidence['sha256']);
            } else {
                // Validate against the historical evidence's own mappings, not
                // later item requirements, which may have changed.
                $normalized = self::structuredEvidence($item, $evidence, false);
                if ($normalized['evidence'] !== $evidence || ($entry['result'] !== 'incomplete' && $entry['result'] !== $evidence['result'])) {
                    throw new WorkflowException('Invalid structured self-check history.');
                }
            }
            $ids[$entry['id']] = $entry;
        }
        if (array_key_exists('routine_current_self_check', $item->extra)) {
            $current = $item->extra['routine_current_self_check'];
            if (!is_string($current) || !isset($ids[$current]) || $ids[$current]['result'] !== 'pass'
                || end($history)['id'] !== $current
                || end($item->extra['routine_assessments'])['id'] !== $ids[$current]['assessment_id']) {
                throw new WorkflowException('Invalid current self-check reference.');
            }
        }
    }

    private static function keys(mixed $value, array $expected): void
    {
        if (!is_array($value)) {
            throw new WorkflowException('Expected an evidence object.');
        }
        $actual = array_keys($value);
        sort($actual); sort($expected);
        if ($actual !== $expected) {
            throw new WorkflowException('Missing or unknown evidence fields.');
        }
    }

    private static function text(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && preg_match('//u', $value) === 1;
    }

    public static function path(mixed $path): void
    {
        if (!self::text($path) || str_contains($path, '\\') || str_starts_with($path, '/')
            || in_array('', explode('/', $path), true) || in_array('.', explode('/', $path), true)
            || in_array('..', explode('/', $path), true) || str_contains($path, "\0")) {
            throw new WorkflowException('Snapshot paths must be literal project-relative paths.');
        }
    }

    public static function hashValue(mixed $hash): void
    {
        if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
            throw new WorkflowException('Expected a lowercase SHA-256 hash.');
        }
    }

    private static function timestamp(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value;
    }

    private static function checkedTimestamp(mixed $value): bool
    {
        if (self::timestamp($value)) {
            return true;
        }
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\z/', $value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        return $date !== false && $date->format('Y-m-d\TH:i:sP') === $value;
    }
}
