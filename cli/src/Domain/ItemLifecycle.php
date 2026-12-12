<?php

declare(strict_types=1);

namespace Workflow\Domain;

/** Before/after persistence policy, independent of phase and approval gates. */
final class ItemLifecycle
{
    /**
     * Receipt intent comes from the explicit record-receipt route, never from
     * a supplied timestamp or changed last_result metadata alone. Artifact paths
     * are tracked, not their contents: same-path external edits still require
     * the freeze/receipt convention and a new independent verification.
     *
     * @param array<string, mixed>|null $receipt
     * @return bool Whether persistence must record an explicit unverified exception.
     */
    public static function apply(?Item $before, Item $after, ?array $receipt = null, bool $forceClose = false, bool $selfCheckClose = false, bool $selfCheckAttempt = false, bool $ordinaryClose = false, ?bool $beforeProof = null, ?\DateTimeImmutable $proofClock = null): bool
    {
        $changed = $before !== null && self::targetChanged($before, $after);
        if ($ordinaryClose && $changed) {
            throw new WorkflowException('Close cannot change the tracked target.');
        }
        $newReceipt = $receipt !== null || ($before !== null && $before->lastResult !== $after->lastResult);
        $success = $receipt !== null && $receipt === $after->lastResult && self::successfulReceipt($receipt)
            && self::classifyRawVerification((object) [
                'verified_at' => $receipt['at'] ?? null,
                'last_result' => (object) $receipt,
            ], $proofClock ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) === 'current';
        if ($selfCheckClose && ($before === null || !$before->status->isOpen() || $before->status === Status::Review
            || $after->status !== Status::Done || $changed || $newReceipt || $forceClose)) {
            throw new WorkflowException('Invalid self-check close transition.');
        }

        if ($before?->status === Status::Done) {
            if ($after->status !== Status::Done || $changed || ($newReceipt && !$success)
                || (!$success && $after->verifiedAt !== $before->verifiedAt)) {
                throw new WorkflowException(sprintf(
                    '%s: completed work is historical; create a new follow-up item with "workflow new" and explicitly approve its scope instead of changing or reopening this item.',
                    $after->id,
                ));
            }
        } else {
            // Ordinary store writes may retain existing proof, but cannot mint
            // it by supplying verified_at or copying a verifier-shaped receipt.
            $after->verifiedAt = $before !== null && ($beforeProof ?? self::hasCurrentVerification($before))
                && $after->verifiedAt === $before->verifiedAt && !$changed && !$newReceipt
                ? $before->verifiedAt : null;
        }

        if ($success) {
            // Includes any artifact references added by this successful receipt.
            $after->verifiedAt = $receipt['at'];
        }
        if ($selfCheckClose) {
            // This evidence is self-attested, never verifier-role proof.
            $after->verifiedAt = null;
            return false;
        }
        if ($selfCheckAttempt) {
            // A failed, blocked, unrun or incomplete new attempt cannot
            // leave earlier verification current for an ordinary close.
            $after->verifiedAt = null;
        }

        if ($after->status === Status::Done && $before?->status !== Status::Done && !self::hasCurrentVerification($after)) {
            if ($ordinaryClose && in_array($after->kind, [Kind::Task, Kind::Subtask], true)) {
                return $forceClose;
            }
            if (!$forceClose) {
                throw new WorkflowException(sprintf(
                    '%s: no verifier receipt for the current target; record a successful receipt with "workflow result %s --role verifier --status done ..." or deliberately use "workflow close %s --force".',
                    $after->id,
                    $after->id,
                    $after->id,
                ));
            }

            return true;
        }

        return false;
    }

    public static function hasCurrentVerification(Item $item): bool
    {
        return $item->verifiedAt !== null && self::successfulReceipt($item->lastResult)
            && $item->verifiedAt === $item->lastResult['at'];
    }

