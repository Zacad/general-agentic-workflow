<?php

declare(strict_types=1);

namespace Workflow\Tests\Validate;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\Approval;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Domain\Kind;
use Workflow\Domain\Phase;
use Workflow\Domain\Status;
use Workflow\Store\ItemStore;
use Workflow\Store\ProjectInitializer;
use Workflow\Tests\WorkflowTestCase;
use Workflow\Validate\ItemValidator;

final class ItemValidatorTest extends WorkflowTestCase
{
    private ItemStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        (new ProjectInitializer(dirname(__DIR__, 2).'/templates'))->initialize($this->root, 'test');
        $this->store = new ItemStore($this->root);
    }

    private function make(string $id, Kind $kind, ?string $parent = null): Item
    {
        $now = '2026-01-01T00:00:00+00:00';
        $item = new Item(
            id: $id,
            kind: $kind,
            parent: $parent,
            title: 'Item '.$id,
            status: Status::Todo,
            phase: Phase::Explore,
            priority: 2,
            dependsOn: [],
            owns: [],
            artifacts: [],
            approval: null,
            lastResult: null,
            verifiedAt: null,
            created: $now,
            updated: $now,
            outcome: 'Outcome '.$id,
            scopeIn: [],
            scopeOut: [],
            acceptance: ['criterion'],
            body: "## Plan\n\n## Progress\n",
        );
        $item->approval = new Approval($now, 'test', $item->scopeHash());

        return $item;
    }

    /** Deliberately bypass supported writes to exercise legacy diagnostics. */
    private function writeRaw(Item $item): void
    {
        $directory = dirname($this->store->itemPath($item->id));
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($item->toArray(), $item->body));
    }

    public function testValidProjectPasses(): void
    {
        $this->store->create($this->make('E-001', Kind::Epic));
        $this->store->create($this->make('T-001', Kind::Task, 'E-001'));
        $this->store->create($this->make('S-001', Kind::Subtask, 'T-001'));

        $result = (new ItemValidator($this->store))->validate();

        self::assertSame([], $result->errors);
    }

    public function testDependencyCycleIsDetected(): void
    {
        $first = $this->make('T-001', Kind::Task);
        $first->dependsOn = ['T-002'];
        $second = $this->make('T-002', Kind::Task);
        $second->dependsOn = ['T-001'];
        $this->writeRaw($first);
        $this->writeRaw($second);

        $result = (new ItemValidator($this->store))->validate();

        self::assertNotEmpty($result->errors);
        self::assertStringContainsString('Dependency cycle', implode("\n", $result->errors));
    }

    public function testBadParentKindIsDetected(): void
    {
        $this->store->create($this->make('E-001', Kind::Epic));
        $this->writeRaw($this->make('S-001', Kind::Subtask, 'E-001'));

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringContainsString('subtask parent must be a task', implode("\n", $result->errors));
    }

    public function testFullDiagnosticsStillReportRawLegacyStructure(): void
    {
        $this->writeRaw($this->make('T-001', Kind::Epic, 'E-999'));
        $this->writeRaw($this->make('S-001', Kind::Subtask));
        $missing = $this->make('T-002', Kind::Task, 'E-999');
        $missing->dependsOn = ['T-999', 'T-002'];
        $this->writeRaw($missing);
        $self = $this->make('T-003', Kind::Task, 'T-003');
        $this->writeRaw($self);

        $result = (new ItemValidator($this->store))->validate();
        $errors = implode("\n", $result->errors);
        foreach (['id does not match kind epic', 'an epic cannot have a parent', 'a subtask requires a task parent',
            'parent E-999 does not exist', 'dependency T-999 does not exist', 'depends on itself', 'own parent'] as $message) {
            self::assertStringContainsString($message, $errors);
        }
    }

    public function testStandaloneTaskReasonIsStillOnlyGuidance(): void
    {
        $this->store->create($this->make('T-001', Kind::Task));
        $result = (new ItemValidator($this->store))->validate();

        self::assertSame([], $result->errors);
        self::assertStringContainsString('standalone task without standalone_reason', implode("\n", $result->warnings));
    }

    public function testStaleApprovalIsDetected(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $this->store->create($item);

        $loaded = $this->store->load('T-001');
        $loaded->acceptance = ['changed'];
        $this->store->save($loaded);

        $result = (new ItemValidator($this->store))->validate();

        self::assertSame([], $result->errors);
        self::assertStringContainsString('approval is stale', implode("\n", $result->warnings));
    }

    public function testRawEvidenceDiagnosticsAreTypedAndPreserveBothFormats(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $item->status = Status::Done;
        $data = $item->toArray();
        $data['standalone_reason'] = 'fixture';
        $receipt = static fn ($at, $role = 'verifier', $status = 'done'): array =>
            ['role' => $role, 'status' => $status, 'at' => $at];
        $cases = [
            [20261211, $receipt('20261211'), 'malformed or unconfirmed verification'],
            [true, $receipt('1'), 'malformed or unconfirmed verification'],
            ['20261211', $receipt('20261211'), 'malformed or unconfirmed verification'],
            ['2999-01-01T00:00:00Z', $receipt('2999-01-01T00:00:00Z'), 'future and unconfirmed'],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00+00:00'), 'verification is stale'],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'worker'), 'verification is stale'],
            [null, 'legacy scalar receipt', 'malformed recorded receipt metadata'],
        ];
        $dir = $this->root.'/.workflow/items/T-001';
        mkdir($dir, 0777, true);
        $path = $dir.'/item.md';
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'board bytes');
        foreach (['legacy', 'v2'] as $format) {
            foreach ($cases as [$timestamp, $lastResult, $message]) {
                $fixture = $data;
                $fixture['verified_at'] = $timestamp;
                $fixture['last_result'] = $lastResult;
                $raw = $format === 'v2' ? FrontMatter::renderV2($fixture, $item->body) : FrontMatter::render($fixture, $item->body);
                file_put_contents($path, $raw);
                foreach ([false, true] as $json) {
                    $app = new Application(); $app->setAutoExit(false); $out = new BufferedOutput();
                    $exit = $app->run(new ArrayInput(['--project' => $this->root, 'command' => 'validate', '--json' => $json]), $out);
                    $text = $out->fetch();
                    self::assertSame(0, $exit, $text);
                    self::assertStringContainsString($message, $text);
                    if ($json) {
                        self::assertTrue(json_decode($text, true, flags: JSON_THROW_ON_ERROR)['ok']);
                    }
                    self::assertSame($raw, file_get_contents($path));
                    self::assertSame('board bytes', file_get_contents($board));
                }
            }
        }
    }

    public function testDoneTaskWithValidStaleHumanApprovalExtensionIsWarningNotError(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $item->status = Status::Done;
        $data = $item->toArray();
        $data['standalone_reason'] = 'fixture';
        $data['approval']['scope_hash'] = str_repeat('f', 64);
        $data['approval']['legacy'] = ['note' => 'preserve'];
        $dir = $this->root.'/.workflow/items/T-001';
        mkdir($dir, 0777, true);
        $path = $dir.'/item.md';
        $raw = FrontMatter::render($data, $item->body);
        file_put_contents($path, $raw);
        $result = (new ItemValidator($this->store))->validate();
        self::assertSame([], $result->errors);
        self::assertStringContainsString('recorded approval is stale', implode("\n", $result->warnings));
        self::assertSame($raw, file_get_contents($path));
    }

    public static function approvalSeverityCases(): iterable
    {
        $statusCases = [
            'task' => [
                'draft' => [0, 0, 0], 'todo' => [0, 0, 0], 'in-progress' => [0, 0, 0],
                'review' => [0, 0, 0], 'done' => [0, 0, 0], 'cancelled' => [0, 1, 1],
            ],
            'subtask' => [
                'draft' => [0, 0, 0], 'todo' => [0, 0, 0], 'in-progress' => [0, 0, 0],
                'review' => [0, 0, 0], 'done' => [0, 0, 0], 'cancelled' => [0, 1, 1],
            ],
            'epic' => [
                'draft' => [0, 1, 0], 'todo' => [0, 1, 0], 'in-progress' => [1, 1, 0],
                'review' => [0, 1, 0], 'done' => [1, 1, 0], 'cancelled' => [0, 1, 0],
            ],
        ];
        foreach ($statusCases as $kind => $statuses) {
            foreach ($statuses as $status => [$missingScopeError, $staleScopeError, $staleDesignError]) {
                foreach (['approval', 'design_approval'] as $field) {
                    foreach (['missing', 'scalar', 'malformed-map', 'malformed-current-hash', 'stale', 'current'] as $variant) {
                        $expected = $field === 'approval'
                            ? match ($variant) {
                                'missing', 'scalar' => $missingScopeError,
                                'malformed-map', 'stale' => $staleScopeError,
                                default => 0,
                            }
                            : (in_array($variant, ['malformed-map', 'stale'], true) ? $staleDesignError : 0);
                        if ($kind !== 'epic' && $status === 'done' && $field === 'approval'
                            && in_array($variant, ['scalar', 'malformed-map'], true)) {
                            $expected = 1;
                        }
                        yield "$kind $status $field $variant" => [$kind, $status, $field, $variant, $expected];
                    }
                }
            }
        }
    }

    #[DataProvider('approvalSeverityCases')]
    public function testApprovalSeverityAndHistoryAcrossKindsAndStatuses(string $kind, string $status, string $field, string $variant, int $expectedExit): void
    {
        $id = match ($kind) { 'task' => 'T-001', 'subtask' => 'S-001', default => 'E-001' };
        if ($kind === 'subtask') {
            $parent = ['id' => 'T-900', 'kind' => 'task', 'title' => 'Parent', 'status' => 'draft', 'standalone_reason' => 'fixture'];
            $directory = $this->root.'/.workflow/items/T-900';
            mkdir($directory, 0777, true);
            file_put_contents($directory.'/item.md', FrontMatter::render($parent, ''));
        }
        $data = ['id' => $id, 'kind' => $kind, 'title' => 'Fixture', 'status' => $status,
            'phase' => 'verify', 'standalone_reason' => 'fixture'];
        if ($kind === 'subtask') {
            $data['parent'] = 'T-900';
        }
        $body = "## Design\n\nfixture\n";
        $item = Item::fromArray($data, $body);
        $data['approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'fixture', 'scope_hash' => $item->scopeHash()];
        $key = $field === 'approval' ? 'scope_hash' : 'design_hash';
        $hash = $field === 'approval' ? $item->scopeHash() : $item->designHash();
        if ($variant === 'missing') {
            unset($data[$field]);
        } elseif ($variant === 'scalar') {
            $data[$field] = 'bad';
        } elseif ($variant === 'malformed-map') {
            $data[$field] = ['at' => '', 'by' => 'human', $key => 'bad'];
        } elseif ($variant === 'malformed-current-hash') {
            $data[$field] = ['at' => '', 'by' => 'human', $key => $hash];
        } else {
            $data[$field] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'fixture',
                $key => $variant === 'stale' ? str_repeat('f', 64) : $hash];
        }
        $dir = $this->root.'/.workflow/items/'.$id;
        mkdir($dir, 0777, true);
        $path = $dir.'/item.md';
        file_put_contents($path, FrontMatter::render($data, $body));
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, "fixture board\n");
        $before = file_get_contents($path);
        $application = new Application();
        $application->setAutoExit(false);
        foreach ([false, true] as $json) {
            $output = new BufferedOutput();
            $exit = $application->run(new ArrayInput([
                '--project' => $this->root, 'command' => 'validate', '--json' => $json,
            ]), $output);
            $text = $output->fetch();
            self::assertSame($expectedExit, $exit, $text);
            $decoded = $json ? json_decode($text, true, flags: JSON_THROW_ON_ERROR) : null;
            if ($json) {
                self::assertSame($expectedExit === 0, $decoded['ok']);
            }
            if (in_array($variant, ['scalar', 'malformed-map', 'malformed-current-hash'], true)) {
                self::assertStringContainsString('malformed approval metadata', $text);
                self::assertStringNotContainsString('direct automated history recorded', $text);
            }
            if ($expectedExit === 1) {
                $expected = $field === 'design_approval' ? 'design approval is stale'
                    : (in_array($variant, ['missing', 'scalar'], true) ? $status.' without approval' : 'approval is stale');
                self::assertStringContainsString($expected, $json ? implode("\n", $decoded['errors']) : $text);
            }
            if ($variant === 'stale' && $kind !== 'epic' && (in_array($status, ['draft', 'todo', 'in-progress', 'review'], true)
                || ($status === 'done' && $field === 'approval'))) {
                $expected = $field === 'approval' ? 'recorded approval is stale' : 'recorded Design approval is stale';
                self::assertStringContainsString($expected, $json ? implode("\n", $decoded['warnings']) : $text);
            }
            if ($variant === 'missing' && $kind !== 'epic' && (in_array($status, ['todo', 'in-progress'], true)
                || ($status === 'done' && $field === 'approval'))) {
                $expected = $field === 'approval' ? 'no scope approval recorded' : 'no Design approval recorded';
                self::assertStringContainsString($expected, $json ? implode("\n", $decoded['warnings']) : $text);
            }
        }
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput([
            '--project' => $this->root, 'command' => 'brief', 'id' => $id, '--for' => 'verifier', '--json' => true,
        ]), $output);
        $text = $output->fetch();
        self::assertSame(0, $exit, $text);
        $packet = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        $label = $packet[$field];
        if (in_array($variant, ['scalar', 'malformed-map', 'malformed-current-hash'], true)) {
            self::assertSame('MALFORMED (inspect recorded approval)', $label);
        } elseif ($variant === 'missing') {
            self::assertSame('none', $label);
        } elseif ($variant === 'stale') {
            self::assertStringStartsWith('STALE (recorded approval does not cover current ', $label);
        } else {
            self::assertStringStartsWith('current (fixture, ', $label);
        }
        self::assertNull($packet[$field.'_provenance']);
        self::assertSame($before, file_get_contents($path));
        self::assertSame("fixture board\n", file_get_contents($board));
    }

    public static function mixedApprovalHistoryCases(): iterable
    {
        yield 'open malformed scope' => ['in-progress', 'approval', 0];
        yield 'done malformed scope' => ['done', 'approval', 1];
        yield 'cancelled malformed scope' => ['cancelled', 'approval', 1];
        yield 'open malformed Design' => ['in-progress', 'design_approval', 0];
        yield 'done malformed Design' => ['done', 'design_approval', 0];
        yield 'cancelled malformed Design' => ['cancelled', 'design_approval', 1];
    }

    #[DataProvider('mixedApprovalHistoryCases')]
    public function testMalformedAndValidAutomatedApprovalKeepTheirDistinctHistory(string $status, string $malformed, int $expectedExit): void
    {
        $data = ['id' => 'T-001', 'kind' => 'task', 'title' => 'Fixture', 'status' => $status,
            'phase' => 'verify', 'standalone_reason' => 'fixture'];
        $body = "## Design\n\nfixture\n";
        $item = Item::fromArray($data, $body);
        $valid = $malformed === 'approval' ? 'design_approval' : 'approval';
        $validKey = $valid === 'approval' ? 'scope_hash' : 'design_hash';
        $malformedKey = $malformed === 'approval' ? 'scope_hash' : 'design_hash';
        $run = 'R-'.str_repeat('a', 32);
        $data[$valid] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'automated',
            $validKey => $valid === 'approval' ? $item->scopeHash() : $item->designHash(),
            'provenance' => ['kind' => 'automated', 'run_id' => $run]];
        $data[$malformed] = ['at' => '', 'by' => 'human', $malformedKey => 'bad'];
        $dir = $this->root.'/.workflow/items/T-001';
        mkdir($dir, 0777, true);
        $path = $dir.'/item.md';
        file_put_contents($path, FrontMatter::render($data, $body));
        $before = file_get_contents($path);
        file_put_contents($this->root.'/.workflow/board.html', "fixture board\n");
        $app = new Application();
        $app->setAutoExit(false);
        foreach ([
            ['command' => 'validate', '--json' => true],
            ['command' => 'brief', 'id' => 'T-001', '--for' => 'verifier', '--json' => true],
        ] as $args) {
            $output = new BufferedOutput();
            $exit = $app->run(new ArrayInput(['--project' => $this->root] + $args), $output);
            $text = $output->fetch();
            self::assertSame($args['command'] === 'validate' ? $expectedExit : 0, $exit, $text);
            $decoded = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            if ($args['command'] === 'validate') {
                self::assertStringContainsString('malformed approval metadata', implode("\n", $decoded['warnings']));
            } else {
                self::assertSame('MALFORMED (inspect recorded approval)', $decoded[$malformed]);
                self::assertStringStartsWith('current (automated, ', $decoded[$valid]);
                self::assertSame($run, $decoded[$valid.'_provenance']['run_id']);
                self::assertStringNotContainsString('direct automated history recorded', $decoded['routine_assessment']);
            }
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame("fixture board\n", file_get_contents($this->root.'/.workflow/board.html'));
    }

    public function testUnexpectedFileIsDetected(): void
    {
        $this->store->create($this->make('T-001', Kind::Task));
        file_put_contents($this->store->itemsDir().'/T-001/notes.txt', 'stray');

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringContainsString('unexpected entry "notes.txt"', implode("\n", $result->errors));
    }

    public function testOwnershipOverlapIsReported(): void
    {
        $first = $this->make('T-001', Kind::Task);
        $first->owns = ['src/Store/'];
        $second = $this->make('T-002', Kind::Task);
        $second->owns = ['src/Store/File.php'];
        $this->store->create($first);
        $this->store->create($second);

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringContainsString('parallel overlap', implode("\n", $result->warnings));
    }

    public function testImplementationWithoutPlanIsReported(): void
    {
        $item = $this->make('E-001', Kind::Epic);
        $item->phase = Phase::Implement;
        $this->store->create($item);

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringContainsString('implement without a plan', implode("\n", $result->warnings));

        $item->body = "## Plan\n\n1. Do the work.\n\n## Progress\n";
        $this->store->save($item);

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringNotContainsString('without a plan', implode("\n", $result->warnings));
    }

    public function testImplementationWithoutDesignIsReported(): void
    {
        $item = $this->make('E-001', Kind::Epic);
        $item->phase = Phase::Implement;
        $item->body = "## Plan\n\n1. Do the work.\n\n## Progress\n";
        $this->store->create($item);

        $result = (new ItemValidator($this->store))->validate();
        self::assertStringContainsString('implement without a design', implode("\n", $result->warnings));

        $item->body = "## Plan\n\n1. Do the work.\n\n## Design\n\n1. Design it.\n\n## Progress\n";
        $this->store->save($item);

        $result = (new ItemValidator($this->store))->validate();
        self::assertStringNotContainsString('without a design', implode("\n", $result->warnings));
    }

    public function testOwnershipOverlapIsIgnoredAcrossDependencyChain(): void
    {
        $first = $this->make('T-001', Kind::Task);
        $first->owns = ['src/'];
        $second = $this->make('T-002', Kind::Task);
        $second->owns = ['src/Store/'];
        $second->dependsOn = ['T-001'];
        $this->store->create($first);
        $this->store->create($second);

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringNotContainsString('parallel overlap', implode("\n", $result->warnings));
    }

    public function testItemLocalArtifactPathUnderWorkflowIsAccepted(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $item->artifacts = ['items/T-001/outputs/x.md'];
        $this->store->create($item);

        $outputDirectory = $this->store->itemsDir().'/T-001/outputs';
        mkdir($outputDirectory, 0777, true);
        file_put_contents($outputDirectory.'/x.md', 'x');

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringNotContainsString('artifact not found', implode("\n", $result->warnings));
    }

    public function testTemplateDocumentsWarnOnlyWhenAnEpicExists(): void
    {
        $workflow = $this->store->workflowDir();
        // Marker-only copy (new scaffold) and a legacy copy without the marker.
        file_put_contents($workflow.'/PRD.md', "<!-- workflow:unfilled-template -->\n# PRD\n\n## Goals\n\n1. ...\n");
        file_put_contents($workflow.'/Architecture.md', "# Architecture\n\nReplace the placeholders.\n");

        $this->store->create($this->make('T-001', Kind::Task));
        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringNotContainsString('template placeholders', $warnings);

        $this->store->create($this->make('E-001', Kind::Epic));
        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringContainsString(
            '.workflow/PRD.md still contains template placeholders; record product truth there'
            ." (fill moment: before the first epic's scope approval; epics: E-001).",
            $warnings,
        );
        self::assertStringContainsString(
            '.workflow/Architecture.md still contains template placeholders; record product truth there'
            .' (fill moment: at epic design; epics: E-001).',
            $warnings,
        );

        // Filled documents are silent, including with epics present.
        file_put_contents($workflow.'/PRD.md', "# PRD\n\nFilled truth.\n\n## Goals\n\n1. Ship.\n");
        file_put_contents($workflow.'/Architecture.md', "# Architecture\n\nFilled shape.\n");
        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringNotContainsString('template placeholders', $warnings);
    }

    public function testCancelledEpicsDoNotTriggerTemplateDocumentWarnings(): void
    {
        $cancelled = $this->make('E-001', Kind::Epic);
        $cancelled->status = Status::Cancelled;
        $this->store->create($cancelled);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);

        self::assertStringNotContainsString('template placeholders', $warnings);
    }

    public function testExplorerReceiptPredatingApprovalIsWarned(): void
    {
        $item = $this->make('E-001', Kind::Epic);
        $item->approval = new Approval('2026-01-01T00:00:00+00:00', 'test', $item->scopeHash());
        $item->body = "## Plan\n\n## Progress\n\n"
            ."- 2025-12-31T23:59:59+00:00 · explorer · done\n  Finding: Early evidence.\n\n"
            ."- not-an-iso-date · explorer · done\n  Finding: Unparsed timestamps never compare.\n";
        $this->store->create($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);

        self::assertStringContainsString(
            'E-001: explorer receipt predates approval (2025-12-31T23:59:59+00:00); discovery ran before the epic was approved.',
            $warnings,
        );
        self::assertSame(1, substr_count($warnings, 'explorer receipt predates approval'));
    }

    public function testExplorerReceiptAfterApprovalIsSilent(): void
    {
        $item = $this->make('E-001', Kind::Epic);
        $item->body = "## Plan\n\n## Progress\n\n- 2026-01-01T00:00:01+00:00 · explorer · done\n  Finding: Later evidence.\n";
        $this->store->create($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);

        self::assertStringNotContainsString('explorer receipt predates approval', $warnings);
    }

    public function testOpenChildWithoutParentDesignIsWarned(): void
    {
        $this->store->create($this->make('E-001', Kind::Epic));
        $this->store->create($this->make('T-001', Kind::Task, 'E-001'));

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringContainsString('T-001: parent E-001 has no recorded Design (canonical scope map).', $warnings);

        $epic = $this->store->load('E-001');
        $epic->body = "## Plan\n\n## Design\n\nScope map: T-001.\n\n## Progress\n";
        $this->store->save($epic);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringNotContainsString('no recorded Design', $warnings);
    }

    public function testWorkerArtifactsOutsideOwnsAreWarnedAndOtherRolesAreNot(): void
    {
        mkdir($this->root.'/src', 0777, true);
        file_put_contents($this->root.'/src/deliverable.md', 'owned work');
        file_put_contents($this->root.'/stray.md', 'unowned work');
        $outputDirectory = $this->store->itemsDir().'/T-001/outputs';
        mkdir($outputDirectory, 0777, true);
        file_put_contents($outputDirectory.'/evidence.md', 'evidence');

        $item = $this->make('T-001', Kind::Task);
        $item->status = Status::InProgress;
        $item->owns = ['src/'];
        $item->artifacts = [
            'src/deliverable.md',
            'stray.md',
            '.workflow/items/T-001/outputs/evidence.md',
            'https://example.test/report',
        ];
        $item->lastResult = [
            'at' => '2026-01-01T00:00:00+00:00', 'role' => 'worker', 'status' => 'done', 'finding' => 'Worked.',
        ];
        $this->store->create($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringContainsString(
            'T-001: artifact stray.md is outside owns (was it written? add to owns via set, or correct the artifact).',
            $warnings,
        );
        self::assertStringNotContainsString('src/deliverable.md is outside owns', $warnings);
        self::assertStringNotContainsString('evidence.md is outside owns', $warnings);

        // A non-producer artifact reference is upstream evidence, not a write.
        $item->lastResult['role'] = 'explorer';
        $this->store->save($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringNotContainsString('outside owns', $warnings);
    }

    public function testOpenApprovalWithoutConfirmationQuoteIsWarned(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $this->store->create($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringContainsString(
            'T-001: approval has no recorded confirmation quote; source is legacy/unspecified.',
            $warnings,
        );

        $item->approval = new Approval($item->approval->at, 'test', $item->scopeHash(), 'Yes, approve this scope.');
        $this->store->save($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringNotContainsString('no recorded confirmation quote', $warnings);
    }

    public function testDesignApprovalDiagnosticsMirrorScopeApprovals(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $this->store->create($item);

        // Todo without a design block: warning only.
        $result = (new ItemValidator($this->store))->validate();
        self::assertSame([], $result->errors);
        self::assertStringContainsString('T-001: no Design approval recorded', implode("\n", $result->warnings));

        // In-progress without a design block: warning.
        $loaded = $this->store->load('T-001');
        $loaded->status = Status::InProgress;
        $this->store->save($loaded);
        $result = (new ItemValidator($this->store))->validate();
        self::assertSame([], $result->errors);
        self::assertStringContainsString('T-001: no Design approval recorded', implode("\n", $result->warnings));

        // A current design approval with a quote silences both.
        $loaded = $this->store->load('T-001');
        $loaded->designApproval = Approval::forDesign('2026-01-01T00:00:00+00:00', 'test', $loaded->designHash(), 'Design approved.');
        $this->store->save($loaded);
        $result = (new ItemValidator($this->store))->validate();
        self::assertStringNotContainsString('design approval', implode("\n", array_merge($result->errors, $result->warnings)));

        // A Design change stales the record with the approve hint.
        $loaded = $this->store->load('T-001');
        $loaded->body = "## Plan\n\n## Design\n\nChanged design\n\n## Progress\n";
        $this->store->save($loaded);
        $result = (new ItemValidator($this->store))->validate();
        self::assertStringContainsString(
            'T-001: recorded Design approval is stale (Design changed)',
            implode("\n", $result->warnings),
        );
    }

    public function testDoneItemsStayFineWithoutADesignApprovalBlock(): void
    {
        $done = $this->make('T-001', Kind::Task);
        $done->status = Status::Done;
        $done->lastResult = ['at' => '2026-01-01T00:00:00+00:00', 'role' => 'verifier', 'status' => 'done', 'finding' => 'Checked.'];
        $done->verifiedAt = '2026-01-01T00:00:00+00:00';
        // Raw legacy write: store routes cannot mint completion proof.
        $this->writeRaw($done);

        $result = (new ItemValidator($this->store))->validate();

        self::assertStringNotContainsString('T-001', implode("\n", $result->errors));
        self::assertStringNotContainsString('design approval', implode("\n", array_merge($result->errors, $result->warnings)));
    }

    public function testOpenDesignApprovalWithoutConfirmationQuoteIsWarned(): void
    {
        $item = $this->make('T-001', Kind::Task);
        $item->designApproval = Approval::forDesign('2026-01-01T00:00:00+00:00', 'test', $item->designHash());
        $this->store->create($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringContainsString(
            'T-001: design approval has no recorded confirmation quote; source is legacy/unspecified.',
            $warnings,
        );

        $item->designApproval = Approval::forDesign($item->designApproval->at, 'test', $item->designHash(), 'Yes, this design.');
        $this->store->save($item);

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);
        self::assertStringNotContainsString('design approval has no recorded confirmation quote', $warnings);
    }

    /**
     * After `workflow migrate`, items live at nested paths and parent item
     * directories legitimately contain child item directories. The validator
     * must find them and not call those children "unexpected entries".
     */
    public function testHierarchicalLayoutValidatesCleanly(): void
    {
        // Create the epic flat first, then place its task as a nested child
        // manually to mimic post-migration disk layout.
        $this->store->create($this->make('E-001', Kind::Epic));
        $task = $this->make('T-001', Kind::Task, 'E-001');
        $nestedDir = $this->store->itemsDir().'/E-001/T-001';
        mkdir($nestedDir, 0777, true);
        file_put_contents($nestedDir.'/item.md', FrontMatter::render($task->toArray(), $task->body));
        // Give the epic an outputs/ directory and a child item directory —
        // both are legal entries in a parent item directory.
        mkdir($this->store->itemsDir().'/E-001/outputs', 0777, true);

        $result = (new ItemValidator($this->store))->validate();

        $errors = implode("\n", $result->errors);
        self::assertStringNotContainsString('unreadable', $errors);
        self::assertStringNotContainsString('unexpected entry', $errors);
        self::assertStringNotContainsString('item.md is missing', $errors);
    }

    public function testStrayFileInsideNestedItemDirectoryIsStillDetected(): void
    {
        $this->store->create($this->make('E-001', Kind::Epic));
        $task = $this->make('T-001', Kind::Task, 'E-001');
        $nestedDir = $this->store->itemsDir().'/E-001/T-001';
        mkdir($nestedDir, 0777, true);
        file_put_contents($nestedDir.'/item.md', FrontMatter::render($task->toArray(), $task->body));
        file_put_contents($nestedDir.'/notes.txt', 'stray');

        $errors = implode("\n", (new ItemValidator($this->store))->validate()->errors);

        self::assertStringContainsString('T-001: unexpected entry "notes.txt"', $errors);
    }

    public function testArtifactResolvesInsideNestedItemDirectory(): void
    {
        $this->store->create($this->make('E-001', Kind::Epic));
        $task = $this->make('T-001', Kind::Task, 'E-001');
        $nestedDir = $this->store->itemsDir().'/E-001/T-001';
        mkdir($nestedDir.'/outputs', 0777, true);
        file_put_contents($nestedDir.'/outputs/evidence.md', 'evidence');
        $task->artifacts = ['outputs/evidence.md'];
        file_put_contents($nestedDir.'/item.md', FrontMatter::render($task->toArray(), $task->body));

        $warnings = implode("\n", (new ItemValidator($this->store))->validate()->warnings);

        self::assertStringNotContainsString('artifact not found: outputs/evidence.md', $warnings);
    }
}
