<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use Workflow\Console\Application;
use Workflow\Domain\Approval;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Read\ProjectView;
use Workflow\Store\ItemStore;
use Workflow\Validate\ItemValidator;
use Workflow\Tests\WorkflowTestCase;

final class CoordinationProjectionTest extends WorkflowTestCase
{
    private const AT = '2026-10-21T00:00:00+00:00';

    private function runCli(array $input): string
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput(['--project' => $this->root] + $input), $output);
        $text = $output->fetch();
        self::assertSame(0, $exit, $text);

        return $text;
    }

    /** Raw fixtures isolate read projections from the independently tested write policy. */
    private function seed(): array
    {
        $expected = ['drafts' => [], 'active' => [], 'ready' => [], 'waiting' => [], 'decisions' => [], 'done' => [], 'cancelled' => []];
        foreach ([
            ['drafts', 'draft', 0, 8],
            ['active', 'in-progress', 100, 13],
            ['ready', 'todo', 200, 23],
            ['waiting', 'todo', 300, 9],
            ['done', 'done', 400, 12],
            ['cancelled', 'cancelled', 500, 11],
        ] as [$group, $status, $base, $count]) {
            for ($index = 1; $index <= $count; $index++) {
                $id = sprintf('T-%03d', $base + $index);
                $data = [
                    'id' => $id, 'kind' => 'task', 'title' => $group.' item '.$id, 'status' => $status,
                    'standalone_reason' => 'Independent projection fixture.', 'updated' => self::AT,
                    'depends_on' => $group === 'waiting' ? ['T-101'] : [],
                ];
                $decision = ($group === 'active' && $index <= 7) || ($group === 'ready' && $index <= 2)
                    || ($group === 'waiting' && $index <= 3);
                if ($decision) {
                    $data['last_result'] = [
                        'at' => self::AT, 'role' => 'worker', 'status' => 'needs-decision',
                        'finding' => 'Question for '.$id, 'decision' => 'Choose for '.$id,
                    ];
                    $expected['decisions'][] = $id;
                } elseif ($status === 'done') {
                    $data['last_result'] = ['at' => self::AT, 'role' => 'verifier', 'status' => 'done', 'finding' => 'Checked.'];
                    $data['verified_at'] = self::AT;
                }
                if ($status !== 'draft') {
                    $data['approval'] = (new Approval(self::AT, 'user', Item::fromArray($data, '')->scopeHash()))->toArray();
                }
                if ($group === 'ready' || $group === 'active') {
                    // Readiness and the in-progress validation diagnostic both
                    // include the design gate; these projection fixtures
                    // predate it.
                    $data['design_approval'] = Approval::forDesign(self::AT, 'user', hash('sha256', ''))->toArray();
                }
                $directory = $this->root.'/.workflow/items/'.$id;
                mkdir($directory, 0777, true);
                file_put_contents($directory.'/item.md', FrontMatter::render($data, ''));
                $expected[$group][] = $id;
            }
        }

        return $expected;
    }

    private function section(string $text, string $name): string
    {
        $pattern = '/^'.preg_quote($name, '/').' \(\d+\)\n((?:  [^\n]*\n)*)/m';
        self::assertSame(1, preg_match($pattern, $text, $matches), 'Missing section '.$name.': '.$text);

        return $matches[1];
    }

    private function textIds(string $section): array
    {
        preg_match_all('/^  (T-\d+)\b/m', $section, $matches);

        return $matches[1];
    }

    private function jsonIds(array $data, string $group): array
    {
        return array_column($data[$group], in_array($group, ['ready', 'waiting'], true) ? 'item' : 'id');
    }

    private function tree(): array
    {
        $tree = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root.'/.workflow', \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            $tree[substr($file->getPathname(), strlen($this->root))] = $file->isDir() ? null : file_get_contents($file->getPathname());
        }
        ksort($tree);

        return $tree;
    }

    public function testDefaultTextRetainsEveryExistingSectionLimit(): void
    {
        $expected = $this->seed();
        $text = $this->runCli(['command' => 'status']);
        foreach (['drafts' => 5, 'active' => 10, 'ready' => 5, 'waiting' => 5, 'decisions' => 5] as $group => $limit) {
            $section = $this->section($text, $group);
            self::assertSame(array_slice($expected[$group], 0, $limit), $this->textIds($section), $group);
            self::assertStringContainsString('… and '.(count($expected[$group]) - $limit).' more', $section);
            self::assertStringContainsString($group.' ('.count($expected[$group]).')', $text);
        }
        self::assertDoesNotMatchRegularExpression('/^(done|cancelled) \(/m', $text);
        self::assertStringContainsString('53 open · 12 done · 11 cancelled', $text);
    }

    public function testAllTextHasNoHiddenCapsInAnyCategory(): void
    {
        $expected = $this->seed();
        $text = $this->runCli(['command' => 'status', '--all' => true]);
        foreach ($expected as $group => $ids) {
            self::assertSame($ids, $this->textIds($this->section($text, $group)), $group);
        }
        self::assertStringNotContainsString('… and ', $text);
        self::assertStringContainsString('53 open · 12 done · 11 cancelled', $text);
    }

    public function testDefaultJsonRetainsItsSchemaAndUncappedWorkingSet(): void
    {
        $expected = $this->seed();
        $data = json_decode($this->runCli(['command' => 'status', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['project', 'active', 'drafts', 'review', 'ready', 'waiting', 'decisions', 'counts'], array_keys($data));
        self::assertSame(basename($this->root), $data['project']);
        foreach (['active', 'drafts', 'ready', 'waiting', 'decisions'] as $group) {
            self::assertSame($expected[$group], $this->jsonIds($data, $group), $group);
        }
        self::assertSame(['draft' => 8, 'todo' => 32, 'in-progress' => 13, 'review' => 0, 'done' => 12, 'cancelled' => 11], $data['counts']);
        self::assertArrayNotHasKey('done', $data);
        self::assertArrayNotHasKey('cancelled', $data);
    }

    public function testAllJsonAddsCompleteTerminalGroupsWithoutChangingExistingGroups(): void
    {
        $expected = $this->seed();
        $default = json_decode($this->runCli(['command' => 'status', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        $all = json_decode($this->runCli(['command' => 'status', '--all' => true, '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        foreach ($default as $key => $value) {
            self::assertSame($value, $all[$key], $key);
        }
        foreach ($expected as $group => $ids) {
            self::assertSame($ids, $this->jsonIds($all, $group), $group);
        }
        foreach (['done', 'cancelled'] as $group) {
            foreach ($all[$group] as $item) {
                self::assertSame($group, $item['status']);
                self::assertSame('task', $item['kind']);
            }
        }
    }

    public function testEmptyProjectStillIncludesEmptyTerminalGroupsOnlyWhenRequested(): void
    {
        mkdir($this->root.'/.workflow');
        $default = json_decode($this->runCli(['command' => 'status', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        $all = json_decode($this->runCli(['command' => 'status', '--all' => true, '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $all['done']);
        self::assertSame([], $all['cancelled']);
        unset($all['done'], $all['cancelled']);
        self::assertSame($default, $all);
        self::assertStringContainsString('0 open · 0 done · 0 cancelled', $this->runCli(['command' => 'status', '--all' => true]));
    }

    public function testCoordinationReadsDoNotRewriteRecordsOrGenerateFiles(): void
    {
        $this->seed();
        $before = $this->tree();
        foreach ([
            ['command' => 'status'],
            ['command' => 'status', '--all' => true],
            ['command' => 'status', '--json' => true],
            ['command' => 'status', '--all' => true, '--json' => true],
            ['command' => 'ready', '--all' => true, '--json' => true],
            ['command' => 'validate', '--json' => true],
        ] as $input) {
            $this->runCli($input);
        }
        self::assertSame($before, $this->tree());
    }

    public function testReadyStatusAndBriefShareSyntacticAdvisory(): void
    {
        $this->seed();
        $path = $this->root.'/.workflow/items/T-201/item.md';
        foreach ([
            ["## Design\n<!--\n## Progress\nhidden -->", 'missing'],
            ["## Design\n## Design\nlater", 'missing'],
            ["## Design\n\nTBD", 'present'],
            ["## Design\n\nChosen approach", 'present'],
        ] as [$body, $expected]) {
            $parsed = FrontMatter::parse((string) file_get_contents($path));
            $item = Item::fromArray($parsed['data'], $body);
            $parsed['data']['design_approval'] = Approval::forDesign(self::AT, 'user', $item->designHash())->toArray();
            file_put_contents($path, FrontMatter::render($parsed['data'], $body));
            $ready = json_decode($this->runCli(['command' => 'ready', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            $row = array_values(array_filter($ready, static fn (array $r): bool => $r['id'] === 'T-201'))[0];
            $status = json_decode($this->runCli(['command' => 'status', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            $statusRow = array_values(array_filter($status['ready'], static fn (array $r): bool => $r['item'] === 'T-201'))[0];
            $brief = json_decode($this->runCli(['command' => 'brief', 'id' => 'T-201', '--for' => 'worker', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            foreach ([$row, $statusRow, $brief] as $projection) {
                self::assertSame($expected, $projection['design_presence']);
                self::assertSame($expected === 'missing' ? 'no syntactically present Design; participating implementation starts require one; design work remains possible.' : null, $projection['implementation_start_warning']);
            }
            foreach ([['command' => 'ready', '--all' => true], ['command' => 'status', '--all' => true], ['command' => 'brief', 'id' => 'T-201', '--for' => 'worker']] as $input) {
                self::assertStringContainsString('design_presence: '.$expected, $this->runCli($input));
            }
        }
    }

    public function testValidatorRetainsItsDistinctLegacyDesignWarning(): void
    {
        $this->seed();
        $path = $this->root.'/.workflow/items/T-101/item.md';
        $parsed = FrontMatter::parse((string) file_get_contents($path));
        $parsed['data']['phase'] = 'implement';
        $body = "## Design\n\n<!-- comment only -->\n";
        file_put_contents($path, FrontMatter::render($parsed['data'], $body));
        $store = new ItemStore($this->root);
        $item = $store->load('T-101');
        self::assertSame('missing', ProjectView::designAdvisory($item)['design_presence']);
        self::assertNotSame('', $item->section('Design'));
        $warnings = (new ItemValidator($store))->validate()->warnings;
        self::assertNotContains('T-101: implement without a design; run "workflow design T-101".', $warnings);
        $epic = Item::fromArray(['id' => 'E-999', 'kind' => 'epic'], '');
        self::assertSame('not-applicable', ProjectView::designAdvisory($epic)['design_presence']);
    }

    public static function projectionMatrix(): iterable
    {
        foreach (['task', 'subtask', 'epic'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                foreach (['draft', 'todo', 'in-progress', 'review'] as $status) {
                    foreach (['missing', 'present'] as $presence) {
                        yield "$kind $layout $status $presence" => [$kind, $layout, $status, $presence];
                    }
                }
            }
        }
    }

    #[DataProvider('projectionMatrix')]
    public function testProjectionAgreementAcrossKindStatusAndLayout(string $kind, string $layout, string $status, string $presence): void
    {
        $id = match ($kind) { 'task' => 'T-900', 'subtask' => 'S-900', default => 'E-900' };
        $parent = match ($kind) { 'task' => 'E-901', 'subtask' => 'T-901', default => null };
        foreach ([
            ['E-901', 'epic', null],
            ['T-901', 'task', 'E-901'],
        ] as [$parentId, $parentKind, $parentParent]) {
            $dir = $this->root.'/.workflow/items/'.$parentId;
            mkdir($dir, 0777, true);
            file_put_contents($dir.'/item.md', FrontMatter::render(
                ['id' => $parentId, 'kind' => $parentKind, 'parent' => $parentParent, 'title' => 'Parent'],
                "## Design\n\nParent design\n",
            ));
        }
        $body = $presence === 'present'
            ? "## Design\n\n```c\n# include <stdio.h>\n```\n"
            : "## Design\n\n<!-- only comment -->\n";
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Projection target', 'status' => $status];
        $item = Item::fromArray($data, $body);
        $data['approval'] = (new Approval(self::AT, 'user', $item->scopeHash()))->toArray();
        if ($kind !== 'epic') {
            $data['design_approval'] = Approval::forDesign(self::AT, 'user', $item->designHash())->toArray();
        }
        $prefix = $layout === 'flat' || $kind === 'epic' ? '' : ($kind === 'task' ? 'E-901/' : 'E-901/T-901/');
        $dir = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/item.md', FrontMatter::render($data, $body));
        $expected = $kind === 'epic' ? 'not-applicable' : $presence;
        $warning = $expected === 'missing' ? ProjectView::MISSING_DESIGN_WARNING : null;
        $packet = json_decode($this->runCli(['command' => 'brief', 'id' => $id, '--for' => 'orchestrator', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        $statusData = json_decode($this->runCli(['command' => 'status', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
        $group = match ($status) { 'draft' => 'drafts', 'todo' => 'ready', 'in-progress' => 'active', 'review' => 'review' };
        $statusRows = array_values(array_filter($statusData[$group], static fn (array $row): bool => ($row['id'] ?? $row['item']) === $id));
        self::assertCount(1, $statusRows);
        foreach ([$packet, $statusRows[0]] as $projection) {
            self::assertSame($expected, $projection['design_presence']);
            self::assertSame($warning, $projection['implementation_start_warning']);
        }
        self::assertStringContainsString('design_presence: '.$expected, $this->runCli(['command' => 'status', '--all' => true]));
        self::assertStringContainsString('design_presence: '.$expected, $this->runCli(['command' => 'brief', 'id' => $id, '--for' => 'orchestrator']));
        if ($status === 'todo') {
            $ready = json_decode($this->runCli(['command' => 'ready', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            $rows = array_values(array_filter($ready, static fn (array $row): bool => $row['id'] === $id));
            self::assertCount(1, $rows);
            self::assertSame($expected, $rows[0]['design_presence']);
            self::assertSame($warning, $rows[0]['implementation_start_warning']);
            self::assertStringContainsString('design_presence: '.$expected, $this->runCli(['command' => 'ready', '--all' => true]));
        }
    }
    public static function openPacketCases(): iterable
    {
        foreach (['task', 'subtask', 'epic'] as $kind) {
            foreach (['draft', 'todo', 'in-progress', 'review'] as $status) {
                yield "$kind $status" => [$kind, $status];
            }
        }
    }

    #[DataProvider('openPacketCases')]
    public function testMissingPlanAndDraftRemainFactualAcrossPackets(string $kind, string $status): void
    {
        $id = match ($kind) { 'task' => 'T-901', 'subtask' => 'S-901', default => 'E-901' };
        $data = ['id' => $id, 'kind' => $kind, 'title' => 'Fixture', 'status' => $status,
            'phase' => $kind === 'epic' ? 'verify' : 'design'];
        if ($kind === 'epic' && $status === 'todo') {
            $data['approval'] = (new Approval(self::AT, 'fixture', Item::fromArray($data, '')->scopeHash()))->toArray();
        }
        if ($kind === 'subtask') {
            $data['parent'] = 'T-900';
            $parentDir = $this->root.'/.workflow/items/T-900';
            mkdir($parentDir, 0777, true);
            file_put_contents($parentDir.'/item.md', FrontMatter::render(['id' => 'T-900', 'kind' => 'task', 'title' => 'Parent'], ''));
        }
        $dir = $this->root.'/.workflow/items/'.$id;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/item.md', FrontMatter::render($data, ''));
        file_put_contents($this->root.'/.workflow/board.html', "fixture board\n");
        $before = $this->tree();
        $advisory = 'no Plan recorded; this is advisory, not a CLI prerequisite for delegation; applicable requirements may still apply.';
        foreach (['worker', 'explorer', 'verifier'] as $role) {
            $args = ['command' => 'brief', 'id' => $id, '--for' => $role];
            $text = $this->runCli($args);
            $packet = json_decode($this->runCli($args + ['--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('', $packet['plan']);
            self::assertSame($advisory, $packet['plan_advisory']);
            self::assertStringContainsString('warning: '.$advisory, $text);
            self::assertStringNotContainsString('before delegating', $text);
            $epicWarning = $kind === 'epic' ? 'no epic Design recorded; assess whether a scope map is useful or required by applicable instructions.' : null;
            self::assertSame($epicWarning, $packet['epic_design_advisory']);
            if ($epicWarning !== null) {
                self::assertStringContainsString($epicWarning, $text);
            }
        }
        $statusText = $this->runCli(['command' => 'status', '--all' => true]);
        self::assertStringNotContainsString('(awaiting scope + approval)', $statusText);
        if ($kind !== 'epic' && in_array($status, ['todo', 'in-progress'], true)) {
            $validation = $this->runCli(['command' => 'validate']);
            self::assertStringContainsString($id.': design without a plan; no Plan recorded; assess applicable requirements.', $validation);
            self::assertStringNotContainsString('workflow plan '.$id, $validation);
            $validationJson = json_decode($this->runCli(['command' => 'validate', '--json' => true]), true, flags: JSON_THROW_ON_ERROR);
            self::assertStringContainsString($id.': design without a plan; no Plan recorded; assess applicable requirements.', implode("\n", $validationJson['warnings']));
        }
        self::assertSame($before, $this->tree());
    }
}