    /**
     * Classify typed YAML evidence without coercing scalars or map/list shapes.
     * This is metadata consistency, not authentication or target freshness.
     * The caller supplies one clock instant captured for its whole decision.
     */
    public static function classifyRawVerification(\stdClass $data, \DateTimeImmutable $now): string
    {
        if (!property_exists($data, 'verified_at') || $data->verified_at === null) {
            return 'absent';
        }
        $at = $data->verified_at;
        $receipt = $data->last_result ?? null;
        if (!is_string($at) || !$receipt instanceof \stdClass || self::malformedRawReceipt($data)) {
            return 'malformed';
        }
        $timestamp = self::rawTimestamp($at);
        $receiptTimestamp = self::rawTimestamp($receipt->at);
        if ($timestamp === null || $receiptTimestamp === null) {
            return 'malformed';
        }
        if ($timestamp[0] > $now->getTimestamp()
            || ($timestamp[0] === $now->getTimestamp()
                && self::compareFractions($timestamp[1], $now->format('u')) > 0)) {
            return 'future';
        }
        if ($receiptTimestamp[0] > $now->getTimestamp()
            || ($receiptTimestamp[0] === $now->getTimestamp()
                && self::compareFractions($receiptTimestamp[1], $now->format('u')) > 0)) {
            return 'future';
        }
        return $at === $receipt->at && $receipt->role === 'verifier' && $receipt->status === 'done'
            ? 'current' : 'stale';
    }

    /** A missing/null receipt is absent; malformed recorded values are distinct. */
    public static function malformedRawReceipt(\stdClass $data): bool
    {
        if (!property_exists($data, 'last_result') || $data->last_result === null) {
            return false;
        }
        $receipt = $data->last_result;
        return !$receipt instanceof \stdClass
            || !is_string($receipt->at ?? null)
            || self::rawTimestamp($receipt->at) === null
            || !in_array($receipt->role ?? null, ['orchestrator', 'explorer', 'worker', 'verifier'], true)
            || !in_array($receipt->status ?? null, ['done', 'blocked', 'needs-decision', 'failed'], true);
    }

    /** @return array{int, string}|null */
    private static function rawTimestamp(string $value): ?array
    {
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d+))?(Z|[+-](\d{2}):(\d{2}))\z/D', $value, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59
            || (isset($m[9]) && ((int) $m[9] > 23 || (int) $m[10] > 59))) {
            return null;
        }
        try {
            $seconds = (new \DateTimeImmutable(substr($value, 0, 19).$m[8]))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
        return [$seconds, $m[7] ?? ''];
    }

    private static function compareFractions(string $left, string $right): int
    {
        $length = max(strlen($left), strlen($right));
        return strcmp(str_pad($left, $length, '0'), str_pad($right, $length, '0'));
    }

    /** @param array<string, mixed>|null $receipt */
    private static function successfulReceipt(?array $receipt): bool
    {
        return ($receipt['role'] ?? null) === 'verifier' && ($receipt['status'] ?? null) === 'done'
            && is_string($receipt['at'] ?? null) && trim($receipt['at']) !== '';
    }

    private static function targetChanged(Item $before, Item $after): bool
    {
        // Compare frozen values directly; scopeHash remains the existing,
        // separately normalized approval contract, not a freshness fingerprint.
        foreach (['id', 'kind', 'parent', 'title', 'outcome', 'scopeIn', 'scopeOut', 'acceptance', 'dependsOn', 'owns', 'artifacts'] as $field) {
            if ($before->{$field} !== $after->{$field}) {
                return true;
            }
        }

        $decisions = static fn (Item $item): array => array_values(array_filter($item->automatedEvents ?? [], static fn (array $event): bool => $event['action'] === 'decide'));
        return $decisions($before) !== $decisions($after) || self::sections($before) !== self::sections($after);
    }

    /** @return array<string, list<string>> */
    private static function sections(Item $item): array
    {
        // Include every occurrence: a second Design after Progress must not
        // escape history protection just because section() returns the first.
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

        return $sections;
    }
}
