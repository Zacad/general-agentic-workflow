<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Workflow\Domain\Item;
use Workflow\Domain\Run;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Tests\WorkflowTestCase;
use Workflow\Validate\ItemValidator;

final class RunLimitCompatibilityTest extends WorkflowTestCase
{
    public function testV2RunLinkedWritesAndHistoricalReferences(): void
    {
        $items = new ItemStore($this->root);
        $items->create(Item::fromArray(['id' => 'E-001', 'kind' => 'epic', 'parent' => null, 'title' => 'Root'], ''));
        $items->create(Item::fromArray(['id' => 'T-001', 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Task'], ''));
        $id = 'R-'.str_repeat('c', 32);
        $data = ['version' => 2, 'id' => $id, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['scope-approve', 'design-approve', 'decide', 'accept-review'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => null, 'max_roots' => null], 'status' => 'active',
            'status_reason' => null, 'recovery' => null, 'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z'];
        $runs = new RunStore($this->root);
        $runs->create(Run::fromArray($data));
        $items->approveScopeForRun('T-001', $id);
        $items->approveDesignForRun('T-001', $id, 'Design');
        $items->decideForRun('T-001', $id, 'Decision');
        $items->recordReceipt('T-001', ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z'], [], '- fixture');
        $items->mutate('T-001', static function (Item $item): void { $item->status = Status::Review; });
        $items->acceptReviewForRun('T-001', $id, 'Fixture');
        $item = $items->load('T-001');
        self::assertSame(Status::Done, $item->status);
        self::assertSame($id, $item->approval->provenance['run_id']);
        self::assertSame($id, $item->designApproval->provenance['run_id']);
        self::assertSame(['decide', 'accept-review'], array_column($item->automatedEvents, 'action'));
        $runs->mutate($id, static function (Run $run): Run {
            $data = $run->toArray(); $data['status'] = 'revoked'; $data['status_reason'] = 'stop';
            return Run::fromArray($data);
        });
        $errors = implode("\n", (new ItemValidator($items))->validate()->errors);
        self::assertStringNotContainsString($id, $errors);
        self::assertSame($id, $items->load('T-001')->approval->provenance['run_id']);
    }

    public function testV2LimitsAndMalformedInputsFailClosed(): void
    {
        $data = ['version' => 2, 'id' => 'R-'.str_repeat('d', 32), 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'], 'permissions' => ['actions' => ['decide'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => null, 'max_roots' => null], 'status' => 'active', 'status_reason' => null,
            'recovery' => null, 'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z'];
        $bad = $data; $bad['limits']['max_roots'] = 1; $bad['permissions']['roots'][] = 'E-002';
        foreach ([$bad, array_replace($data, ['version' => 3]), array_replace($data, ['version' => '2'])] as $record) {
            try { Run::fromArray($record); self::fail('Invalid v2 authority accepted'); }
            catch (WorkflowException) { self::assertTrue(true); }
        }
        $run = Run::fromArray($data);
        foreach ([['scope-approve', ['E-001']], ['decide', ['E-002']]] as [$action, $ancestry]) {
            try { $run->assertAuthorized($action, $ancestry, new \DateTimeImmutable('2026-01-01Z')); self::fail('Unrelated authority accepted'); }
            catch (WorkflowException) { self::assertTrue(true); }
        }
        mkdir($this->root.'/.workflow/runs', 0777, true);
        $path = $this->root.'/.workflow/runs/'.$data['id'].'.json';
        $raw = json_encode($data, JSON_THROW_ON_ERROR);
        $raw = str_replace('"version":2', '"version":2,"\\u0076ersion":2', $raw);
        file_put_contents($path, $raw);
        try { (new RunStore($this->root))->load($data['id']); self::fail('Duplicate v2 key accepted'); }
        catch (WorkflowException) { self::assertSame($raw, file_get_contents($path)); }
    }
}
