<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use Workflow\Console\Application;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Domain\AutomatedEvent;
use Workflow\Domain\Run;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Tests\WorkflowTestCase;

final class DelegationCompatibilityTest extends WorkflowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->ok(['command' => 'init', '--name' => 'routine fixture']);
        $this->ok(['command' => 'new', 'title' => 'Routine result', '--routine' => true,
            '--standalone-reason' => 'Fixture', '--owns' => ['target.txt']]);
    }

    private function runCli(array $input): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput(['--project' => $this->root] + $input), $output);
        return [$exit, $output->fetch()];
    }

    private function ok(array $input): string
    {
        [$exit, $output] = $this->runCli($input);
        self::assertSame(0, $exit, $output);
        return $output;
    }

    private function json(array $input): array
    {
        return json_decode($this->ok($input + ['--json' => true]), true, flags: JSON_THROW_ON_ERROR);
    }

    private function rewrite(callable $change): void
    {
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $parsed = FrontMatter::parse((string) file_get_contents($path));
        $change($parsed['data'], $parsed['body']);
        file_put_contents($path, FrontMatter::render($parsed['data'], $parsed['body']));
    }

    public function testCurrentCandidateIsConsistentAndNotAnApproval(): void
    {
        $ready = $this->json(['command' => 'ready']);
        $status = $this->json(['command' => 'status']);
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame('current; not approval or permission', $ready[0]['routine_assessment']);
        self::assertSame($ready[0]['routine_assessment'], $status['ready'][0]['routine_assessment']);
        self::assertSame($ready[0]['routine_assessment'], $packet['routine_assessment']);
        self::assertSame('none', $packet['approval']);
        self::assertSame('none', $packet['design_approval']);
        foreach ([$ready[0], $status['ready'][0], $packet] as $projection) {
            self::assertSame('missing', $projection['design_presence']);
            self::assertSame('no syntactically present Design; participating implementation starts require one; design work remains possible.', $projection['implementation_start_warning']);
        }
        $store = new ItemStore($this->root);
        $before = file_get_contents($store->itemPath('T-001'));
        $board = file_get_contents($this->root.'/.workflow/board.html');
        [$exit, $refusal] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement']]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('implementation marker requires', $refusal);
        self::assertSame($before, file_get_contents($store->itemPath('T-001')));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
        foreach (['ready', 'status'] as $command) {
            self::assertStringContainsString('routine_assessment: current; not approval or permission', $this->ok(['command' => $command]));
        }
        self::assertStringContainsString('routine_assessment: current; not approval or permission',
            $this->ok(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']));
        $item = (new ItemStore($this->root))->load('T-001');
        self::assertNull($item->approval);
        self::assertNull($item->designApproval);
        self::assertNull($item->lastResult);
        self::assertCount(1, $item->extra['routine_assessments']);
    }

    public function testStaleRecoveryAndStandardRouteDoNotInventApproval(): void
    {
        $this->ok(['command' => 'plan', 'id' => 'T-001', '--text' => 'Changed plan']);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('stale; assessment fingerprint', $output);
        self::assertStringContainsString('stale;', $this->json(['command' => 'status'])['ready'][0]['routine_assessment']);
        $this->ok(['command' => 'set', 'id' => 'T-001', '--reassess' => true]);
        self::assertCount(2, (new ItemStore($this->root))->load('T-001')->extra['routine_assessments']);
        self::assertSame('current; not approval or permission', $this->json(['command' => 'ready'])[0]['routine_assessment']);

        $this->ok(['command' => 'approve', 'id' => 'T-001']);
        $this->ok(['command' => 'design', 'id' => 'T-001', '--text' => 'Actual design', '--approve' => true]);
        $this->ok(['command' => 'plan', 'id' => 'T-001', '--text' => 'Another plan']);
        self::assertStringStartsWith('stale;', $this->json(['command' => 'ready'])[0]['routine_assessment']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=in-progress']]);
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertStringStartsWith('stale;', $packet['routine_assessment']);
        self::assertStringStartsWith('current', $packet['approval']);
        self::assertStringStartsWith('current', $packet['design_approval']);
        self::assertCount(2, (new ItemStore($this->root))->load('T-001')->extra['routine_assessments']);
    }

    public function testDependenciesRemainScheduledAndStaleApprovalsAreReported(): void
    {
        $this->ok(['command' => 'new', 'title' => 'Dependency', '--standalone-reason' => 'Fixture']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['depends_on=T-002']]);
        $this->ok(['command' => 'set', 'id' => 'T-001', '--reassess' => true]);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('T-002 (draft)', $output);
        self::assertStringContainsString('waits on T-002 (draft)', $this->json(['command' => 'status'])['waiting'][0]['reason']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['depends_on=']]);
        $this->ok(['command' => 'set', 'id' => 'T-001', '--reassess' => true]);
        $this->ok(['command' => 'approve', 'id' => 'T-001']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['outcome=Changed']]);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('STALE (recorded approval does not cover current scope)', $output);
    }

    public function testMalformedHistoryBlocksButOtherRolesCanInspect(): void
    {
        $this->rewrite(static function (&$data, &$body): void {
            $data['routine_assessments'][0]['version'] = 99;
        });
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('malformed routine assessment', $output);
        self::assertStringStartsWith('malformed;', $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'verifier'])['routine_assessment']);
    }

    public static function materialChanges(): iterable
    {
        yield 'outcome' => [['command' => 'set', 'id' => 'T-001', 'assignments' => ['outcome=Changed']]];
        yield 'owns' => [['command' => 'set', 'id' => 'T-001', 'assignments' => ['owns=other.txt']]];
        yield 'plan' => [['command' => 'plan', 'id' => 'T-001', '--text' => 'A plan']];
        yield 'design' => [['command' => 'design', 'id' => 'T-001', '--text' => 'A design']];
    }

    #[DataProvider('materialChanges')]
    public function testMaterialChangesAreReadableBeforeOptionalReassessment(array $change): void
    {
        $this->ok($change);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('stale; assessment fingerprint', $output);
        self::assertStringContainsString('Packet access is not permission', $output);
        $this->ok(['command' => 'set', 'id' => 'T-001', '--reassess' => true]);
        self::assertSame('current; not approval or permission', $this->json(['command' => 'ready'])[0]['routine_assessment']);
        self::assertCount(2, (new ItemStore($this->root))->load('T-001')->extra['routine_assessments']);
    }

    public function testDuplicateDesignIsMaterialButProgressAndStatusAreNot(): void
    {
        $this->ok(['command' => 'log', 'id' => 'T-001', 'message' => 'Progress only']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=in-progress']]);
        self::assertSame('current; not approval or permission', $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker'])['routine_assessment']);
        $this->rewrite(static function (&$data, &$body): void { $body .= "\n## Design\n\nA duplicate.\n"; });
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('stale; assessment fingerprint', $output);
    }

    public function testDirectAutomatedProvenanceDoesNotGrantPermission(): void
    {
        $run = 'R-'.str_repeat('a', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['scope-approve', 'design-approve'], 'roots' => ['T-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $store = new ItemStore($this->root);
        $store->approveScopeForRun('T-001', $run);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('design_approval: none', $output);
        $store->approveDesignForRun('T-001', $run, 'Run design');
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertStringStartsWith('direct automated history recorded;', $packet['routine_assessment']);
        self::assertSame($run, $packet['approval_provenance']['run_id']);
        self::assertSame($run, $packet['design_approval_provenance']['run_id']);
        self::assertStringStartsWith('direct automated history recorded;', $this->json(['command' => 'ready'])[0]['routine_assessment']);
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', '--reassess' => true]);
        self::assertNotSame(0, $exit);
    }

    public function testMalformedRawApprovalsFailProjectReadsForAllRolesAndFormats(): void
    {
        $this->ok(['command' => 'new', 'title' => 'Other', '--standalone-reason' => 'Fixture']);
        $this->rewrite(static function (&$data, &$body): void { $data['approval'] = 'bad'; });
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $before = file_get_contents($path);
        foreach ([false, true] as $json) {
            foreach ([['command' => 'ready'], ['command' => 'status']] as $input) {
                [$exit, $output] = $this->runCli($input + ['--json' => $json]);
                self::assertNotSame(0, $exit);
                self::assertStringContainsString('malformed approval metadata on routine item', $output);
                self::assertStringNotContainsString('routine_assessment', $output);
            }
            foreach (['T-001', 'T-002'] as $id) {
                foreach (['orchestrator', 'explorer', 'worker', 'verifier'] as $role) {
                    [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $id, '--for' => $role, '--json' => $json]);
                    self::assertNotSame(0, $exit);
                    self::assertStringContainsString('malformed approval metadata on routine item', $output);
                    self::assertStringNotContainsString('routine_assessment', $output);
                }
            }
        }
        self::assertSame($before, file_get_contents($path));
    }

    public static function directHistoryCases(): iterable
    {
        foreach (['scope', 'design', 'event'] as $source) {
            foreach ([true, false] as $routine) {
                foreach (['draft', 'todo', 'in-progress', 'review'] as $status) {
                    yield "$source ".($routine ? 'routine' : 'ordinary')." $status" => [$source, $routine, $status];
                }
            }
        }
    }

    #[DataProvider('directHistoryCases')]
    public function testDirectHistoryIsFactualAcrossReadProjections(string $source, bool $routine, string $status): void
    {
        $run = 'R-'.str_repeat('b', 32); // Deliberately unreadable: history is not active authority.
        $this->rewrite(static function (&$data, &$body) use ($source, $routine, $status, $run): void {
            if (!$routine) {
                unset($data['routine_origin'], $data['routine_assessments'], $data['routine_self_checks'], $data['routine_current_self_check']);
            }
            $data['status'] = $status;
            $item = Item::fromArray($data, $body);
            if ($source === 'scope') {
                $data['approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated', 'scope_hash' => $item->scopeHash()];
            } elseif ($source === 'design') {
                $data['design_approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated', 'design_hash' => $item->designHash()];
            } else {
                $data['automated_events'] = [AutomatedEvent::create('decide', $run, 'Fixture decision')];
            }
        });
        $store = new ItemStore($this->root);
        $path = $store->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        $notice = 'direct automated history recorded; the existing routine self-check closure route does not accept direct automated provenance; check any applicable run and restrictions.';
        $expected = $routine ? $notice : 'absent; No routine origin or assessment. '.$notice;
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame($expected, $packet['routine_assessment']);
        self::assertStringContainsString($expected, $this->ok(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']));
        self::assertStringContainsString('Packet access is not permission', $packet['coordination_notice']);
        $group = match ($status) { 'draft' => 'drafts', 'todo' => 'ready', 'in-progress' => 'active', 'review' => 'review' };
        $statusJson = $this->json(['command' => 'status']);
        self::assertSame($expected, $statusJson[$group][0]['routine_assessment']);
        self::assertStringContainsString($expected, $this->ok(['command' => 'status']));
        if ($status === 'todo') {
            self::assertSame($expected, $this->json(['command' => 'ready'])[0]['routine_assessment']);
            self::assertStringContainsString($expected, $this->ok(['command' => 'ready']));
        }
        self::assertStringNotContainsString('requires the existing gated route', json_encode($packet, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('run-authorized', json_encode($packet, JSON_THROW_ON_ERROR));
        if ($source !== 'event') {
            self::assertNull($packet[$source === 'scope' ? 'approval_provenance' : 'design_approval_provenance']);
        } else {
            self::assertSame($run, $packet['automated_decisions'][0]['run_id']);
        }
        $validation = $this->json(['command' => 'validate']);
        self::assertSame([], $validation['errors']);
        if ($routine) {
            self::assertStringContainsString('direct automated history recorded', implode("\n", $validation['warnings']));
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }

    public function testMalformedAssessmentWithAutomatedHistoryRemainsAnErrorAndRefusal(): void
    {
        $this->rewrite(static function (&$data, &$body): void {
            $item = Item::fromArray($data, $body);
            $data['approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated', 'scope_hash' => $item->scopeHash()];
            $data['routine_assessments'][0]['version'] = 99;
        });
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('malformed routine assessment', $output);
        [$exit, $output] = $this->runCli(['command' => 'validate', '--json' => true]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('malformed routine assessment', $output);
    }

    public function testMissingDependencyIsVisibleInPacketAndRemainsAValidationError(): void
    {
        $this->rewrite(static function (&$data, &$body): void { $data['depends_on'] = ['T-999']; });
        $store = new ItemStore($this->root);
        $path = $store->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(['T-999 (missing)'], $packet['dependencies']);
        self::assertStringContainsString('T-999 (missing)', $this->ok(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']));
        self::assertSame([], $this->json(['command' => 'ready']));
        self::assertSame('waits on T-999 (missing)', $this->json(['command' => 'status'])['waiting'][0]['reason']);
        [$exit, $output] = $this->runCli(['command' => 'validate', '--json' => true]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('dependency T-999 does not exist', $output);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }

    public function testDirectLookingEventDoesNotHideMalformedRawApproval(): void
    {
        $this->rewrite(static function (&$data, &$body): void {
            $data['approval'] = 'bad';
            $data['automated_events'] = [AutomatedEvent::create('decide', 'R-'.str_repeat('c', 32), 'Fixture')];
        });
        [$exit, $brief] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertNotSame(0, $exit);
        self::assertStringContainsString('malformed approval metadata', $brief);
        [$exit, $validation] = $this->runCli(['command' => 'validate', '--json' => true]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('malformed routine assessment', $validation);
        self::assertStringNotContainsString('direct automated history recorded', $validation);
    }

    public static function approvalHistoryCases(): iterable
    {
        foreach ([true, false] as $routine) {
            foreach (['todo', 'in-progress', 'review'] as $status) {
                foreach (['none', 'current', 'stale'] as $scope) {
                    foreach (['none', 'current', 'stale'] as $design) {
                        yield ($routine ? 'routine' : 'ordinary')." $status $scope $design" => [$routine, $status, $scope, $design];
                    }
                }
            }
        }
    }

    #[DataProvider('approvalHistoryCases')]
    public function testApprovalHistoryDoesNotBlockOpenTaskRead(bool $routine, string $status, string $scope, string $design): void
    {
        $this->rewrite(static function (&$data, &$body) use ($routine, $status, $scope, $design): void {
            if (!$routine) {
                unset($data['routine_origin'], $data['routine_assessments']);
            }
            $data['status'] = $status;
            $body = "## Design\n\nA changed but present Design.\n";
            unset($data['approval'], $data['design_approval']);
            $item = Item::fromArray($data, $body);
            if ($scope !== 'none') {
                $data['approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'fixture',
                    'scope_hash' => $scope === 'current' ? $item->scopeHash() : str_repeat('a', 64)];
            }
            if ($design !== 'none') {
                $data['design_approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'fixture',
                    'design_hash' => $design === 'current' ? $item->designHash() : str_repeat('b', 64)];
            }
        });
        $store = new ItemStore($this->root);
        $path = $store->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame('present', $packet['design_presence']);
        self::assertSame('A changed but present Design.', $packet['design']);
        self::assertStringContainsString('Packet access is not permission', $packet['coordination_notice']);
        self::assertSame($scope === 'none' ? 'none' : ($scope === 'stale' ? 'STALE (recorded approval does not cover current scope)' : 'current (fixture, 2026-01-01T00:00:00Z)'), $packet['approval']);
        self::assertSame($design === 'none' ? 'none' : ($design === 'stale' ? 'STALE (recorded approval does not cover current Design)' : 'current (fixture, 2026-01-01T00:00:00Z)'), $packet['design_approval']);
        self::assertStringStartsWith($routine ? 'stale;' : 'absent;', $packet['routine_assessment']);
        $text = $this->ok(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertStringContainsString($packet['approval'], $text);
        self::assertStringContainsString($packet['design_approval'], $text);
        if ($status === 'todo') {
            $ready = $this->json(['command' => 'ready']);
            self::assertSame('T-001', $ready[0]['id']);
            self::assertSame($packet['routine_assessment'], $ready[0]['routine_assessment']);
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }

    #[DataProvider('runReadStates')]
    public function testHistoryNoticeDoesNotInferRunState(string $state): void
    {
        $id = 'R-'.str_repeat('d', 32);
        $run = [
            'version' => 1, 'id' => $id, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['decide'], 'roots' => ['T-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ];
        if ($state !== 'missing') {
            (new RunStore($this->root))->create(Run::fromArray($run));
            if ($state === 'expired') {
                // Deliberately synthesize expired history only inside this fixture.
                $run['limits']['expires_at'] = '2021-01-01T00:00:00Z';
                file_put_contents($this->root.'/.workflow/runs/'.$id.'.json', json_encode($run, JSON_THROW_ON_ERROR));
            }
        }
        $this->rewrite(static function (&$data, &$body) use ($id): void {
            $data['automated_events'] = [AutomatedEvent::create('decide', $id, 'Fixture')];
        });
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $item = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        $runPath = $this->root.'/.workflow/runs/'.$id.'.json';
        $runBytes = is_file($runPath) ? file_get_contents($runPath) : null;
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertStringContainsString('check any applicable run and restrictions', $packet['routine_assessment']);
        self::assertStringNotContainsString('run-authorized', json_encode($packet, JSON_THROW_ON_ERROR));
        self::assertSame($packet['routine_assessment'], $this->json(['command' => 'status'])['ready'][0]['routine_assessment']);
        self::assertSame($item, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
        self::assertSame($runBytes, is_file($runPath) ? file_get_contents($runPath) : null);
    }

    public static function runReadStates(): iterable
    {
        yield 'active' => ['active'];
        yield 'expired' => ['expired'];
        yield 'missing' => ['missing'];
    }

    public function testAncestorOnlyRunIsNotReportedAsAbsentAuthority(): void
    {
        $this->ok(['command' => 'new', 'title' => 'Parent', '--kind' => 'epic']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['parent=E-001']]);
        $id = 'R-'.str_repeat('e', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $id, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'], 'permissions' => ['actions' => ['decide'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $path = $this->root.'/.workflow/runs/'.$id.'.json';
        $before = file_get_contents($path);
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertStringNotContainsString('direct automated history', $packet['routine_assessment']);
        self::assertStringContainsString('run restrictions', $packet['coordination_notice']);
        self::assertStringNotContainsString('run-authorized', json_encode($packet, JSON_THROW_ON_ERROR));
        self::assertSame($before, file_get_contents($path));
    }

    public function testPacketReportsActiveOverlapAndWarnsAboutOrderedWriters(): void
    {
        $this->ok(['command' => 'new', 'title' => 'Other writer', '--standalone-reason' => 'Fixture', '--owns' => ['target.txt']]);
        $this->ok(['command' => 'set', 'id' => 'T-002', 'assignments' => ['status=in-progress']]);
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(['T-002'], $packet['active_overlaps']);
        self::assertStringContainsString('including dependency-ordered work', $packet['ownership_notice']);
        self::assertStringContainsString('active overlaps: T-002', $this->ok(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']));
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['depends_on=T-002']]);
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame([], $packet['active_overlaps']);
        self::assertSame(['T-002 (in-progress)'], $packet['dependencies']);
        self::assertStringContainsString('including dependency-ordered work', $packet['ownership_notice']);
    }

    public function testWaitingStatusPreservesDirectHistoryAndDependencyFacts(): void
    {
        $this->ok(['command' => 'new', 'title' => 'Dependency', '--standalone-reason' => 'Fixture']);
        $this->ok(['command' => 'set', 'id' => 'T-001', 'assignments' => ['depends_on=T-002']]);
        $this->rewrite(static function (&$data, &$body): void {
            $data['automated_events'] = [AutomatedEvent::create('decide', 'R-'.str_repeat('f', 32), 'Fixture')];
        });
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        $waiting = $this->json(['command' => 'status'])['waiting'][0];
        self::assertSame(['T-002 (draft)'], $packet['dependencies']);
        self::assertSame('waits on T-002 (draft)', $waiting['reason']);
        self::assertSame($packet['routine_assessment'], $waiting['routine_assessment']);
        self::assertStringContainsString('direct automated history recorded', $waiting['routine_assessment']);
        self::assertStringContainsString($waiting['routine_assessment'], $this->ok(['command' => 'status']));
    }

    public static function malformedNonRoutineApprovals(): iterable
    {
        foreach (['draft', 'todo', 'in-progress', 'review'] as $status) {
            yield "verifier scope $status" => [$status, 'approval', ['at' => '', 'by' => 'automated', 'scope_hash' => 'bad'], false];
            yield "invalid design $status" => [$status, 'design_approval', ['at' => '', 'by' => 'automated', 'design_hash' => 'bad'], false];
            yield "scalar with event $status" => [$status, 'approval', 'bad', true];
            yield "extra field with event $status" => [$status, 'design_approval',
                ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated', 'design_hash' => str_repeat('a', 64), 'unexpected' => 'bad'], true];
        }
    }

    #[DataProvider('malformedNonRoutineApprovals')]
    public function testMalformedNonRoutineApprovalIsNotValidAutomatedHistory(string $status, string $field, mixed $rawApproval, bool $event): void
    {
        $this->rewrite(static function (&$data, &$body) use ($status, $field, $rawApproval, $event): void {
            unset($data['routine_origin'], $data['routine_assessments'], $data['routine_self_checks'], $data['routine_current_self_check']);
            $data['status'] = $status;
            $data[$field] = $rawApproval;
            if ($event) {
                $data['automated_events'] = [AutomatedEvent::create('decide', 'R-'.str_repeat('a', 32), 'Valid fixture event')];
            }
        });
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        $expected = 'absent; malformed approval metadata; inspect the record and applicable restrictions.';
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame($expected, $packet['routine_assessment']);
        self::assertSame('MALFORMED (inspect recorded approval)', $packet[$field]);
        self::assertStringNotContainsString('direct automated history recorded', json_encode($packet, JSON_THROW_ON_ERROR));
        if ($event) {
            self::assertSame('Valid fixture event', $packet['automated_decisions'][0]['text']);
        }
        $text = $this->ok(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertStringContainsString($expected, $text);
        self::assertStringContainsString($field.': MALFORMED (inspect recorded approval)', $text);
        self::assertStringNotContainsString('direct automated history recorded', $text);
        $group = match ($status) { 'draft' => 'drafts', 'todo' => 'ready', 'in-progress' => 'active', 'review' => 'review' };
        $statusJson = $this->json(['command' => 'status']);
        self::assertSame($expected, $statusJson[$group][0]['routine_assessment']);
        $statusText = $this->ok(['command' => 'status']);
        self::assertStringContainsString($expected, $statusText);
        self::assertStringNotContainsString('direct automated history recorded', $statusText);
        if ($status === 'todo') {
            $ready = $this->json(['command' => 'ready']);
            self::assertSame($expected, $ready[0]['routine_assessment']);
            self::assertStringContainsString('malformed', implode(' ', $ready[0]['warnings']));
            $readyText = $this->ok(['command' => 'ready']);
            self::assertStringContainsString($expected, $readyText);
            self::assertStringNotContainsString('direct automated history recorded', $readyText);
        }
        $validation = $this->json(['command' => 'validate']);
        self::assertStringContainsString('malformed approval metadata', implode("\n", $validation['warnings']));
        self::assertStringNotContainsString('direct automated history recorded', json_encode($validation, JSON_THROW_ON_ERROR));
        $validationText = $this->ok(['command' => 'validate']);
        self::assertStringContainsString('malformed approval metadata', $validationText);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }

    public static function validRunApprovalCases(): iterable
    {
        foreach ([true, false] as $routine) {
            foreach (['approval', 'design_approval'] as $field) {
                yield ($routine ? 'routine ' : 'ordinary ').$field => [$routine, $field];
            }
        }
    }

    #[DataProvider('validRunApprovalCases')]
    public function testValidRunApprovalStillReportsDirectHistory(bool $routine, string $field): void
    {
        $run = 'R-'.str_repeat('a', 32);
        $this->rewrite(static function (&$data, &$body) use ($routine, $field, $run): void {
            if (!$routine) {
                unset($data['routine_origin'], $data['routine_assessments']);
            }
            $item = Item::fromArray($data, $body);
            $key = $field === 'approval' ? 'scope_hash' : 'design_hash';
            $data[$field] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated',
                $key => $field === 'approval' ? $item->scopeHash() : $item->designHash(),
                'provenance' => ['kind' => 'automated', 'run_id' => $run]];
        });
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        $packet = $this->json(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame($run, $packet[$field.'_provenance']['run_id']);
        self::assertStringContainsString('direct automated history recorded', $packet['routine_assessment']);
        self::assertSame($packet['routine_assessment'], $this->json(['command' => 'ready'])[0]['routine_assessment']);
        self::assertSame($packet['routine_assessment'], $this->json(['command' => 'status'])['ready'][0]['routine_assessment']);
        foreach ([['command' => 'brief', 'id' => 'T-001', '--for' => 'worker'], ['command' => 'ready'], ['command' => 'status']] as $input) {
            self::assertStringContainsString($packet['routine_assessment'], $this->ok($input));
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }

    public function testVerifierLegacyFixtureThroughActualCli(): void
    {
        $project = $this->root.'/verifier-reproduction';
        $directory = $project.'/.workflow/items/T-001';
        mkdir($directory, 0777, true);
        $record = <<<'ITEM'
---
id: T-001
kind: task
title: malformed automated fixture
status: todo
phase: design
standalone_reason: fixture
approval:
  at: ''
  by: automated
  scope_hash: bad
---

## Design

Design fixture.
ITEM;
        file_put_contents($directory.'/item.md', $record."\n");
        file_put_contents($project.'/.workflow/board.html', "fixture board\n");
        $before = file_get_contents($directory.'/item.md');
        $board = file_get_contents($project.'/.workflow/board.html');
        foreach ([
            ['brief', 'T-001', '--for', 'worker'],
            ['ready'],
            ['status'],
            ['validate'],
        ] as $arguments) {
            foreach ([false, true] as $json) {
                $command = [PHP_BINARY, dirname(__DIR__, 2).'/bin/workflow', '--project', $project, ...$arguments];
                if ($json) {
                    $command[] = '--json';
                }
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, ['PATH' => '']);
                self::assertIsResource($process);
                $out = stream_get_contents($pipes[1]);
                $err = stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                self::assertSame(0, proc_close($process), $out.$err);
                self::assertStringContainsString('malformed approval metadata', $out);
                self::assertStringNotContainsString('direct automated history recorded', $out);
                if ($arguments[0] === 'brief') {
                    if ($json) {
                        $packet = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
                        self::assertSame('MALFORMED (inspect recorded approval)', $packet['approval']);
                    } else {
                        self::assertStringContainsString('approval: MALFORMED (inspect recorded approval)', $out);
                    }
                }
                self::assertSame($before, file_get_contents($directory.'/item.md'));
                self::assertSame($board, file_get_contents($project.'/.workflow/board.html'));
            }
        }
    }

    #[DataProvider('validRunApprovalCases')]
    public function testInvalidRunProvenanceStillFailsAtExistingParserBoundary(bool $routine, string $field): void
    {
        $this->rewrite(static function (&$data, &$body) use ($routine, $field): void {
            if (!$routine) {
                unset($data['routine_origin'], $data['routine_assessments']);
            }
            $key = $field === 'approval' ? 'scope_hash' : 'design_hash';
            $data[$field] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated',
                $key => str_repeat('a', 64), 'provenance' => ['kind' => 'automated', 'run_id' => 'bad']];
        });
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        foreach ([['command' => 'brief', 'id' => 'T-001', '--for' => 'worker'], ['command' => 'ready'], ['command' => 'status'], ['command' => 'validate']] as $input) {
            foreach ([false, true] as $json) {
                [$exit, $output] = $this->runCli($input + ['--json' => $json]);
                self::assertNotSame(0, $exit);
                self::assertStringNotContainsString('direct automated history recorded', $output);
            }
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }

    public function testMalformedSelfCheckAndValidEventRetainRoutineRefusal(): void
    {
        $this->rewrite(static function (&$data, &$body): void {
            $data['automated_events'] = [AutomatedEvent::create('decide', 'R-'.str_repeat('a', 32), 'Valid fixture event')];
            $data['routine_self_checks'] = [['broken' => true]];
        });
        $path = (new ItemStore($this->root))->itemPath('T-001');
        $before = file_get_contents($path);
        $board = file_get_contents($this->root.'/.workflow/board.html');
        foreach ([['command' => 'brief', 'id' => 'T-001', '--for' => 'worker'], ['command' => 'validate']] as $input) {
            foreach ([false, true] as $json) {
                [$exit, $output] = $this->runCli($input + ['--json' => $json]);
                self::assertNotSame(0, $exit);
                self::assertStringContainsString('malformed routine assessment', $output);
                self::assertStringNotContainsString('direct automated history recorded', $output);
            }
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame($board, file_get_contents($this->root.'/.workflow/board.html'));
    }
}
