<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Console\Command\ChangeCommand;
use Workflow\Domain\Approval;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Domain\ItemLifecycle;
use Workflow\Domain\Run;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Support\ChangeDetector;
use Workflow\Tests\WorkflowTestCase;

final class ScopeChangeCompatibilityTest extends WorkflowTestCase
{
    private const RUN = 'R-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function fixture(): ItemStore
    {
        $store = new ItemStore($this->root);
        $store->create(Item::fromArray(['id' => 'E-001', 'kind' => 'epic', 'title' => 'Root'], ''));
        $item = $this->item();
        $item->parent = 'E-001';
        $store->create($item);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => self::RUN, 'autonomous' => true,
            'goal' => 'Fixture goal', 'success_criteria' => ['Fixture criterion'],
            'permissions' => ['actions' => ['scope-approve'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));

        return $store;
    }

    private function command(array $args): array
    {
        $app = new Application();
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $code = $app->run(new ArrayInput(['--project' => $this->root] + $args), $output);

        return [$code, $output->fetch()];
    }

    private function change(): array
    {
        [$code, $text] = $this->command(['command' => 'change', 'id' => 'T-001']);
        self::assertSame(0, $code, $text);
        [$code, $json] = $this->command(['command' => 'change', 'id' => 'T-001', '--json' => true]);
        self::assertSame(0, $code, $json);

        return [$text, json_decode($json, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function item(): Item
    {
        return Item::fromArray([
            'id' => 'T-001', 'kind' => 'task', 'title' => 'Task',
            'outcome' => 'Deliver work', 'scope' => ['in' => ['a', 'b'], 'out' => ['x', 'y']],
            'acceptance' => ['first', 'second'], 'owns' => ['file'],
        ], '');
    }

    public function testLiteralScopeDirectionsAndReplacement(): void
    {
        $detector = new ChangeDetector();
        $original = $this->item();
        $snapshot = $original->snapshotScope();
        $cases = [
            ['scopeIn', ['a', 'b', 'c'], false, 'added 1 item(s) to scope.in'],
            ['scopeIn', ['a'], true, 'removed 1 item(s) from scope.in'],
            ['scopeOut', ['x', 'y', 'z'], false, 'added 1 item(s) to scope.out'],
            ['scopeOut', ['x'], true, 'removed 1 item(s) from scope.out'],
        ];
        foreach ($cases as [$field, $value, $material, $reason]) {
            $item = clone $original;
            $item->{$field} = $value;
            $result = $detector->detect($item, $snapshot);
            self::assertSame($material, $result['has_material'], $reason);
            self::assertContains($reason, $result[$material ? 'material' : 'non_material']);
        }

        $replacement = clone $original;
        $replacement->scopeOut = ['x', 'z'];
        $result = $detector->detect($replacement, $snapshot);
        self::assertTrue($result['has_material']);
        self::assertContains('removed 1 item(s) from scope.out', $result['material']);
        self::assertContains('added 1 item(s) to scope.out', $result['non_material']);
        $replacement->scopeIn = ['a', 'c'];
        $result = $detector->detect($replacement, $snapshot);
        self::assertContains('removed 1 item(s) from scope.in', $result['material']);
        self::assertContains('added 1 item(s) to scope.in', $result['non_material']);
    }

    public function testApprovalHashAndProofFreshnessAreSeparate(): void
    {
        $before = $this->item();
        $before->approval = new Approval('2026-01-01T00:00:00Z', 'person', $before->scopeHash(), 'yes');
        $before->lastResult = ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z'];
        $before->verifiedAt = '2026-01-01T00:00:00Z';
        foreach ([
            ['scopeIn', ['a']], ['scopeIn', ['a', 'b', 'c']],
            ['scopeOut', ['x']], ['scopeOut', ['x', 'y', 'z']],
        ] as [$field, $value]) {
            $after = clone $before;
            $after->{$field} = $value;
            self::assertTrue($after->hasStaleApproval());
            ItemLifecycle::apply($before, $after);
            self::assertNull($after->verifiedAt);
        }
        $reordered = clone $before;
        $reordered->scopeOut = ['y', 'x'];
        self::assertTrue($reordered->isApproved());
        self::assertSame([], (new ChangeDetector())->detect($reordered, $before->snapshotScope())['material']);
        ItemLifecycle::apply($before, $reordered);
        self::assertNull($reordered->verifiedAt);
    }

    public function testSnapshotComparisonDetectsKnownInconsistencyWithoutInventingHistory(): void
    {
        $item = $this->item();
        $method = new \ReflectionMethod(ChangeCommand::class, 'hasComparableSnapshot');
        $command = new ChangeCommand();
        self::assertFalse($method->invoke($command, $item));
        $item->approval = new Approval('2026-01-01T00:00:00Z', 'person', $item->scopeHash());
        self::assertFalse($method->invoke($command, $item));
        $item->lastApprovedScope = $item->snapshotScope();
        self::assertTrue($method->invoke($command, $item));
        $item->lastApprovedScope['scope_out'] = ['different'];
        self::assertFalse($method->invoke($command, $item));

        // Normalization loses evidence of absent empty lists: a matching hash
        // cannot establish that the legacy snapshot was complete.
        $data = $item->toArray();
        $data['scope']['out'] = [];
        $empty = Item::fromArray($data, '');
        $empty->approval = new Approval('2026-01-01T00:00:00Z', 'person', $empty->scopeHash());
        $data = $empty->toArray();
        $data['last_approved_scope'] = $empty->snapshotScope();
        unset($data['last_approved_scope']['scope_out']);
        $normalized = Item::fromArray($data, '');
        self::assertTrue($method->invoke($command, $normalized));
    }

    public function testAcceptanceReorderAndOwnershipChangesKeepExistingDetectorBehavior(): void
    {
        $before = $this->item();
        $before->approval = new Approval('2026-01-01T00:00:00Z', 'person', $before->scopeHash());
        $snapshot = $before->snapshotScope();
        $after = clone $before;
        $after->acceptance = ['second', 'first'];
        self::assertTrue($after->hasStaleApproval());
        self::assertSame('No changes detected.', (new ChangeDetector())->detect($after, $snapshot)['summary']);
        $after = clone $before;
        $after->owns[] = 'other';
        self::assertTrue($after->isApproved());
        self::assertTrue((new ChangeDetector())->detect($after, $snapshot)['has_material']);
    }

    public function testCommandOutputForComparableChangesAndNoOp(): void
    {
        $store = $this->fixture();
        [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001', '--confirmation' => 'yes']);
        self::assertSame(0, $code, $output);
        [$text, $json] = $this->change();
        self::assertStringContainsString('No literal differences detected', $text);
        self::assertSame('no-literal-changes', $json['recommendation']);
        self::assertTrue($json['comparison_available']);

        foreach ([
            ['scopeIn', ['a'], 'removed 1 item(s) from scope.in', 'material', 'inspect-changes'],
            ['scopeIn', ['a', 'b', 'c'], 'added 1 item(s) to scope.in', 'non_material', 'inspect-changes'],
            ['scopeOut', ['x'], 'removed 1 item(s) from scope.out', 'material', 'inspect-changes'],
            ['scopeOut', ['x', 'y', 'z'], 'added 1 item(s) to scope.out', 'non_material', 'inspect-changes'],
        ] as [$field, $value, $reason, $category, $recommendation]) {
            $store->mutate('T-001', static function (Item $item) use ($field, $value): void {
                $item->scopeIn = ['a', 'b'];
                $item->scopeOut = ['x', 'y'];
                $item->{$field} = $value;
            });
            [$text, $json] = $this->change();
            self::assertStringContainsString($reason, $text);
            self::assertContains($reason, $json[$category]);
            self::assertSame($recommendation, $json['recommendation']);
            self::assertStringContainsString('Literal categories describe record changes', $text);
            self::assertStringContainsString('not their meaning', $json['caveat']);
        }
        $store->mutate('T-001', static function (Item $item): void {
            $item->scopeIn = ['a', 'b'];
            $item->scopeOut = ['x', 'z'];
        });
        [$text, $json] = $this->change();
        self::assertStringContainsString('removed 1 item(s) from scope.out', $text);
        self::assertStringContainsString('added 1 item(s) to scope.out', $text);
        self::assertSame('inspect-changes', $json['recommendation']);
    }

    public function testHumanAndRunDeltaPreserveClassificationAndWholeScope(): void
    {
        $store = $this->fixture();
        foreach ([false, true] as $automated) {
            $route = $automated ? ['--run' => self::RUN] : ['--by' => 'reviewer', '--confirmation' => 'yes'];
            foreach ([['x', 'y', 'z'], ['x'], ['x', 'z']] as $index => $scopeOut) {
                $store->mutate('T-001', static function (Item $item): void { $item->scopeOut = ['x', 'y']; });
                [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001'] + $route);
                self::assertSame(0, $code, $output);
                $store->recordReceipt('T-001', ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z'], [], '- fixture');
                $store->mutate('T-001', static function (Item $item) use ($scopeOut): void { $item->scopeOut = $scopeOut; });
                $changed = $store->load('T-001');
                self::assertTrue($changed->hasStaleApproval());
                self::assertNull($changed->verifiedAt);
                $path = $store->itemPath('T-001');
                $before = file_get_contents($path);
                [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001', '--delta' => true] + $route);
                if ($index !== 0) {
                    self::assertNotSame(0, $code, $output);
                    self::assertSame($before, file_get_contents($path));
                    [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001'] + $route);
                }
                self::assertSame(0, $code, $output);
                $approved = $store->load('T-001');
                self::assertTrue($approved->isApproved());
                self::assertSame($approved->scopeHash(), $approved->approval->hash);
                self::assertSame($approved->snapshotScope(), $approved->lastApprovedScope);
                self::assertSame($automated ? null : 'yes', $approved->approval->confirmation);
                if ($automated) {
                    self::assertSame(self::RUN, $approved->approval->provenance['run_id']);
                }
            }
        }
    }

    public function testUnavailableAndLegacyComparisonsAndPreservedDeltaRoutes(): void
    {
        $store = $this->fixture();
        [$text, $json] = $this->change();
        self::assertStringContainsString('Comparison unavailable', $text);
        self::assertStringNotContainsString('No changes detected', $text);
        self::assertFalse($json['comparison_available']);
        self::assertSame('comparison-unavailable', $json['recommendation']);
        // Compatibility only: neither success nor the fixture establishes consent.
        [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001', '--delta' => true]);
        self::assertSame(0, $code, $output);
        self::assertNull($store->load('T-001')->approval->confirmation);

        foreach ([false, true] as $automated) {
            $store->mutate('T-001', static function (Item $item): void { $item->lastApprovedScope = null; });
            [$text, $json] = $this->change();
            self::assertStringContainsString('Comparison unavailable', $text);
            self::assertStringContainsString('cannot prove complete history', $json['summary']);
            self::assertSame('comparison-unavailable', $json['recommendation']);
            $route = $automated ? ['--run' => self::RUN] : [];
            [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001', '--delta' => true] + $route);
            self::assertSame(0, $code, $output);
            self::assertSame($store->load('T-001')->snapshotScope(), $store->load('T-001')->lastApprovedScope);
        }
        $store->mutate('T-001', static function (Item $item): void { $item->lastApprovedScope['scope_out'] = ['inconsistent']; });
        [$text, $json] = $this->change();
        self::assertStringContainsString('Comparison unavailable', $text);
        self::assertFalse($json['comparison_available']);
        [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001']);
        self::assertSame(0, $code, $output);
        self::assertNull($store->load('T-001')->approval->confirmation);

        $store->mutate('T-001', static function (Item $item): void { $item->acceptance = ['second', 'first']; });
        [$text, $json] = $this->change();
        self::assertStringContainsString('Comparison unavailable', $text);
        self::assertSame('comparison-unavailable', $json['recommendation']);
        self::assertStringNotContainsString('No changes detected', $json['summary']);
    }

    public function testLegacyNormalizationReordersAndOwnershipOutput(): void
    {
        $store = $this->fixture();
        $store->mutate('T-001', static function (Item $item): void { $item->scopeOut = []; });
        [$code, $output] = $this->command(['command' => 'approve', 'id' => 'T-001', '--confirmation' => 'yes']);
        self::assertSame(0, $code, $output);
        $path = $store->itemPath('T-001');
        $parsed = FrontMatter::parse((string) file_get_contents($path));
        unset($parsed['data']['last_approved_scope']['scope_out']);
        file_put_contents($path, FrontMatter::render($parsed['data'], $parsed['body']));
        [$text, $json] = $this->change();
        self::assertStringContainsString('No literal differences detected', $text);
        self::assertTrue($json['comparison_available']);
        // A missing empty field is normalized away; matching output cannot
        // establish whether the historical record was complete.
        self::assertSame([], $store->load('T-001')->lastApprovedScope['scope_out']);

        $store->mutate('T-001', static function (Item $item): void { $item->scopeIn = ['b', 'a']; });
        [$text, $json] = $this->change();
        self::assertStringContainsString('No literal differences detected', $text);
        self::assertSame('no-literal-changes', $json['recommendation']);
        $store->recordReceipt('T-001', ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z'], [], '- fixture');
        $approvalHash = $store->load('T-001')->approval->hash;
        self::assertNotNull($store->load('T-001')->verifiedAt);
        $store->mutate('T-001', static function (Item $item): void { $item->owns[] = 'new-file'; });
        self::assertTrue($store->load('T-001')->isApproved());
        self::assertSame($approvalHash, $store->load('T-001')->approval->hash);
        self::assertNull($store->load('T-001')->verifiedAt);
        [$text, $json] = $this->change();
        self::assertStringContainsString('added owned paths', $text);
        self::assertSame('inspect-changes', $json['recommendation']);
        self::assertContains('added owned paths (potential conflicts)', $json['material']);
    }

    public function testRunAuthorityAndFreshMissingSnapshotCompatibility(): void
    {
        $store = $this->fixture();
        $path = $store->itemPath('T-001');
        $before = file_get_contents($path);
        [$code] = $this->command([
            'command' => 'approve', 'id' => 'T-001', '--delta' => true,
            '--run' => 'R-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        ]);
        self::assertNotSame(0, $code);
        self::assertSame($before, file_get_contents($path));
        [$code, $output] = $this->command([
            'command' => 'approve', 'id' => 'T-001', '--delta' => true, '--run' => self::RUN,
        ]);
        self::assertSame(0, $code, $output);
        $item = $store->load('T-001');
        self::assertTrue($item->isApproved());
        self::assertSame($item->snapshotScope(), $item->lastApprovedScope);
        self::assertNull($item->approval->confirmation);
        self::assertSame(self::RUN, $item->approval->provenance['run_id']);
    }
}
