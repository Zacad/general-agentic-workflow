<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Store\ItemStore;
use Workflow\Tests\WorkflowTestCase;

final class BriefPacketTest extends WorkflowTestCase
{
    private const CLAIM = 'PRODUCER_CLAIM_SENTINEL';
    private const PRIVATE_METADATA = 'UNKNOWN_METADATA_SENTINEL';
    private const PROGRESS = 'PROGRESS_SENTINEL';
    private const RELATED_CLAIM = 'RELATED_ITEM_CLAIM_SENTINEL';
    private const DECISION = 'Which option does the user prefer?';

    private array $data;
    private string $body;

    protected function setUp(): void
    {
        parent::setUp();
        $this->put([
            'id' => 'E-001', 'kind' => 'epic', 'title' => 'Parent',
            'last_result' => ['finding' => self::RELATED_CLAIM],
            'unknown_metadata' => self::RELATED_CLAIM,
        ], "## Design\n\nParent architecture.\n\n## Progress\n\n".self::RELATED_CLAIM);
        $this->put([
            'id' => 'T-001', 'kind' => 'task', 'parent' => 'E-001',
            'title' => 'Upstream', 'status' => 'done',
            'artifacts' => ['evidence/upstream.md'],
            'last_result' => ['finding' => self::RELATED_CLAIM],
            'unknown_metadata' => self::RELATED_CLAIM,
        ], "## Progress\n\n".self::RELATED_CLAIM);

        $this->data = [
            'id' => 'T-002',
            'kind' => 'task',
            'parent' => 'E-001',
            'title' => 'Independent deliverable',
            'status' => 'in-progress',
            'phase' => 'implement',
            'priority' => 3,
            'depends_on' => ['T-001'],
            'owns' => ['src/deliverable.php'],
            'artifacts' => ['evidence/target.md'],
            'outcome' => 'Observable outcome.',
            'scope' => [
                'in' => ['Included work.'], 'out' => ['Excluded work.'],
                'unknown_metadata' => self::PRIVATE_METADATA,
            ],
            'acceptance' => ['First criterion.', 'Second criterion.'],
            'last_result' => [
                'at' => '2026-10-21T00:00:00+00:00',
                'role' => 'worker', 'status' => 'done', 'finding' => self::CLAIM,
                'decision' => self::DECISION,
                'unknown_metadata' => ['finding' => self::PRIVATE_METADATA],
            ],
            'progress' => self::PROGRESS,
            'body' => self::PROGRESS,
            'unknown_metadata' => ['last_result' => ['finding' => self::PRIVATE_METADATA]],
        ];
        $this->body = "## Plan\n\nBounded approach.\n\n## Design\n\nRequired design.\n\n"
            ."## Progress\n\n".self::PROGRESS."\n\n## Decisions\n\nRecorded decision.";
        $this->data['approval'] = [
            'at' => '2026-10-21T00:00:00+00:00', 'by' => 'reviewer',
            'scope_hash' => Item::fromArray($this->data, $this->body)->scopeHash(),
            'unknown_metadata' => self::PRIVATE_METADATA,
        ];
        $this->put($this->data, $this->body);
    }

