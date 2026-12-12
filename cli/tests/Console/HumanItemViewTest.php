<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Store\ItemStore;
use Workflow\Tests\WorkflowTestCase;

final class HumanItemViewTest extends WorkflowTestCase
{
    private function cli(array $input): array
    {
        $app = new Application();
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $app->run(new ArrayInput(['--project' => $this->root] + $input), $output);
        return [$exit, $output->fetch()];
    }

    public function testSeparatedDesignSectionsAppearInBothHumanViewsWithoutChangingCanonicalInterfaces(): void
    {
        $data = ['id' => 'T-001', 'kind' => 'task', 'title' => 'Fixture',
            'outcome' => 'Goal', 'scope' => ['in' => ['Content']]];
        $body = "## Design\n\nFirst design <info>literal</info>\n\n## Progress\n\nProgress note\n\n"
            ."## Design\n\nSecond design\n\n## Decisions\n\nDecision note\n\n## Design\n\nThird design\n";
        $item = Item::fromArray($data, $body);
        $changed = Item::fromArray($data, str_replace('Second design', 'Changed design', $body));
        self::assertNotSame($item->designHash(), $changed->designHash());
        $dir = $this->root.'/.workflow/items/T-001';
        mkdir($dir, 0777, true);
        foreach (['legacy', 'v2'] as $format) {
            $raw = $format === 'legacy' ? FrontMatter::render($data, $body) : FrontMatter::renderV2($data, $body);
            $path = $dir.'/item.md';
            file_put_contents($path, $raw);
            [$exit, $human] = $this->cli(['command' => 'show', 'id' => 'T-001', '--human' => true]);
            self::assertSame(0, $exit);
            foreach (['First design <info>literal</info>', 'Second design', 'Third design'] as $text) {
                self::assertStringContainsString($text, $human);
                self::assertLessThan(strpos($human, '## Workflow details'), strpos($human, $text));
            }
            self::assertStringNotContainsString('Progress note', $human);
            self::assertStringNotContainsString('Decision note', $human);
            [$exit, $section] = $this->cli(['command' => 'show', 'id' => 'T-001', '--section' => 'Design']);
            self::assertSame(0, $exit);
            self::assertSame("First design <info>literal</info>\n", $section);
            [$exit, $json] = $this->cli(['command' => 'show', 'id' => 'T-001', '--json' => true]);
            self::assertSame(0, $exit);
            self::assertSame($body, json_decode($json, true, flags: JSON_THROW_ON_ERROR)['body']);
            self::assertSame($raw, file_get_contents($path));
            if ($format === 'v2') {
                $intro = explode("\n<!-- workflow-body-v2 -->\n", $raw, 2)[0];
                self::assertStringContainsString('Second design', $intro);
                self::assertStringContainsString('Third design', $intro);
                self::assertStringNotContainsString('Progress note', $intro);
                $parsed = FrontMatter::parse($raw);
                self::assertSame($body, $parsed['body']);
                self::assertSame($item->designHash(), Item::fromArray($parsed['data'], $parsed['body'])->designHash());
            }
        }
    }

    public function testLegacyViewIsLiteralOrderedAndReadOnly(): void
    {
        $dir = $this->root.'/.workflow/items/T-001';
        mkdir($dir, 0777, true);
        $raw = FrontMatter::render(['id' => 'T-001', 'kind' => 'task', 'title' => '<info>Title</info>',
            'outcome' => 'Goal text', 'scope' => ['in' => ['Content text']]], "## Design\n\nDesign text\n");
        file_put_contents($dir.'/item.md', $raw);
        $app = new Application();
        $app->setAutoExit(false);
        $output = new BufferedOutput();
        self::assertSame(0, $app->run(new ArrayInput(['--project' => $this->root, 'command' => 'show', 'id' => 'T-001', '--human' => true]), $output));
        $text = $output->fetch();
        self::assertStringContainsString('<info>Title</info>', $text);
        self::assertTrue(strpos($text, 'Goal text') < strpos($text, 'Content text'));
        self::assertTrue(strpos($text, 'Content text') < strpos($text, 'Design text'));
        self::assertTrue(strpos($text, 'Design text') < strpos($text, 'Workflow details'));
        self::assertSame($raw, file_get_contents($dir.'/item.md'));
        $output = new BufferedOutput();
        self::assertSame(2, $app->run(new ArrayInput(['--project' => $this->root, 'command' => 'show', 'id' => 'T-001', '--human' => true, '--json' => true]), $output));
    }

