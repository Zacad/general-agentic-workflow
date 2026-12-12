<?php

declare(strict_types=1);

namespace Workflow\Tests\Store;

use PHPUnit\Framework\Attributes\DataProvider;
use Workflow\Domain\Approval;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Domain\ItemLifecycle;
use Workflow\Domain\Kind;
use Workflow\Domain\Phase;
use Workflow\Domain\RoutineAssessment;
use Workflow\Domain\Run;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Tests\WorkflowTestCase;
use Workflow\Validate\ItemValidator;

final class LifecycleWriteTest extends WorkflowTestCase
{
    private const AT = '2026-10-21T00:00:00+00:00';
    private ItemStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new ItemStore($this->root);
        foreach (['E-001', 'E-002'] as $id) {
            $this->store->create(Item::fromArray(['id' => $id, 'kind' => 'epic'], ''));
        }
        $this->store->create($this->make('T-001'));
        $this->store->create($this->make('T-002'));
        file_put_contents($this->root.'/target.php', 'Frozen target');
    }

    private function make(string $id): Item
    {
        $item = Item::fromArray([
            'id' => $id, 'kind' => 'task', 'parent' => 'E-001', 'status' => 'todo', 'title' => 'Original',
            'owns' => ['target.php'], 'artifacts' => ['target.php'], 'acceptance' => ['criterion'],
        ], "## Plan\n\nOriginal Plan\n\n## Design\n\nOriginal Design\n\n## Decisions\n\nOriginal Decisions\n\n## Progress\n");
        $item->approval = new Approval(self::AT, 'user', $item->scopeHash());

        return $item;
    }

    private function receipt(string $role = 'verifier', string $status = 'done'): array
    {
        return ['at' => self::AT, 'role' => $role, 'status' => $status, 'finding' => 'Checked.'];
    }

    private function record(string $role = 'verifier', string $status = 'done', array $artifacts = []): void
    {
        $this->store->recordReceipt('T-001', $this->receipt($role, $status), $artifacts, '- '.self::AT.' · '.$role.' · '.$status);
    }

    /** Intentional raw legacy fixture, not a supported write route. */
    private function raw(Item $item, ?string $directoryId = null): void
    {
        $path = $this->store->itemPath($directoryId ?? $item->id);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, FrontMatter::render($item->toArray(), $item->body));
    }

    private function tree(): array
    {
        $tree = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->store->itemsDir(), \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            $tree[substr($path, strlen($this->store->itemsDir()))] = $file->isDir() ? null : file_get_contents($path);
        }
        ksort($tree);

        return $tree;
    }

    public static function completionAttempts(): iterable
    {
        foreach (['create', 'save-new', 'save', 'mutate'] as $route) {
            foreach (['absent', 'timestamp', 'verifier-shaped metadata'] as $proof) {
                yield $route.' '.$proof => [$route, $proof];
            }
        }
    }

    #[DataProvider('completionAttempts')]
    public function testOrdinaryWritesCannotMintProofOrCompleteWithoutIt(string $route, string $proof): void
    {
        $id = in_array($route, ['create', 'save-new'], true) ? 'T-099' : 'T-001';
        $change = function (Item $item) use ($proof): void {
            $item->status = Status::Done;
            $item->priority = 9;
            if ($proof !== 'absent') {
                $item->verifiedAt = self::AT;
            }
            if ($proof === 'verifier-shaped metadata') {
                $item->lastResult = $this->receipt();
            }
        };
        $before = $this->tree();
        try {
            if ($route === 'mutate') {
                $this->store->mutate($id, $change);
            } else {
                $candidate = $this->make($id);
                $change($candidate);
                $this->store->{$route === 'save-new' ? 'save' : $route}($candidate);
            }
            self::fail('Completion bypassed current verification.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('Use workflow close to enter done', $exception->getMessage());
        }
        self::assertSame($before, $this->tree());
    }

    public static function targetWrites(): iterable
    {
        foreach (['save', 'mutate'] as $route) {
            foreach (['parent', 'title', 'outcome', 'scopeIn', 'scopeOut', 'acceptance', 'dependsOn', 'owns', 'artifacts',
                'Plan', 'Design', 'Decisions', 'duplicate'] as $field) {
                yield $route.' '.$field => [$route, $field];
            }
        }
    }

    private function change(Item $item, string $field): void
    {
        if (in_array($field, ['Plan', 'Design', 'Decisions'], true)) {
            $item->body = str_replace('Original '.$field, 'Changed '.$field, $item->body);
        } elseif ($field === 'duplicate') {
            $item->body .= "\n## Design\n\nChanged duplicate\n";
        } else {
            $item->{$field} = match ($field) {
                'parent' => 'E-002',
                'title', 'outcome' => 'Changed',
                'dependsOn' => ['T-002'],
                default => ['changed'],
            };
        }
    }

    #[DataProvider('targetWrites')]
    public function testTargetEditsClearProofButNotApprovalRecords(string $route, string $field): void
    {
        $this->record();
        $before = $this->store->load('T-001');
        if ($route === 'save') {
            $candidate = clone $before;
            $this->change($candidate, $field);
            $this->store->save($candidate);
        } else {
            $this->store->mutate('T-001', fn (Item $item) => $this->change($item, $field));
        }
        $after = $this->store->load('T-001');
        self::assertNull($after->verifiedAt);
        self::assertEquals($before->approval, $after->approval);
        if (in_array($field, ['owns', 'artifacts', 'Plan', 'Design', 'Decisions', 'duplicate'], true)) {
            self::assertTrue($after->isApproved());
        }
        $bytes = $this->tree();
        try {
            $this->store->mutate('T-001', static function (Item $item): void {
                $item->status = Status::Done;
                $item->verifiedAt = self::AT; // Re-supplying the old timestamp cannot restore proof.
            });
            self::fail('Stale proof allowed completion.');
        } catch (WorkflowException) {
            self::assertSame($bytes, $this->tree());
        }
    }

    #[DataProvider('targetWrites')]
    public function testDoneTargetEditsPreserveEveryByteAndCreateNoSuccessor(string $route, string $field): void
    {
        $this->record();
        self::assertTrue($this->store->close('T-001', Status::Done, '', self::AT));
        $before = $this->tree();
        try {
            if ($route === 'save') {
                $candidate = $this->store->load('T-001');
                $this->change($candidate, $field);
                $this->store->save($candidate);
            } else {
                $this->store->mutate('T-001', fn (Item $item) => $this->change($item, $field));
            }
            self::fail('Done history was changed.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('create a new follow-up item', $exception->getMessage());
        }
        self::assertSame($before, $this->tree());
        self::assertSame(['E-001', 'E-002', 'T-001', 'T-002'], $this->store->ids());
    }

    public function testExplicitReceiptsInvalidateOrEstablishResultingTargetAtSameSecond(): void
    {
        foreach (['worker', 'explorer', 'orchestrator', 'verifier'] as $role) {
            foreach (['done', 'blocked', 'failed', 'needs-decision'] as $status) {
                if ($role === 'verifier' && $status === 'done') {
                    continue;
                }
                $this->record();
                self::assertSame(self::AT, $this->store->load('T-001')->verifiedAt);
                $this->record($role, $status);
                self::assertNull($this->store->load('T-001')->verifiedAt, $role.' '.$status);
            }
        }
        $this->record(artifacts: ['verification.md']);
        $verified = $this->store->load('T-001');
        self::assertSame(self::AT, $verified->verifiedAt);
        self::assertContains('verification.md', $verified->artifacts);
        self::assertTrue($verified->isApproved());
        $this->store->mutate('T-001', static function (Item $item): void {
            $item->phase = Phase::Verify;
            $item->status = Status::InProgress;
        });
        self::assertTrue($this->store->close('T-001', Status::Done, 'Checked', self::AT));
        self::assertTrue(ItemLifecycle::hasCurrentVerification($this->store->load('T-001')));
    }

    public function testDoneRejectsNewReceiptsButAllowsSuccessfulReverificationOfSameTarget(): void
    {
        $this->record();
        $this->store->close('T-001', Status::Done, '', self::AT);
        foreach ([['worker', 'done'], ['explorer', 'done'], ['verifier', 'failed'], ['verifier', 'blocked'], ['verifier', 'needs-decision']] as [$role, $status]) {
            $before = $this->tree();
            try {
                $this->record($role, $status);
                self::fail('Receipt rewrote completed work.');
            } catch (WorkflowException $exception) {
                self::assertStringContainsString('create a new follow-up item', $exception->getMessage());
            }
            self::assertSame($before, $this->tree());
        }
        $before = $this->tree();
        try {
            $this->record(artifacts: ['new-target.php']);
            self::fail('Successful verifier changed the historical target.');
        } catch (WorkflowException) {
            self::assertSame($before, $this->tree());
        }
        $this->record();
        self::assertSame(Status::Done, $this->store->load('T-001')->status);
        self::assertSame(self::AT, $this->store->load('T-001')->verifiedAt);
    }

    public function testInvalidMaterialDoneEditsStillExplainFollowUpInsteadOfReopening(): void
    {
        $this->record();
        $this->store->close('T-001', Status::Done, '', self::AT);
        foreach (['kind' => Kind::Epic, 'parent' => 'E-999'] as $field => $value) {
            $candidate = $this->store->load('T-001');
            $candidate->{$field} = $value;
            $before = $this->tree();
            try {
                $this->store->save($candidate);
                self::fail('Material done edit was accepted.');
            } catch (WorkflowException $exception) {
                self::assertStringContainsString('create a new follow-up item', $exception->getMessage());
            }
            self::assertSame($before, $this->tree());
        }
    }

    public function testDesignApprovalWritesKeepProofAndNeverStaleScopeApproval(): void
    {
        $this->record();
        $this->store->mutate('T-001', static function (Item $item): void {
            $item->designApproval = Approval::forDesign(self::AT, 'user', $item->designHash());
        });

        $after = $this->store->load('T-001');
        self::assertSame(self::AT, $after->verifiedAt, 'Approval-metadata writes keep current proof.');
        self::assertTrue($after->isDesignApproved());
        self::assertTrue($after->isApproved());

        // A Design change clears proof, stales the design approval and leaves
        // the scope approval alone: three independent freshness contracts.
        $this->store->mutate('T-001', static fn (Item $item) => $item->body = str_replace(
            'Original Design',
            'Changed Design',
            $item->body,
        ));
        $changed = $this->store->load('T-001');
        self::assertNull($changed->verifiedAt);
        self::assertTrue($changed->hasStaleDesignApproval());
        self::assertTrue($changed->isApproved());
    }

    public function testExplicitVerificationDoesNotAddApprovalPlanDesignOrPhaseGates(): void
    {
        $candidate = $this->make('T-003');
        $candidate->approval = null;
        $candidate->body = '';
        $candidate->phase = Phase::Plan;
        $candidate->status = Status::Draft;
        $this->store->create($candidate);
        $this->store->recordReceipt('T-003', $this->receipt(), [], '- Checked without adding process gates.');
        self::assertTrue($this->store->close('T-003', Status::Done, '', self::AT));
        $item = $this->store->load('T-003');
        self::assertNull($item->approval);
        self::assertSame(Phase::Plan, $item->phase);
        self::assertSame('', $item->section('Plan'));
        self::assertSame('', $item->section('Design'));
    }

    public function testForcedClosureRecordsExceptionAndDoesNotFabricateVerification(): void
    {
        $this->record('worker', 'done');
        self::assertFalse($this->store->close('T-001', Status::Done, 'Deliberate exception', self::AT, true));
        $item = $this->store->load('T-001');
        self::assertNull($item->verifiedAt);
        self::assertSame('worker', $item->lastResult['role']);
        self::assertStringContainsString('Verification exception: explicit --force', $item->section('Progress'));
        self::assertStringContainsString('Deliberate exception', $item->section('Progress'));
        $before = $this->tree();
        try {
            $this->store->close('T-001', Status::Cancelled, '', self::AT, true);
            self::fail('Force changed done history.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('create a new follow-up item', $exception->getMessage());
        }
        self::assertSame($before, $this->tree());
    }

    public function testForceCannotBypassStructure(): void
    {
        $invalid = $this->store->load('T-001');
        $invalid->parent = 'T-002';
        $this->raw($invalid);
        $before = $this->tree();
        try {
            $this->store->close('T-001', Status::Done, '', self::AT, true);
            self::fail('Force bypassed structural safety.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('task parent must be a epic', $exception->getMessage());
        }
        self::assertSame($before, $this->tree());
    }

    public function testSuppliedOpenVerificationTimestampsAreNotAccepted(): void
    {
        $new = $this->make('T-003');
        $new->verifiedAt = self::AT;
        $new->lastResult = $this->receipt();
        $this->store->create($new);
        self::assertNull($this->store->load('T-003')->verifiedAt);
        $new->verifiedAt = self::AT;
        $this->store->save($new);
        self::assertNull($this->store->load('T-003')->verifiedAt);
    }

    public function testGenericWriteDoesNotPreserveCoercedRawTimestampAsProof(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        foreach ([[20261211, '20261211'], [true, '1']] as [$timestamp, $at]) {
            $data = $item->toArray();
            $data['verified_at'] = $timestamp;
            $data['last_result'] = ['role' => 'verifier', 'status' => 'done', 'at' => $at];
            file_put_contents($path, FrontMatter::render($data, $item->body));
            self::assertTrue(ItemLifecycle::hasCurrentVerification($this->store->load('T-001')));
            $this->store->mutate('T-001', static function (Item $candidate): void { $candidate->priority = 7; });
            self::assertNull($this->store->load('T-001')->verifiedAt);
        }
    }

    public function testLegacyDiagnosticsAndNonmaterialDoneCorrectionsStayHonest(): void
    {
        $legacy = $this->store->load('T-001');
        $legacy->verifiedAt = self::AT;
        $legacy->lastResult = $this->receipt('verifier', 'failed');
        $this->raw($legacy);
        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringContainsString('verification is stale or lacks a matching successful verifier receipt', $warnings);
        self::assertFalse($this->store->close('T-001', Status::Done, '', self::AT));
        $closed = FrontMatter::parse(file_get_contents($this->store->itemPath('T-001')));
        self::assertSame(self::AT, $closed['data']['verified_at']);
        self::assertSame('failed', $closed['data']['last_result']['status']);
        $legacy->status = Status::Done;
        $legacy->verifiedAt = null;
        $this->raw($legacy);
        $this->store->mutate('T-001', function (Item $item): void {
            $item->priority = 1;
            $this->store->appendProgress($item, '- Historical note only.');
        });
        self::assertNull($this->store->load('T-001')->verifiedAt);
        self::assertStringContainsString('done without a verifier receipt', implode("\n", (new ItemValidator($this->store))->validate()->warnings));
    }

    public function testSamePathExternalChangesRemainConventionBasedAndUnrelatedLegacyRecordsRemainUntouched(): void
    {
        $legacy = $this->make('T-091');
        $legacy->kind = Kind::Epic;
        $this->raw($legacy, 'T-090');
        $legacyBytes = file_get_contents($this->store->itemPath('T-090'));
        $this->record();
        file_put_contents($this->root.'/target.php', 'External replacement at the same path');
        $this->store->mutate('T-001', function (Item $item): void {
            $item->priority = 7;
            $this->store->appendProgress($item, '- No target-field change.');
        });
        self::assertSame(self::AT, $this->store->load('T-001')->verifiedAt, 'No artifact-content scanner is promised.');
        self::assertSame($legacyBytes, file_get_contents($this->store->itemPath('T-090')));
    }

    public function testRoutineFingerprintMatchesApprovedVectorAndTracksDuplicateSections(): void
    {
        $item = Item::fromArray([
            'id' => 'T-101', 'kind' => 'task', 'parent' => null, 'title' => 'Check sample',
            'outcome' => 'sample.txt is empty', 'acceptance' => ['[user] sample.txt is empty'],
            'owns' => ['sample.txt'],
        ], "## Plan\n\n## Design\nfirst\n## Design\nsecond\n");
        self::assertSame('b4bfa299a9a23efdf3e0b6d61ff53bcb03be215b79ec68879fef3957d891828d', RoutineAssessment::fingerprint($item));
        $item->body = str_replace("\n", "\r\n", $item->body);
        self::assertSame('b4bfa299a9a23efdf3e0b6d61ff53bcb03be215b79ec68879fef3957d891828d', RoutineAssessment::fingerprint($item));
        $item->body .= "\r\n## Design\r\nthird\r\n";
        self::assertNotSame('b4bfa299a9a23efdf3e0b6d61ff53bcb03be215b79ec68879fef3957d891828d', RoutineAssessment::fingerprint($item));
    }

    public function testRoutineCreationReassessmentAndProtectedMetadata(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $this->store->createRoutine($item);
        $created = $this->store->load('T-003');
        self::assertSame(Status::Todo, $created->status);
        self::assertSame('current', RoutineAssessment::evaluate($created)['status']);
        self::assertNull($created->verifiedAt);
        self::assertNull($created->lastResult);
        self::assertNull($created->approval);

        foreach (RoutineAssessment::FIELDS as $field) {
            $before = file_get_contents($this->store->itemPath('T-003'));
            try {
                $this->store->mutate('T-003', static function (Item $candidate) use ($field): void {
                    $candidate->extra[$field] = ['forged'];
                });
                self::fail('Generic mutation changed protected routine metadata.');
            } catch (WorkflowException) {
                self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
            }
        }

        $this->store->mutate('T-003', static fn (Item $candidate) => $candidate->body .= "\n## Plan\nA changed plan\n");
        self::assertSame('stale', RoutineAssessment::evaluate($this->store->load('T-003'))['status']);
        $first = $created->extra['routine_assessments'][0];
        $second = $this->store->reassessRoutine('T-003');
        $after = $this->store->load('T-003');
        self::assertSame('current', RoutineAssessment::evaluate($after)['status']);
        self::assertSame([$first, $second], $after->extra['routine_assessments']);
        self::assertNotSame($first['id'], $second['id']);
        self::assertNull($after->verifiedAt);
    }

    public function testRoutineReassessmentRejectsMalformedRawApprovalWithoutErasingIt(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $this->store->createRoutine($item);
        $path = $this->store->itemPath('T-003');
        $parsed = FrontMatter::parse(file_get_contents($path));
        $parsed['data']['approval'] = 'ambiguous';
        file_put_contents($path, FrontMatter::render($parsed['data'], $parsed['body']));
        $before = file_get_contents($path);
        self::assertSame('malformed', RoutineAssessment::evaluate(Item::fromArray($parsed['data'], $parsed['body']), $parsed['data'])['status']);
        self::assertStringContainsString('malformed routine assessment', implode("\n", (new ItemValidator($this->store))->validate()->errors));
        foreach (['reassess', 'mutate'] as $operation) {
            try {
                if ($operation === 'reassess') {
                    $this->store->reassessRoutine('T-003');
                } else {
                    $this->store->mutate('T-003', static fn (Item $candidate) => $candidate->priority = 1);
                }
                self::fail('Malformed approval was erased.');
            } catch (WorkflowException) {
                self::assertSame($before, file_get_contents($path));
            }
        }
    }

    public function testRoutineReassessmentDoesNotWaiveStaleApprovalOrRunProvenance(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $this->store->createRoutine($item);
        $this->store->mutate('T-003', static function (Item $candidate): void {
            $candidate->approval = new Approval(self::AT, 'user', $candidate->scopeHash());
            $candidate->title = 'Changed after approval';
        });
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->reassessRoutine('T-003');
            self::fail('Stale approval was waived.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
        $item = $this->store->load('T-003');
        $item->approval = new Approval(self::AT, 'automated', $item->scopeHash(), null, 'scope_hash', ['kind' => 'automated', 'run_id' => 'R-'.str_repeat('a', 32)]);
        $this->raw($item);
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->reassessRoutine('T-003');
            self::fail('Direct run provenance was waived.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
    }

    public function testUntrustedRoutineMetadataCannotBeCreatedAndUnknownEvidenceIsNotAccepted(): void
    {
        $candidate = $this->make('T-003');
        $candidate->extra['routine_origin'] = ['version' => 1];
        foreach (['create', 'save'] as $method) {
            try {
                $this->store->{$method}($candidate);
                self::fail('Generic write accepted routine origin.');
            } catch (WorkflowException) {
                self::assertFalse($this->store->exists('T-003'));
            }
        }
        unset($candidate->extra['routine_origin']);
        $candidate->approval = null;
        $candidate->status = Status::Draft;
        $this->store->createRoutine($candidate);
        $candidate = $this->store->load('T-003');
        $candidate->extra['routine_self_checks'] = [['version' => 99]];
        $this->raw($candidate);
        $before = file_get_contents($this->store->itemPath('T-003'));
        self::assertSame('malformed', RoutineAssessment::evaluate($candidate)['status']);
        try {
            $this->store->reassessRoutine('T-003');
            self::fail('Unknown self-check history was accepted.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
    }

    private function createRoutineTarget(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $item->outcome = 'Target is frozen';
        $this->store->createRoutine($item);
    }

    private function structuredCheck(string $result = 'pass'): array
    {
        return [
            'version' => 1, 'checker' => 'worker', 'checked_at' => '2026-12-05T07:01:00Z',
            'environment' => 'test', 'result' => $result,
            'checks' => [['id' => 'one', 'required' => true, 'method' => 'read target',
                'result' => $result, 'observed' => 'Observed target', 'covers' => ['outcome', 'acceptance:1']]],
            'snapshots' => [['type' => 'file', 'path' => 'target.php', 'sha256' => hash('sha256', 'Frozen target')]],
            'exclusions' => [], 'non_file_state' => 'none', 'limits' => [],
        ];
    }

    public function testSelfCheckClosesAtomicallyWithoutClaimingVerifierProof(): void
    {
        $this->createRoutineTarget();
        $result = $this->store->closeWithSelfCheck('T-003', 'worker checked actual output and time', hash('sha256', 'Frozen target'));
        self::assertSame('done', $result['status']);
        self::assertSame('self-check', $result['completion_basis']);
        self::assertTrue($result['self_checked']);
        self::assertFalse($result['verified']);
        $item = $this->store->load('T-003');
        self::assertNull($item->verifiedAt);
        self::assertNull($item->lastResult);
        self::assertSame('current', RoutineAssessment::evaluate($item)['status']);
        self::assertSame($result['attempt_id'], $item->extra['routine_current_self_check']);
        self::assertStringContainsString('not independent verification or user acceptance', $item->section('Progress'));
        $validation = (new ItemValidator($this->store))->validate();
        self::assertStringContainsString('self-attested self-check, not independent verification', implode("\n", $validation->warnings));
        self::assertStringNotContainsString('T-003: done without approval', implode("\n", $validation->errors));
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->recordReceipt('T-003', $this->receipt(), [], '- New verifier receipt');
            self::fail('Historical self-check was rewritten.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
    }

    public function testSelfCheckNonpassesAreHistoricalAndFreshPassCanClose(): void
    {
        $this->createRoutineTarget();
        $ids = [];
        foreach (['fail', 'blocked', 'unrun'] as $status) {
            $result = $this->store->closeWithSelfCheck('T-003', 'structured evidence', structured: $this->structuredCheck($status));
            self::assertSame('todo', $result['status']);
            self::assertSame($status, $result['result']);
            self::assertFalse($result['self_checked']);
            $ids[] = $result['attempt_id'];
        }
        self::assertCount(3, array_unique($ids));
        $incomplete = $this->structuredCheck();
        $incomplete['checks'][0]['covers'] = ['outcome'];
        self::assertSame('incomplete', $this->store->closeWithSelfCheck('T-003', 'incomplete', structured: $incomplete)['result']);
        $item = $this->store->load('T-003');
        self::assertCount(4, $item->extra['routine_self_checks']);
        self::assertArrayNotHasKey('routine_current_self_check', $item->extra);
        self::assertSame('current', RoutineAssessment::evaluate($item)['status']);
        $result = $this->store->closeWithSelfCheck('T-003', 'fresh structured evidence', structured: $this->structuredCheck());
        self::assertSame('done', $result['status']);
        self::assertSame('current', RoutineAssessment::evaluate($this->store->load('T-003'))['status']);
    }

    public function testMalformedAndChangedStateEvidenceDoNotBecomePasses(): void
    {
        $this->createRoutineTarget();
        $malformed = $this->structuredCheck();
        unset($malformed['checker']);
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->closeWithSelfCheck('T-003', 'bad', structured: $malformed);
            self::fail('Malformed evidence was accepted.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
        $unrun = $this->structuredCheck('unrun');
        $unrun['checks'] = [];
        $unrun['snapshots'] = [];
        self::assertSame('unrun', $this->store->closeWithSelfCheck('T-003', 'not run', structured: $unrun)['result']);
        $state = $this->structuredCheck();
        $state['non_file_state'] = [['name' => 'config', 'method' => 'observed', 'value' => 'before', 'current' => 'after']];
        self::assertSame('incomplete', $this->store->closeWithSelfCheck('T-003', 'changed state', structured: $state)['result']);
        self::assertSame(Status::Todo, $this->store->load('T-003')->status);
    }

    public function testFailedSelfCheckInvalidatesPriorVerifierProof(): void
    {
        $this->createRoutineTarget();
        $this->store->recordReceipt('T-003', $this->receipt(), [], '- Independent verifier receipt.');
        self::assertTrue(ItemLifecycle::hasCurrentVerification($this->store->load('T-003')));
        $result = $this->store->closeWithSelfCheck('T-003', 'failed check', structured: $this->structuredCheck('fail'));
        self::assertFalse($result['verified']);
        self::assertNull($this->store->load('T-003')->verifiedAt);
        self::assertFalse($this->store->close('T-003', Status::Done, '', self::AT));
        self::assertNull($this->store->load('T-003')->verifiedAt);
    }

    public function testSelfCheckPreservesTypedRawHistoryAndNarrative(): void
    {
        $this->createRoutineTarget();
        $this->store->recordReceipt('T-003', $this->receipt(), [], '- Existing verifier receipt.');
        $path = $this->store->itemPath('T-003');
        $parsed = FrontMatter::parse(file_get_contents($path));
        $data = $parsed['data'];
        $data['last_approved_scope'] = ['legacy' => ['number' => 42, 'text' => '  keep  ']];
        $data['extension'] = ['sequence' => [null, 1, '1'], 'note' => '  retained  '];
        foreach (['legacy', 'v2'] as $format) {
            $raw = $format === 'v2'
                ? FrontMatter::renderV2($data, $parsed['body'])
                : FrontMatter::render($data, $parsed['body']);
            file_put_contents($path, $raw);
            $originalTyped = ItemStore::typedMetadata($raw, false);
            $result = $this->store->closeWithSelfCheck('T-003', 'failed check', structured: $this->structuredCheck('fail'));
            self::assertSame('fail', $result['result']);
            self::assertFalse($result['verified']);
            $after = FrontMatter::parse(file_get_contents($path));
            self::assertSame($data['last_approved_scope'], $after['data']['last_approved_scope']);
            self::assertSame($data['extension'], $after['data']['extension']);
            self::assertSame($data['last_result'], $after['data']['last_result']);
            self::assertNull($after['data']['verified_at']);
            self::assertStringContainsString('Historical, no longer current verification: "'.self::AT.'"', $after['body']);
            self::assertStringContainsString('- Existing verifier receipt.', $after['body']);
            self::assertSame('todo', $after['data']['status']);
            $failedTyped = ItemStore::typedMetadata(file_get_contents($path), false);
            $untouched = static function (\stdClass $metadata): string {
                $copy = clone $metadata;
                unset($copy->status, $copy->updated, $copy->verified_at, $copy->routine_self_checks, $copy->routine_current_self_check);
                return json_encode($copy, JSON_THROW_ON_ERROR);
            };
            self::assertSame($untouched($originalTyped), $untouched($failedTyped));
            $passed = $this->store->closeWithSelfCheck('T-003', 'fresh check', structured: $this->structuredCheck());
            self::assertSame('done', $passed['status']);
            self::assertTrue($passed['self_checked']);
            self::assertFalse($passed['verified']);
            $closed = FrontMatter::parse(file_get_contents($path));
            self::assertNull($closed['data']['verified_at']);
            self::assertSame($data['last_result'], $closed['data']['last_result']);
            self::assertSame($data['last_approved_scope'], $closed['data']['last_approved_scope']);
            self::assertSame($data['extension'], $closed['data']['extension']);
            self::assertCount(2, $closed['data']['routine_self_checks']);
            self::assertSame($untouched($originalTyped), $untouched(ItemStore::typedMetadata(file_get_contents($path), false)));
        }
    }

    public function testSelfCheckRefusesNonStringHistoricalTimestampWithoutReplacement(): void
    {
        $this->createRoutineTarget();
        $path = $this->store->itemPath('T-003');
        $parsed = FrontMatter::parse(file_get_contents($path));
        $parsed['data']['verified_at'] = 20261211;
        $raw = FrontMatter::render($parsed['data'], $parsed['body']);
        file_put_contents($path, $raw);
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'board unchanged');
        try {
            $this->store->closeWithSelfCheck('T-003', 'failed check', structured: $this->structuredCheck('fail'));
            self::fail('Non-string timestamp was erased.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('non-string prior verification', $exception->getMessage());
        }
        self::assertSame($raw, file_get_contents($path));
        self::assertSame('board unchanged', file_get_contents($board));
    }

    public function testSelfCheckRefusesStaleAssessmentAndStaleRealApproval(): void
    {
        $this->createRoutineTarget();
        $this->store->mutate('T-003', static function (Item $candidate): void {
            $candidate->approval = new Approval(self::AT, 'user', $candidate->scopeHash());
            $candidate->title = 'Changed scope';
        });
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->closeWithSelfCheck('T-003', 'check', hash('sha256', 'Frozen target'));
            self::fail('Stale assessment and approval were bypassed.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
    }

    public function testSelfCheckRejectsStaleBytesReviewAndDirectRunProvenance(): void
    {
        $this->createRoutineTarget();
        $bytes = file_get_contents($this->store->itemPath('T-003'));
        file_put_contents($this->root.'/target.php', 'Changed');
        try {
            $this->store->closeWithSelfCheck('T-003', 'previous check', hash('sha256', 'Frozen target'));
            self::fail('Stale checked bytes closed.');
        } catch (WorkflowException) {
            self::assertSame($bytes, file_get_contents($this->store->itemPath('T-003')));
        }
        $this->store->mutate('T-003', static fn (Item $candidate) => $candidate->status = Status::Review);
        try {
            $this->store->closeWithSelfCheck('T-003', 'check', hash('sha256', 'Changed'));
            self::fail('Review gate was bypassed.');
        } catch (WorkflowException) {
            self::assertSame(Status::Review, $this->store->load('T-003')->status);
        }
        $item = $this->store->load('T-003');
        $item->status = Status::Todo;
        $item->approval = new Approval(self::AT, 'automated', $item->scopeHash(), null, 'scope_hash', ['kind' => 'automated', 'run_id' => 'R-'.str_repeat('a', 32)]);
        $this->raw($item);
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->closeWithSelfCheck('T-003', 'check', hash('sha256', 'Changed'));
            self::fail('Direct run gate was bypassed.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
    }

    public function testStructuredDirectorySnapshotChecksMembershipAndRejectsSymlinks(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $item->owns = ['dir'];
        $item->artifacts = [];
        $this->store->createRoutine($item);
        mkdir($this->root.'/dir');
        mkdir($this->root.'/dir/empty');
        file_put_contents($this->root.'/dir/a', 'a');
        $evidence = $this->structuredCheck();
        $evidence['snapshots'] = [['type' => 'directory', 'path' => 'dir', 'members' => [
            ['path' => 'a', 'type' => 'file', 'sha256' => hash('sha256', 'a')],
            ['path' => 'empty', 'type' => 'directory'],
        ]]];
        file_put_contents($this->root.'/dir/new', 'new');
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->closeWithSelfCheck('T-003', 'directory', structured: $evidence);
            self::fail('Changed directory closed.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
        unlink($this->root.'/dir/new');
        symlink($this->root.'/target.php', $this->root.'/dir/link');
        try {
            $this->store->closeWithSelfCheck('T-003', 'directory', structured: $evidence);
            self::fail('Symlink was followed.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
        unlink($this->root.'/dir/link');
        self::assertSame('done', $this->store->closeWithSelfCheck('T-003', 'directory', structured: $evidence)['status']);
    }

    public function testStructuredAbsentSnapshotAndHistoryTampering(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $item->owns = ['missing'];
        $item->artifacts = [];
        $this->store->createRoutine($item);
        $evidence = $this->structuredCheck();
        $evidence['snapshots'] = [['type' => 'absent', 'path' => 'missing']];
        self::assertSame('done', $this->store->closeWithSelfCheck('T-003', 'absence checked', structured: $evidence)['status']);
        $item = $this->store->load('T-003');
        $item->extra['routine_self_checks'][0]['evidence']['checker'] = 'tampered';
        self::assertSame('malformed', RoutineAssessment::evaluate($item)['status']);
    }

    public function testStructuredSnapshotCannotReadOutsideTargets(): void
    {
        $this->createRoutineTarget();
        $evidence = $this->structuredCheck();
        $evidence['snapshots'][] = ['type' => 'file', 'path' => 'outside', 'sha256' => hash('sha256', 'outside')];
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->closeWithSelfCheck('T-003', 'out of scope', structured: $evidence);
            self::fail('Out-of-target path was accepted.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('outside owned paths', $exception->getMessage());
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
    }

    public function testSelfCheckPassCannotBypassOpenDependency(): void
    {
        $item = $this->make('T-003');
        $item->status = Status::Draft;
        $item->approval = null;
        $item->dependsOn = ['T-001'];
        $this->store->createRoutine($item);
        $before = file_get_contents($this->store->itemPath('T-003'));
        try {
            $this->store->closeWithSelfCheck('T-003', 'check', hash('sha256', 'Frozen target'));
            self::fail('Open dependency was bypassed.');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('completed dependency', $exception->getMessage());
            self::assertSame($before, file_get_contents($this->store->itemPath('T-003')));
        }
        self::assertSame('unrun', $this->store->closeWithSelfCheck('T-003', 'unrun', structured: $this->structuredCheck('unrun'))['result']);
    }

    public function testClosePreparationCannotChangeTargetEvenWithForce(): void
    {
        $before = file_get_contents($this->store->itemPath('T-001'));
        try {
            $this->store->close('T-001', Status::Done, 'forced', self::AT, true, static function (Item $candidate, string $reason): string {
                $candidate->title = 'Changed at close';
                return $reason;
            });
            self::fail('Close callback changed the target.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($this->store->itemPath('T-001')));
        }
    }

    public function testExplicitClosePreservesRawHistoryAndCannotInjectTrackedHeadings(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $data = $item->toArray();
        $data['last_result'] = 'legacy receipt';
        $data['last_approved_scope'] = 'legacy snapshot';
        $data['verified_at'] = 20261211;
        $data['extension'] = ['values' => [null, 42, '42']];
        foreach (['legacy', 'v2'] as $format) {
            foreach ([Status::Done, Status::Cancelled] as $status) {
                foreach ([false, true] as $force) {
                    $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
                    file_put_contents($path, $raw);
                    self::assertFalse($this->store->close('T-001', $status, "reason\n## Design\ninjected", self::AT, $force));
                    $after = FrontMatter::parse(file_get_contents($path));
                    self::assertSame('legacy receipt', $after['data']['last_result']);
                    self::assertSame('legacy snapshot', $after['data']['last_approved_scope']);
                    self::assertSame(20261211, $after['data']['verified_at']);
                    self::assertSame($data['extension'], $after['data']['extension']);
                    self::assertSame('Original Design', Item::fromArray($after['data'], $after['body'])->section('Design'));
                    self::assertStringContainsString("    ## Design\n    injected", $after['body']);
                    if ($force && $status === Status::Done) {
                        self::assertStringContainsString('Verification exception: explicit --force', $after['body']);
                    } else {
                        self::assertStringNotContainsString('Verification exception: explicit --force', $after['body']);
                    }
                }
            }
        }
    }

    public function testExplicitClosePreservesCurrentProofAndStaleProofWithoutForceForgery(): void
    {
        $this->record();
        $path = $this->store->itemPath('T-001');
        $parsed = FrontMatter::parse(file_get_contents($path));
        $data = $parsed['data'];
        $data['last_approved_scope'] = ['unknown' => ['list' => [null, 2, '2']]];
        foreach (['legacy', 'v2'] as $format) {
            foreach ([true, false] as $current) {
                $fixture = $data;
                if (!$current) {
                    $fixture['last_result']['at'] = '2026-10-20T00:00:00+00:00';
                }
                $raw = $format === 'v2' ? FrontMatter::renderV2($fixture, $parsed['body']) : FrontMatter::render($fixture, $parsed['body']);
                file_put_contents($path, $raw);
                self::assertSame($current, $this->store->close('T-001', Status::Done, '', self::AT));
                $after = FrontMatter::parse(file_get_contents($path));
                self::assertSame($fixture['verified_at'], $after['data']['verified_at']);
                self::assertSame($fixture['last_result'], $after['data']['last_result']);
                self::assertSame($fixture['last_approved_scope'], $after['data']['last_approved_scope']);
                self::assertStringNotContainsString('Verification exception: explicit --force', $after['body']);
            }
        }
    }

    public function testExplicitClosePreservesHumanApprovalAndScopeExtensions(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        foreach (['legacy', 'v2'] as $format) {
            foreach ([false, true] as $stale) {
                $data = $item->toArray();
                if ($stale) {
                    $data['approval']['scope_hash'] = str_repeat('f', 64);
                }
                $data['approval']['confirmation'] = '  accepted  ';
                $data['approval']['legacy'] = ['values' => [42, '  original  ', ['key' => 'value']]];
                $data['scope'] = ['in' => [' alpha ', 42], 'out' => [], 'legacy' => ['keep' => 'value']];
                $data['last_approved_scope'] = ['title' => ' Old ', 'scope_in' => [' beta ', 17, ['nested' => true]],
                    'legacy' => ['keep' => 'value']];
                $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
                file_put_contents($path, $raw);
                self::assertFalse($this->store->close('T-001', Status::Done, '', self::AT));
                $after = FrontMatter::parse(file_get_contents($path))['data'];
                self::assertSame($data['approval'], $after['approval']);
                self::assertSame($data['scope'], $after['scope']);
                self::assertSame($data['last_approved_scope'], $after['last_approved_scope']);
            }
        }
    }

    public function testClosePreservesWhitespaceOnValidExistingDependency(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        foreach (['legacy', 'v2'] as $format) {
            $data = $item->toArray();
            $data['depends_on'] = [' T-002 '];
            $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
            file_put_contents($path, $raw);
            self::assertSame(Status::Todo, $this->store->load('T-002')->status);
            self::assertFalse($this->store->close('T-001', Status::Done, '', self::AT));
            self::assertSame([' T-002 '], FrontMatter::parse(file_get_contents($path))['data']['depends_on']);
        }
    }

    public function testClosePreservesOrdinaryTextContainingYamlReferenceCharacters(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $extension = "extension:\n"
            ."  plain: text with *alias and &anchor in the middle\n"
            ."  single: 'literal *alias and &anchor and !tag here'\n"
            ."  double: \"literal *alias and &anchor and !tag here\"\n"
            ."  block: |\n    literal *alias and &anchor and !tag here\n";
        foreach (['legacy', 'v2'] as $format) {
            $raw = $format === 'v2' ? FrontMatter::renderV2($item->toArray(), $item->body) : FrontMatter::render($item->toArray(), $item->body);
            if ($format === 'v2') {
                $raw = preg_replace_callback('/\n(<!-- workflow-end-v2 \d+ \d+ )(\d+)( -->\n)\z/',
                    static fn (array $m): string => $extension."\n".$m[1].((int) $m[2] + strlen($extension)).$m[3], $raw);
            } else {
                $pos = strpos($raw, "\n---\n", 4);
                self::assertNotFalse($pos);
                $raw = substr($raw, 0, $pos + 1).$extension.substr($raw, $pos + 1);
            }
            file_put_contents($path, $raw);
            $before = ItemStore::typedMetadata($raw, false);
            self::assertFalse($this->store->close('T-001', Status::Done, '', self::AT));
            $after = ItemStore::typedMetadata(file_get_contents($path), false);
            self::assertEquals($before->extension, $after->extension);
        }
    }

    public function testCloseRefusesYamlReferencesAndExplicitTagsWithoutChangingBytes(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        foreach ([
            "extension: !!str 123\n",
            "extension: &anchor [one, two]\nother: *anchor\n",
        ] as $extension) {
            $raw = FrontMatter::render($item->toArray(), $item->body);
            $pos = strpos($raw, "\n---\n", 4);
            self::assertNotFalse($pos);
            $raw = substr($raw, 0, $pos + 1).$extension.substr($raw, $pos + 1);
            file_put_contents($path, $raw);
            try {
                $this->store->close('T-001', Status::Done, '', self::AT);
                self::fail('Unsupported YAML reference or tag was accepted');
            } catch (WorkflowException $exception) {
                self::assertStringContainsString('aliases, anchors or tags', $exception->getMessage());
            }
            self::assertSame($raw, file_get_contents($path));
            self::assertSame('unchanged board', file_get_contents($board));
        }
    }

    public function testCompletionAndSelfCheckRecheckRawBytesBeforeRename(): void
    {
        $this->createRoutineTarget();
        foreach (['close' => 'T-001', 'self-check' => 'T-003'] as $route => $id) {
            $item = $this->store->load($id);
            $path = $this->store->itemPath($id);
            $raw = FrontMatter::render($item->toArray(), $item->body);
            $raced = str_replace("title: Original\n", "title: 'Raced original'\n", $raw);
            self::assertNotSame($raw, $raced);
            file_put_contents($path, $raw);
            $board = $this->root.'/.workflow/board.html';
            file_put_contents($board, 'unchanged board');
            $orphan = dirname($path).'/.item.md.unrelated.tmp';
            file_put_contents($orphan, 'unrelated');
            $script = <<<'PHP'
namespace Workflow\Store {
    function fsync($handle) {
        file_put_contents($GLOBALS['target'], $GLOBALS['changed']);
        return \fsync($handle);
    }
}
namespace {
    require $argv[1];
    $GLOBALS['target'] = $argv[3];
    $GLOBALS['changed'] = base64_decode($argv[4]);
    $store = new Workflow\Store\ItemStore($argv[2]);
    try {
        if ($argv[5] === 'close') {
            $store->close('T-001', Workflow\Domain\Status::Done, '', '2026-01-01T00:00:00Z');
        } else {
            $store->closeWithSelfCheck('T-003', 'checked', hash('sha256', 'Frozen target'));
        }
        echo 'unexpected success';
        exit(1);
    } catch (Workflow\Domain\WorkflowException $e) {
        echo $e->getMessage();
    }
}
PHP;
            $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root, $path, base64_encode($raced), $route], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
            $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
            self::assertSame(0, proc_close($proc), $err);
            self::assertStringContainsString('Item changed', $out);
            self::assertSame($raced, file_get_contents($path));
            self::assertSame('unchanged board', file_get_contents($board));
            self::assertSame('unrelated', file_get_contents($orphan));
        }
    }

    public function testSelfCheckRechecksSnapshotImmediatelyBeforeRename(): void
    {
        $this->createRoutineTarget();
        $path = $this->store->itemPath('T-003');
        $before = file_get_contents($path);
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        $orphan = dirname($path).'/.item.md.unrelated.tmp';
        file_put_contents($orphan, 'unrelated');
        $script = <<<'PHP'
namespace Workflow\Store {
    function fsync($handle) {
        file_put_contents($GLOBALS['target'], 'changed after initial check');
        return \fsync($handle);
    }
}
namespace {
    require $argv[1];
    $GLOBALS['target'] = $argv[2].'/target.php';
    try {
        (new Workflow\Store\ItemStore($argv[2]))->closeWithSelfCheck('T-003', 'synthetic', hash('sha256', 'Frozen target'));
        exit(1);
    } catch (Workflow\Domain\WorkflowException $e) {
        echo $e->getMessage();
    }
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        self::assertStringContainsString('changed', strtolower($out));
        self::assertSame($before, file_get_contents($path));
        self::assertSame('unchanged board', file_get_contents($board));
        self::assertSame('unrelated', file_get_contents($orphan));
        self::assertSame('changed after initial check', file_get_contents($this->root.'/target.php'));
    }

    public function testInvalidRenderedCandidateIsRefusedWithoutReplacementOrBoardRefresh(): void
    {
        $path = $this->store->itemPath('T-001');
        $before = file_get_contents($path);
        self::assertStringStartsWith('<!-- workflow-item-v2 -->', $before);
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        $orphan = dirname($path).'/.item.md.unrelated.tmp';
        file_put_contents($orphan, 'unrelated');
        $script = <<<'PHP'
namespace Workflow\Store {
    function strlen($value) {
        if (str_starts_with($value, 'id: T-001') && str_contains($value, 'status: done')) {
            return \strlen($value) + 1;
        }
        return \strlen($value);
    }
}
namespace {
    require $argv[1];
    $app = new Workflow\Console\Application();
    $app->setAutoExit(false);
    $out = new Symfony\Component\Console\Output\BufferedOutput();
    $code = $app->run(new Symfony\Component\Console\Input\ArrayInput([
        '--project' => $argv[2], 'command' => 'close', 'id' => 'T-001', '--json' => true,
    ]), $out);
    echo json_encode(['code' => $code, 'output' => $out->fetch()], JSON_THROW_ON_ERROR);
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertNotSame(0, $result['code'], $result['output']);
        self::assertStringContainsString('Invalid v2', $result['output']);
        self::assertStringNotContainsString('"verified": true', $result['output']);
        self::assertSame($before, file_get_contents($path));
        self::assertSame('unchanged board', file_get_contents($board));
        self::assertSame('unrelated', file_get_contents($orphan));
    }

    public function testExplicitCloseRefusesMalformedApprovalAndRawDependencyWithoutChangingBytes(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        foreach (['approval', 'dependency'] as $case) {
            $data = $item->toArray();
            if ($case === 'approval') {
                $data['approval'] = 'malformed history';
            } else {
                $data['depends_on'] = [['hidden' => 'T-099']];
            }
            $raw = FrontMatter::render($data, $item->body);
            file_put_contents($path, $raw);
            foreach ([false, true] as $force) {
                try {
                    $this->store->close('T-001', Status::Done, '', self::AT, $force);
                    self::fail('Unsafe raw metadata was accepted.');
                } catch (WorkflowException) {
                    self::assertSame($raw, file_get_contents($path));
                    self::assertSame('unchanged board', file_get_contents($board));
                }
            }
        }
    }

    public function testCollectionVerificationTimestampRefusesBeforeModelCoercion(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        foreach (['legacy', 'v2'] as $format) {
            foreach (['[]', '{}'] as $collection) {
                $raw = $format === 'v2' ? FrontMatter::renderV2($item->toArray(), $item->body) : FrontMatter::render($item->toArray(), $item->body);
                self::assertStringContainsString('verified_at: null', $raw);
                $raw = str_replace('verified_at: null', 'verified_at: '.$collection, $raw);
                if ($format === 'v2') {
                    $raw = preg_replace_callback('/(<!-- workflow-end-v2 \d+ \d+ )(\d+)( -->\n)\z/',
                        static fn (array $m): string => $m[1].((int) $m[2] - 2).$m[3], $raw);
                }
                file_put_contents($path, $raw);
                try {
                    $this->store->close('T-001', Status::Done, '', self::AT);
                    self::fail('Collection timestamp was coerced.');
                } catch (WorkflowException $exception) {
                    self::assertStringContainsString('collection-valued verification timestamp', $exception->getMessage());
                }
                $validation = (new ItemValidator($this->store))->validate();
                self::assertStringContainsString('collection-valued verification timestamp', implode("\n", $validation->errors));
                self::assertSame($raw, file_get_contents($path));
                self::assertSame('unchanged board', file_get_contents($board));
            }
        }
    }

    public function testSelfCheckAndClosePreserveCrLfNarrativeAndTypedEmptyContainers(): void
    {
        $this->createRoutineTarget();
        foreach (['close' => 'T-001', 'self-check' => 'T-003'] as $route => $id) {
            $item = $this->store->load($id);
            $path = $this->store->itemPath($id);
            $raw = FrontMatter::render($item->toArray(), $item->body);
            $delimiter = strpos($raw, "\n---\n", 4);
            self::assertNotFalse($delimiter);
            $metadata = substr($raw, 0, $delimiter)."\nextension:\n  empty_map: {}\n  empty_list: []\n";
            $body = str_replace("\n", "\r\n", substr($raw, $delimiter + 5));
            $body .= "\r\n## Unknown\r\n\r\nold trailing spaces  \r\n";
            // The added unknown section is outside tracked target sections.
            if ($route === 'self-check') {
                $body = str_replace("\r\n## Unknown\r\n\r\nold trailing spaces  \r\n", '', $body);
            }
            $raw = $metadata."---\n".$body;
            file_put_contents($path, $raw);
            if ($route === 'close') {
                self::assertFalse($this->store->close($id, Status::Done, 'reason', self::AT));
            } else {
                self::assertSame('done', $this->store->closeWithSelfCheck($id, 'checked', hash('sha256', 'Frozen target'))['status']);
            }
            $after = file_get_contents($path);
            self::assertStringContainsString('empty_map: {}', $after);
            self::assertStringContainsString('empty_list: []', $after);
            self::assertStringContainsString("## Design\r\n\r\nOriginal Design\r\n", $after);
            if ($route === 'close') {
                self::assertStringContainsString("## Unknown\r\n\r\nold trailing spaces  \r\n", $after);
            }
        }
    }

    public function testGenericWritesCannotEraseDirectRunApprovalOnRoutineItem(): void
    {
        $this->createRoutineTarget();
        $staleCopy = $this->store->load('T-003');
        $run = 'R-'.str_repeat('a', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['scope-approve', 'design-approve'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $this->store->approveScopeForRun('T-003', $run);
        $path = $this->store->itemPath('T-003');
        $before = file_get_contents($path);
        foreach (['mutate', 'save-stale', 'save-replace'] as $attempt) {
            try {
                if ($attempt === 'mutate') {
                    $this->store->mutate('T-003', static function (Item $candidate): void {
                        $candidate->approval = null;
                    });
                } elseif ($attempt === 'save-stale') {
                    $this->store->save($staleCopy);
                } else {
                    $candidate = $this->store->load('T-003');
                    $candidate->approval = new Approval(self::AT, 'unspecified', $candidate->scopeHash());
                    $this->store->save($candidate);
                }
                self::fail('Generic '.$attempt.' erased direct run provenance.');
            } catch (WorkflowException) {
                self::assertSame($before, file_get_contents($path));
                self::assertSame($run, $this->store->load('T-003')->approval->provenance['run_id']);
            }
        }
        try {
            $this->store->closeWithSelfCheck('T-003', 'self-attested', hash('sha256', 'Frozen target'));
            self::fail('Direct run approval was bypassed.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($path));
        }
        // Fixed-purpose run-authorized updates remain usable and cannot
        // erase the direct association.
        $this->store->approveScopeForRun('T-003', $run);
        $this->store->approveDesignForRun('T-003', $run, 'Authorized design');
        $this->store->approveDesignForRun('T-003', $run, 'Authorized revised design');
        $before = file_get_contents($path);
        foreach (['remove', 'replace'] as $attempt) {
            try {
                $this->store->mutate('T-003', static function (Item $candidate) use ($attempt): void {
                    $candidate->designApproval = $attempt === 'remove' ? null
                        : Approval::forDesign(self::AT, 'user', $candidate->designHash());
                });
                self::fail('Generic write changed direct run Design approval.');
            } catch (WorkflowException) {
                self::assertSame($before, file_get_contents($path));
                self::assertSame($run, $this->store->load('T-003')->designApproval->provenance['run_id']);
            }
        }
        $this->store->mutate('T-003', static fn (Item $candidate) => $candidate->priority = 1);
        self::assertSame(1, $this->store->load('T-003')->priority);
        self::assertSame($run, $this->store->load('T-003')->approval->provenance['run_id']);
        self::assertSame($run, $this->store->load('T-003')->designApproval->provenance['run_id']);
        (new RunStore($this->root))->mutate($run, static function (Run $run): Run {
            $data = $run->toArray();
            $data['status'] = 'revoked';
            $data['status_reason'] = 'fixture stop';
            return Run::fromArray($data);
        });
        $before = file_get_contents($path);
        try {
            $this->store->mutate('T-003', static function (Item $candidate): void {
                $candidate->approval = null;
            });
            self::fail('Revocation allowed erasing the direct run association.');
        } catch (WorkflowException) {
            self::assertSame($before, file_get_contents($path));
        }
    }

    public function testUnrelatedLegacyApprovalCorrectionsAreNotBlocked(): void
    {
        $run = 'R-'.str_repeat('a', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['scope-approve'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $this->store->approveScopeForRun('T-001', $run);
        $this->store->mutate('T-001', static function (Item $candidate): void {
            $candidate->approval = new Approval(self::AT, 'user', $candidate->scopeHash());
        });
        self::assertSame('user', $this->store->load('T-001')->approval->by);
        self::assertArrayNotHasKey('routine_origin', $this->store->load('T-001')->extra);
        (new RunStore($this->root))->mutate($run, static function (Run $run): Run {
            $data = $run->toArray();
            $data['status'] = 'revoked';
            $data['status_reason'] = 'fixture historical';
            return Run::fromArray($data);
        });
        $this->createRoutineTarget();
        self::assertSame('done', $this->store->closeWithSelfCheck('T-003', 'independent fixture self-check', hash('sha256', 'Frozen target'))['status']);
    }
}