    private function put(array $data, string $body): void
    {
        $directory = $this->root.'/.workflow/items/'.$data['id'];
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, $body));
    }

    private function brief(string $role, bool $json): string
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput([
            '--project' => $this->root, 'command' => 'brief', 'id' => 'T-002',
            '--for' => $role, '--json' => $json,
        ]), $output);
        $text = $output->fetch();
        self::assertSame(0, $exit, $text);

        return $text;
    }

    public static function rolesAndFormats(): iterable
    {
        foreach (['orchestrator', 'explorer', 'worker', 'verifier'] as $role) {
            yield $role.' text' => [$role, false];
            yield $role.' JSON' => [$role, true];
        }
    }

    #[DataProvider('rolesAndFormats')]
    public function testRolePacketsRetainInputsWithoutLeakingMetadataOrChangingRecords(string $role, bool $json): void
    {
        $store = new ItemStore($this->root);
        $before = [];
        foreach ($store->ids() as $id) {
            $before[$id] = file_get_contents($store->itemPath($id));
        }

        $output = $this->brief($role, $json);
        foreach ([self::PRIVATE_METADATA, self::PROGRESS, self::RELATED_CLAIM] as $sentinel) {
            self::assertStringNotContainsString($sentinel, $output);
        }

        if ($json) {
            $packet = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            $expected = [
                'item' => [
                    'id' => 'T-002', 'kind' => 'task', 'parent' => 'E-001',
                    'title' => 'Independent deliverable', 'status' => 'in-progress',
                    'phase' => 'implement', 'priority' => 3,
                    'depends_on' => ['T-001'], 'owns' => ['src/deliverable.php'],
                    'artifacts' => ['evidence/target.md'], 'outcome' => 'Observable outcome.',
                    'scope' => ['in' => ['Included work.'], 'out' => ['Excluded work.']],
                    'acceptance' => ['First criterion.', 'Second criterion.'],
                ],
                'role' => $role,
                'approval' => 'MALFORMED (inspect recorded approval)',
                'design_approval' => 'none',
                'approval_provenance' => null,
                'design_approval_provenance' => null,
                'dependencies' => ['T-001 (done)'],
                'upstream_artifacts' => ['T-001' => ['evidence/upstream.md']],
                'plan' => 'Bounded approach.', 'design' => 'Required design.',
                'design_sections' => ['Required design.'],
                'parent_design' => 'Parent architecture.',
                'decisions' => 'Recorded decision.',
                'deliverable_paths' => ['src/deliverable.php'],
                'design_presence' => 'present',
                'implementation_start_warning' => null,
                'parent_design_present' => true,
            ];
            if ($role === 'explorer') {
                $expected['output_target'] = '.workflow/items/T-002/outputs/';
            }
            if ($role !== 'verifier') {
                $expected['item']['last_result'] = [
                    'role' => 'worker', 'status' => 'done', 'finding' => self::CLAIM,
                    'decision' => self::DECISION,
                ];
            }
            $expected['routine_assessment'] = 'absent; malformed approval metadata; inspect the record and applicable restrictions.';
            $expected['plan_advisory'] = null;
            $expected['epic_design_advisory'] = null;
            if ($role === 'worker') {
                $expected['coordination_notice'] = 'Packet access is not permission; honor applicable user, host, external and run restrictions.';
                $expected['active_overlaps'] = [];
                $expected['ownership_notice'] = 'Check actual writers, including dependency-ordered work; overlap warnings are not locks.';
                $expected['history_warnings'] = [
                    'malformed scope approval metadata; inspect the record and applicable restrictions.',
                    'no Design approval recorded; check applicable authority and gates.',
                ];
            }
            self::assertSame($expected, $packet);
        } else {
            foreach ([
                'T-002 · Independent deliverable', 'kind: task', 'status: in-progress',
                'phase: implement', 'priority: 3', 'role: '.$role, 'parent: E-001',
                'approval: MALFORMED (inspect recorded approval)',
                'depends: T-001 (done)', 'owns: src/deliverable.php',
                'outcome: Observable outcome.', 'scope in: Included work.',
                'scope out: Excluded work.', '1. First criterion.', '2. Second criterion.',
                "plan:\n  Bounded approach.", "design:\n  Required design.",
                "parent design:\n  Parent architecture.", "decisions:\n  Recorded decision.",
                "artifacts:\n  - evidence/target.md", 'T-001: evidence/upstream.md',
            ] as $retained) {
                self::assertStringContainsString($retained, $output);
            }
            if ($role === 'explorer') {
                self::assertStringContainsString('write: .workflow/items/T-002/outputs/', $output);
            } else {
                self::assertStringNotContainsString('write:', $output);
            }
        }

        if ($role === 'verifier') {
            self::assertStringNotContainsString(self::CLAIM, $output);
            self::assertStringNotContainsString('last_result', $output);
            self::assertStringNotContainsString('last result:', $output);
            if (!$json) {
                self::assertStringContainsString('producer claim: omitted', $output);
            }
        } else {
            self::assertStringContainsString(self::CLAIM, $output);
        }

        foreach ($before as $id => $bytes) {
            self::assertSame($bytes, file_get_contents($store->itemPath($id)));
        }
        self::assertSame($this->data['unknown_metadata'], $store->load('T-002')->extra['unknown_metadata']);
    }

    public static function nonVerifierRoles(): iterable
    {
        foreach (['orchestrator', 'explorer', 'worker'] as $role) {
            yield $role => [$role];
        }
    }

    #[DataProvider('nonVerifierRoles')]
    public function testReceiptSummaryIsBoundedAndSharedByBothFormats(string $role): void
    {
        $this->data['last_result']['finding'] = "  pociągi\n".str_repeat('ź', 140).'UNBOUNDED_TAIL';
        $this->put($this->data, $this->body);
        $packet = json_decode($this->brief($role, true), true, flags: JSON_THROW_ON_ERROR);
        $finding = 'pociągi '.str_repeat('ź', 91).'…';
        self::assertSame([
            'role' => 'worker', 'status' => 'done', 'finding' => $finding,
            'decision' => self::DECISION,
        ], $packet['item']['last_result']);
        self::assertSame(100, mb_strlen($packet['item']['last_result']['finding']));
        $text = $this->brief($role, false);
        self::assertStringContainsString('last result: worker · done — '.$finding.' · decision: '.self::DECISION, $text);
        self::assertStringNotContainsString('UNBOUNDED_TAIL', $text);
        self::assertStringNotContainsString(self::PRIVATE_METADATA, $text);
    }

    #[DataProvider('nonVerifierRoles')]
    public function testReceiptSubpacketCannotSerializeArbitraryNestedValues(string $role): void
    {
        $this->data['last_result'] = [
            'role' => ['unknown_metadata' => self::PRIVATE_METADATA],
            'status' => ['unknown_metadata' => self::PRIVATE_METADATA],
            'finding' => ['unknown_metadata' => self::PRIVATE_METADATA],
            'decision' => ['unknown_metadata' => self::PRIVATE_METADATA],
            'item' => $this->data,
        ];
        $this->put($this->data, $this->body);
        $json = $this->brief($role, true);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['role' => '?', 'status' => '?', 'finding' => ''], $packet['item']['last_result']);
        self::assertStringNotContainsString(self::PRIVATE_METADATA, $json);
        $text = $this->brief($role, false);
        self::assertStringContainsString('last result: ? · ? — ', $text);
        self::assertStringNotContainsString(self::PRIVATE_METADATA, $text);
    }

    #[DataProvider('rolesAndFormats')]
    public function testAbsentReceiptIsNotInvented(string $role, bool $json): void
    {
        unset($this->data['last_result']);
        $this->put($this->data, $this->body);
        $output = $this->brief($role, $json);
        self::assertStringNotContainsString('last_result', $output);
        self::assertStringNotContainsString('last result:', $output);
    }

    public function testVerifierDoesNotCensorApprovedNarrative(): void
    {
        $this->put($this->data, "## Plan\n\n".self::CLAIM."\n\n## Design\n\n".self::CLAIM
            ."\n\n## Progress\n\n".self::PROGRESS."\n\n## Decisions\n\n".self::CLAIM);
        $packet = json_decode($this->brief('verifier', true), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::CLAIM, $packet['plan']);
        self::assertSame(self::CLAIM, $packet['design']);
        self::assertSame(self::CLAIM, $packet['decisions']);
        self::assertArrayNotHasKey('last_result', $packet['item']);
        self::assertStringContainsString(self::CLAIM, $this->brief('verifier', false));
    }

    public function testDesignApprovalLabelMirrorsTheApprovalLabelInBothFormats(): void
    {
        $this->data['design_approval'] = [
            'at' => '2026-10-21T00:00:00+00:00', 'by' => 'designer',
            'design_hash' => Item::fromArray($this->data, $this->body)->designHash(),
        ];
        $this->put($this->data, $this->body);

        $packet = json_decode($this->brief('orchestrator', true), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('current (designer, 2026-10-21T00:00:00+00:00)', $packet['design_approval']);
        self::assertStringContainsString(
            'design_approval: current (designer, 2026-10-21T00:00:00+00:00)',
            $this->brief('orchestrator', false),
        );

        // A Design change stales the design label while the scope label keeps
        // reporting the independent scope approval.
        $this->put($this->data, str_replace('Required design.', 'Changed design.', $this->body));
        $packet = json_decode($this->brief('orchestrator', true), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('STALE (recorded approval does not cover current Design)', $packet['design_approval']);
        self::assertStringContainsString('STALE (recorded approval does not cover current Design)', $this->brief('orchestrator', false));
        self::assertSame('MALFORMED (inspect recorded approval)', $packet['approval']);
    }

    public function testCurrentRoutineWorkerPlanWarningIsAdvisory(): void
    {
        $application = new Application();
        $application->setAutoExit(false);
        $run = function (array $input) use ($application): string {
            $output = new BufferedOutput();
            $exit = $application->run(new ArrayInput(['--project' => $this->root] + $input), $output);
            $text = $output->fetch();
            self::assertSame(0, $exit, $text);

            return $text;
        };
        $run(['command' => 'new', 'title' => 'Routine result', '--routine' => true,
            '--standalone-reason' => 'Fixture', '--owns' => ['routine.txt']]);
        $run(['command' => 'set', 'id' => 'T-003', 'assignments' => ['phase=design']]);

        foreach (['todo', 'in-progress'] as $status) {
            if ($status === 'in-progress') {
                $run(['command' => 'set', 'id' => 'T-003', 'assignments' => ['status=in-progress']]);
            }
            $input = ['command' => 'brief', 'id' => 'T-003', '--for' => 'worker'];
            $text = $run($input);
            self::assertStringContainsString("plan:\n  (not written yet)", $text);
            self::assertStringContainsString('warning: no Plan recorded; this is advisory, not a CLI prerequisite for delegation; applicable requirements may still apply.', $text);
            self::assertStringNotContainsString('workflow plan T-003" before delegating', $text);
            $packet = json_decode($run($input + ['--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($status, $packet['item']['status']);
            self::assertSame('', $packet['plan']);
            self::assertSame('no Plan recorded; this is advisory, not a CLI prerequisite for delegation; applicable requirements may still apply.', $packet['plan_advisory']);
            self::assertSame('current; not approval or permission', $packet['routine_assessment']);
            self::assertArrayNotHasKey('warning', $packet);
            self::assertStringContainsString('warning: no Plan recorded; this is advisory, not a CLI prerequisite for delegation; applicable requirements may still apply.',
                $run(['command' => 'brief', 'id' => 'T-003', '--for' => 'explorer']));
        }
    }

    public function testAllRolesExposePrimaryAndOrderedDuplicateDesigns(): void
    {
        $this->put($this->data, "## Plan\n\nP\n\n## Design\n\n## Progress\n\nHistory\n\n## Design\n\nLater <info>literal</info>\n");
        foreach (['orchestrator', 'explorer', 'worker', 'verifier'] as $role) {
            $packet = json_decode($this->brief($role, true), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('', $packet['design']);
            self::assertSame(['', 'Later <info>literal</info>'], $packet['design_sections']);
            self::assertSame('missing', $packet['design_presence']);
            self::assertSame('no syntactically present Design; participating implementation starts require one; design work remains possible.', $packet['implementation_start_warning']);
            $text = $this->brief($role, false);
            self::assertStringContainsString('design_presence: missing', $text);
            self::assertStringContainsString('additional design section 2:', $text);
            self::assertStringContainsString('Later <info>literal</info>', $text);
        }
    }

    public function testNonRoutineWorkerHasFactualPlanAdvisory(): void
    {
        $this->put($this->data, "## Design\n\nRequired design.");
        self::assertStringContainsString('warning: no Plan recorded; this is advisory, not a CLI prerequisite for delegation; applicable requirements may still apply.',
            $this->brief('worker', false));
    }

    public function testWorkerBriefReportsMissingDesignApprovalInBothFormats(): void
    {
        $this->data['status'] = 'todo';
        $this->put($this->data, $this->body);

        [$exit, $text] = $this->refused('worker', false);
        self::assertSame(0, $exit, $text);
        self::assertStringContainsString('design_approval: none', $text);
        self::assertStringContainsString('Packet access is not permission', $text);

        [$exit, $json] = $this->refused('worker', true);
        self::assertSame(0, $exit, $json);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('none', $packet['design_approval']);
        self::assertSame('Required design.', $packet['design']);
        self::assertSame(['Required design.'], $packet['design_sections']);
        self::assertStringContainsString('Packet access is not permission', $packet['coordination_notice']);

        foreach (['orchestrator', 'explorer', 'verifier'] as $role) {
            // Other roles keep their packet; brief() asserts the zero exit.
            $this->brief($role, false);
        }
    }

    /** @return array{0: int, 1: string} */
    private function refused(string $role, bool $json): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput([
            '--project' => $this->root, 'command' => 'brief', 'id' => 'T-002',
            '--for' => $role, '--json' => $json,
        ]), $output);

        return [$exit, $output->fetch()];
    }
}