    public function testBothFormatsHaveIdenticalReadContractsAndKeepTheirFormatOnWrite(): void
    {
        $body = "## Plan\n\nPlan text\n\n## Design\n\nDesign A\n\n## Design\n\nDesign B\n";
        $data = ['id' => 'E-001', 'kind' => 'epic', 'title' => '<info>Epic 東京</info>',
            'outcome' => "goal\nline", 'scope' => ['in' => ['content'], 'out' => []],
            'custom' => ['nested' => ["unknown\n\n", '---']]];
        $item = Item::fromArray($data, $body);
        $data['approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'user', 'scope_hash' => $item->scopeHash()];
        $data['design_approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'user', 'design_hash' => $item->designHash()];
        $dir = $this->root.'/.workflow/items/E-001';
        mkdir($dir, 0777, true);
        $path = $dir.'/item.md';
        $outputs = [];
        foreach (['legacy', 'v2'] as $format) {
            $raw = $format === 'legacy' ? FrontMatter::render($data, $body) : FrontMatter::renderV2($data, $body);
            file_put_contents($path, $raw);
            $store = new ItemStore($this->root);
            $before = $store->load('E-001');
            self::assertTrue($before->isApproved());
            self::assertTrue($before->isDesignApproved());
            self::assertSame($item->scopeHash(), $before->scopeHash());
            self::assertSame($item->designHash(), $before->designHash());
            self::assertSame($data['custom'], $before->extra['custom']);
            foreach ([
                'raw' => ['command' => 'show', 'id' => 'E-001'],
                'json' => ['command' => 'show', 'id' => 'E-001', '--json' => true],
                'section' => ['command' => 'show', 'id' => 'E-001', '--section' => 'Design'],
                'human' => ['command' => 'show', 'id' => 'E-001', '--human' => true],
                'review' => ['command' => 'review', 'id' => 'E-001'],
                'review-json' => ['command' => 'review', 'id' => 'E-001', '--json' => true],
            ] as $key => $args) {
                [$exit, $output] = $this->cli($args);
                self::assertSame(0, $exit, $output);
                $outputs[$format][$key] = $output;
            }
            self::assertSame($raw, $outputs[$format]['raw']);
            self::assertSame($raw, file_get_contents($path));
            $json = json_decode($outputs[$format]['json'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['item', 'body'], array_keys($json));
            self::assertSame($body, $json['body']);
            self::assertStringContainsString("Design A\n\n## Design\n\nDesign B", $outputs[$format]['human']);
            [$exit, $output] = $this->cli(['command' => 'set', 'id' => 'E-001', 'assignments' => ['priority=1']]);
            self::assertSame(0, $exit, $output);
            $afterRaw = (string) file_get_contents($path);
            self::assertSame($format === 'v2', str_starts_with($afterRaw, '<!-- workflow-item-v2 -->'));
            $after = $store->load('E-001');
            self::assertSame($before->scopeHash(), $after->scopeHash());
            self::assertSame($before->designHash(), $after->designHash());
            self::assertTrue($after->isApproved());
            self::assertTrue($after->isDesignApproved());
            self::assertSame($before->extra, $after->extra);
            self::assertSame($before->outcome, $after->outcome);
            self::assertSame($before->scopeIn, $after->scopeIn);
            self::assertSame($before->body, $after->body);
        }
        foreach (['json', 'section', 'human', 'review', 'review-json'] as $key) {
            self::assertSame($outputs['legacy'][$key], $outputs['v2'][$key], $key);
        }
    }

    public function testCreationRoutineNestedAndMalformedWriteGuard(): void
    {
        [$exit, $output] = $this->cli(['command' => 'init', '--name' => 'fixture']);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->cli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        self::assertSame(0, $exit, $output);
        preg_match('/E-\d+/', $output, $matches);
        $epic = $matches[0];
        [$exit, $output] = $this->cli(['command' => 'new', 'title' => 'Routine', '--kind' => 'task', '--parent' => $epic, '--routine' => true]);
        self::assertSame(0, $exit, $output);
        preg_match('/T-\d+/', $output, $matches);
        $id = $matches[0];
        $store = new ItemStore($this->root);
        $path = $store->itemPath($id);
        self::assertSame($epic, $store->load($id)->parent);
        self::assertStringStartsWith('<!-- workflow-item-v2 -->', (string) file_get_contents($path));
        [$exit, $human] = $this->cli(['command' => 'show', 'id' => $id, '--human' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('not written', $human);
        self::assertStringContainsString('none', $human);
        [$exit] = $this->cli(['command' => 'show', 'id' => $id, '--human' => true, '--section' => 'Design']);
        self::assertSame(2, $exit);
        $bad = str_replace('# Routine', '# tampered', (string) file_get_contents($path));
        file_put_contents($path, $bad);
        [$exit] = $this->cli(['command' => 'set', 'id' => $id, 'assignments' => ['priority=1']]);
        self::assertNotSame(0, $exit);
        self::assertSame($bad, file_get_contents($path));
    }

    public function testCompletedLegacyRecordIsNotRewrittenByReadsOrCreation(): void
    {
        [$exit] = $this->cli(['command' => 'init', '--name' => 'fixture']);
        self::assertSame(0, $exit);
        $directory = $this->root.'/.workflow/items/E-001';
        mkdir($directory, 0777, true);
        $data = ['id' => 'E-001', 'kind' => 'epic', 'title' => 'Historical',
            'status' => 'done', 'custom' => ['x' => 'untouched']];
        $body = "## Design\n\nHistorical design\n";
        $data['approval'] = ['at' => '2026-01-01T00:00:00Z', 'by' => 'user',
            'scope_hash' => Item::fromArray($data, $body)->scopeHash()];
        $raw = FrontMatter::render($data, $body);
        file_put_contents($directory.'/item.md', $raw);
        foreach ([
            ['command' => 'show', 'id' => 'E-001', '--human' => true],
            ['command' => 'review', 'id' => 'E-001', '--json' => true],
            ['command' => 'status', '--json' => true],
            ['command' => 'validate'],
            ['command' => 'migrate', '--dry-run' => true],
            ['command' => 'new', 'title' => 'New epic', '--kind' => 'epic'],
        ] as $args) {
            [$exit, $output] = $this->cli($args);
            self::assertSame(0, $exit, $output);
            self::assertSame($raw, file_get_contents($directory.'/item.md'));
        }
    }

    public function testNestedLegacyRecordKeepsFormatOnMutation(): void
    {
        $parent = $this->root.'/.workflow/items/E-001';
        $child = $parent.'/T-001';
        mkdir($child, 0777, true);
        file_put_contents($parent.'/item.md', FrontMatter::renderV2(
            ['id' => 'E-001', 'kind' => 'epic', 'title' => 'Parent'], "## Design\n\nParent design\n",
        ));
        file_put_contents($child.'/item.md', FrontMatter::render(
            ['id' => 'T-001', 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Legacy child', 'custom' => ['a' => 'b']],
            "## Design\n\nLegacy design\n",
        ));
        $store = new ItemStore($this->root);
        self::assertSame($child.'/item.md', $store->itemPath('T-001'));
        self::assertSame('E-001', $store->load('T-001')->parent);
        [$exit, $output] = $this->cli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['priority=1']]);
        self::assertSame(0, $exit, $output);
        self::assertStringStartsWith("---\n", (string) file_get_contents($child.'/item.md'));
        self::assertSame(['a' => 'b'], $store->load('T-001')->extra['custom']);
    }

    public function testMalformedV2FramesCannotBeRewritten(): void
    {
        $dir = $this->root.'/.workflow/items/T-001';
        mkdir($dir, 0777, true);
        $path = $dir.'/item.md';
        $raw = FrontMatter::renderV2(['id' => 'T-001', 'kind' => 'task', 'title' => 'Target'], "## Design\n\ntext\n");
        $cases = [
            $raw.'trailing', substr($raw, 0, -8),
            str_replace('# Target', '# forged', $raw),
            str_replace('workflow-body-v2', 'workflow-body-v3', $raw),
            preg_replace('/workflow-end-v2 [0-9]+/', 'workflow-end-v2 999999999999999999999999999', $raw),
            preg_replace('/workflow-end-v2 ([0-9]+)/', 'workflow-end-v2 0$1', $raw),
            str_replace('workflow-end-v2', 'workflow-end-v3', $raw),
        ];
        foreach ($cases as $case) {
            file_put_contents($path, $case);
            [$exit] = $this->cli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['priority=1']]);
            self::assertNotSame(0, $exit);
            self::assertSame($case, file_get_contents($path));
        }
    }
}
