<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Tests\WorkflowTestCase;

final class E008UpgradeCompatibilityTest extends WorkflowTestCase
{
    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    /** @return array{int, string} */
    private function cli(string $binary, string $cwd, array $args): array
    {
        $process = proc_open([PHP_BINARY, $binary, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => '']);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $out.$err];
    }

    private function copyVendor(string $source, string $target): void
    {
        self::assertFalse(is_link($source));
        mkdir($target, 0777, true);
        foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $entry) {
            self::assertFalse($entry->isLink());
            $dest = $target.'/'.$entry->getFilename();
            if ($entry->isDir()) {
                $this->copyVendor($entry->getPathname(), $dest);
            } else {
                self::assertTrue(copy($entry->getPathname(), $dest));
            }
        }
    }

    public function testCustomizedProjectRefreshAndInstalledLegacyRuntime(): void
    {
        $kit = dirname(__DIR__, 3);
        $target = $this->root.'/project';
        $source = $kit.'/cli/bin/workflow';
        $contract = "HOST PREFIX\n<!-- BEGIN KIT WORKFLOW RULES (old) -->\nold rules\n<!-- END KIT WORKFLOW RULES -->\nHOST SUFFIX\n";
        $config = "{\"agents\":{},\"sentinel\":\"PRIVATE_FIXTURE_SENTINEL\"}\n";
        $body = "## Design\n\nFixture design\n\n## Decisions\n\nSynthetic decision\n";
        $epic = ['id' => 'E-001', 'kind' => 'epic', 'parent' => null, 'title' => 'Fixture epic', 'status' => 'draft'];
        $task = ['id' => 'T-001', 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Historical fixture', 'status' => 'done'];
        $item = Item::fromArray($task, $body);
        $task['approval'] = ['at' => '2020-01-01T00:00:00Z', 'by' => 'fixture', 'scope_hash' => $item->scopeHash(), 'confirmation' => 'Synthetic approval'];
        $task['design_approval'] = ['at' => '2020-01-01T00:00:00Z', 'by' => 'fixture', 'design_hash' => $item->designHash(), 'confirmation' => 'Synthetic approval'];
        $runId = 'R-'.str_repeat('a', 32);
        $run = ['version' => 1, 'id' => $runId, 'autonomous' => true, 'goal' => 'Synthetic fixture',
            'success_criteria' => ['Fixture criterion'], 'permissions' => ['actions' => ['decide'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z'];
        $preserved = [
            'opencode.json' => $config,
            'nested/AGENTS.md' => "Nested host rule\n",
            'docs/host-only.md' => "Target only\n",
            '.workflow/PRD.md' => "# Fixture PRD\n",
            '.workflow/Architecture.md' => "# Fixture architecture\n",
            '.workflow/items/E-001/item.md' => FrontMatter::render($epic, "## Design\n\nFixture epic design\n"),
            '.workflow/items/E-001/T-001/item.md' => FrontMatter::render($task, $body),
            '.workflow/items/E-001/T-001/outputs/receipt.md' => "Synthetic historical receipt\n",
            '.workflow/runs/'.$runId.'.json' => json_encode($run, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
        ];
        foreach ($preserved as $path => $bytes) {
            $this->put($target.'/'.$path, $bytes);
        }
        $this->put($target.'/AGENTS.md', $contract);
        $this->put($target.'/docs/install.md', 'custom old guide');
        $this->put($target.'/.agents/roles/worker.md', 'custom old role');
        $this->put($target.'/.workflow/board.html', 'old derived board');
        foreach ([false, true] as $force) {
            [$exit, $output] = $this->cli($source, $this->root, ['install', $target, ...($force ? ['--force'] : [])]);
            self::assertSame(0, $exit, $output);
            self::assertStringNotContainsString('PRIVATE_FIXTURE_SENTINEL', $output);
            foreach ($preserved as $path => $bytes) {
                self::assertSame($bytes, file_get_contents($target.'/'.$path), $path);
            }
            self::assertSame($force ? file_get_contents($kit.'/docs/install.md') : 'custom old guide', file_get_contents($target.'/docs/install.md'));
            self::assertSame($force ? file_get_contents($kit.'/.agents/roles/worker.md') : 'custom old role', file_get_contents($target.'/.agents/roles/worker.md'));
            self::assertNotSame('old derived board', file_get_contents($target.'/.workflow/board.html'));
            if (!$force) {
                self::assertSame($contract, file_get_contents($target.'/AGENTS.md'));
            } else {
                self::assertStringStartsWith("HOST PREFIX\n", file_get_contents($target.'/AGENTS.md'));
                self::assertStringEndsWith("\nHOST SUFFIX\n", file_get_contents($target.'/AGENTS.md'));
                self::assertStringContainsString('Upgrade a customized existing project', file_get_contents($target.'/docs/install.md'));
                self::assertStringContainsString("AGENTS.md", file_get_contents($target.'/.agents/roles/worker.md'));
                self::assertSame(file_get_contents($kit.'/.agents/skills/install-workflow/SKILL.md'), file_get_contents($target.'/.agents/skills/install-workflow/SKILL.md'));
                self::assertStringContainsString('Preserve stricter host rules', file_get_contents($target.'/.agents/skills/install-workflow/SKILL.md'));
            }
        }
        $this->copyVendor($kit.'/cli/vendor', $target.'/cli/vendor');
        $installed = $target.'/cli/bin/workflow';
        $probe = 'require $argv[1]; echo (new ReflectionClass(Workflow\\Console\\Application::class))->getFileName();';
        $process = proc_open([PHP_BINARY, '-r', $probe, $target.'/cli/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $target, ['PATH' => '']);
        self::assertIsResource($process);
        $class = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        self::assertSame($target.'/cli/src/Console/Application.php', $class);
        foreach ([['show', 'T-001'], ['show', 'T-001', '--human'], ['show', 'T-001', '--json'], ['brief', 'T-001', '--for', 'orchestrator'], ['run', 'show', $runId, '--json'], ['validate']] as $args) {
            [$exit, $output] = $this->cli($installed, $target, $args);
            self::assertSame(0, $exit, $output);
            if ($args[0] === 'run') {
                $shown = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($run['limits'], $shown['limits']);
                self::assertSame($run['permissions'], $shown['permissions']);
            } elseif ($args[0] === 'show' || $args[0] === 'brief') {
                self::assertStringContainsString('Historical fixture', $output);
                self::assertStringContainsString('Fixture design', $output);
                if ($args[0] === 'brief') {
                    self::assertStringContainsString('approval: current', $output);
                    self::assertStringContainsString('design_approval: current', $output);
                    self::assertStringContainsString('Synthetic decision', $output);
                }
            }
        }
        $loaded = (new \Workflow\Store\ItemStore($target))->load('T-001');
        self::assertTrue($loaded->isApproved());
        self::assertTrue($loaded->isDesignApproved());
        self::assertStringContainsString('Synthetic decision', $loaded->body);
        [$exit, $denial] = $this->cli($installed, $target, ['approve', 'E-001', '--run', $runId]);
        self::assertNotSame(0, $exit);
        self::assertStringContainsString('Run authority denied', $denial);
        foreach ($preserved as $path => $bytes) {
            self::assertSame($bytes, file_get_contents($target.'/'.$path), $path);
        }
        foreach (['expires_at', 'max_roots'] as $index => $field) {
            foreach (['missing', 'null'] as $variant) {
                $bad = $run;
                $bad['id'] = 'R-'.str_repeat((string) ($index + ($variant === 'null' ? 3 : 1)), 32);
                if ($variant === 'missing') {
                    unset($bad['limits'][$field]);
                } else {
                    $bad['limits'][$field] = null;
                }
                $path = $target.'/.workflow/runs/'.$bad['id'].'.json';
                $raw = json_encode($bad, JSON_THROW_ON_ERROR);
                $this->put($path, $raw);
                [$exit] = $this->cli($installed, $target, ['run', 'show', $bad['id'], '--json']);
                self::assertNotSame(0, $exit);
                self::assertSame($raw, file_get_contents($path));
            }
        }
        // Candidate installed code reads and updates open old/new records in
        // both layouts without manufacturing approvals or changing their format.
        foreach ([
            ['T-002', '.workflow/items/T-002/item.md', false],
            ['T-003', '.workflow/items/E-001/T-003/item.md', false],
            ['T-004', '.workflow/items/E-001/T-004/item.md', true],
        ] as [$id, $relative, $v2]) {
            $data = ['id' => $id, 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Open '.$id, 'status' => 'todo'];
            $body = "## Design\n\nFixture Design.\n";
            $path = $target.'/'.$relative;
            $this->put($path, $v2 ? FrontMatter::renderV2($data, $body) : FrontMatter::render($data, $body));
            $before = file_get_contents($path);
            [$exit, $output] = $this->cli($installed, $target, ['brief', $id, '--for', 'worker', '--json']);
            self::assertSame(0, $exit, $output);
            $packet = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('none', $packet['approval']);
            self::assertSame('none', $packet['design_approval']);
            self::assertSame('Fixture Design.', $packet['design']);
            self::assertStringContainsString('Packet access is not permission', $packet['coordination_notice']);
            self::assertSame($before, file_get_contents($path));
            [$exit, $output] = $this->cli($installed, $target, ['set', $id, 'priority=3']);
            self::assertSame(0, $exit, $output);
            $after = file_get_contents($path);
            self::assertSame($v2, str_starts_with($after, '<!-- workflow-item-v2 -->'));
            self::assertSame(3, FrontMatter::parse($after)['data']['priority']);
            self::assertNull(FrontMatter::parse($after)['data']['approval'] ?? null);
            self::assertNull(FrontMatter::parse($after)['data']['design_approval'] ?? null);
            if ($id === 'T-002') {
                [$exit, $output] = $this->cli($installed, $target, ['close', $id, '--json']);
                self::assertSame(0, $exit, $output);
                self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
            } else {
                $fixture = FrontMatter::parse($after);
                $fixture['data']['status'] = 'review';
                $fixture['data']['verified_at'] = $id === 'T-003' ? 20261211 : '2026-01-01T00:00:00Z';
                $fixture['data']['last_result'] = ['role' => 'verifier', 'status' => 'done',
                    'at' => $id === 'T-003' ? '20261211' : '2026-01-01T00:00:00Z'];
                $raw = $v2 ? FrontMatter::renderV2($fixture['data'], $fixture['body']) : FrontMatter::render($fixture['data'], $fixture['body']);
                file_put_contents($path, $raw);
                [$exit, $output] = $this->cli($installed, $target, ['run', 'create', '--authorize-autonomous', '--goal', 'Fixture', '--criterion', 'Fixture', '--action', 'accept-review', '--root', $id]);
                self::assertSame(0, $exit, $output);
                $acceptRun = trim($output);
                [$exit, $output] = $this->cli($installed, $target, ['close', $id, '--run', $acceptRun, '--reason', 'synthetic', '--json']);
                if ($id === 'T-003') {
                    self::assertNotSame(0, $exit);
                    self::assertSame($raw, file_get_contents($path));
                    [$exit, $output] = $this->cli($installed, $target, ['close', $id, '--json']);
                    self::assertSame(0, $exit, $output);
                    self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
                    self::assertSame(20261211, FrontMatter::parse(file_get_contents($path))['data']['verified_at']);
                } else {
                    self::assertSame(0, $exit, $output);
                    $accepted = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                    self::assertTrue($accepted['verified']);
                    self::assertSame($acceptRun, $accepted['automated_acceptance']['run_id']);
                }
            }
            self::assertSame($v2, str_starts_with(file_get_contents($path), '<!-- workflow-item-v2 -->'));
        }
        [$exit, $output] = $this->cli($installed, $target, ['new', 'New fixture', '--kind', 'epic', '--json']);
        self::assertSame(0, $exit, $output);
        $new = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['id'];
        self::assertStringStartsWith('<!-- workflow-item-v2 -->', file_get_contents($target.'/.workflow/items/'.$new.'/item.md'));
        [$exit, $output] = $this->cli($installed, $target, ['show', $new, '--human']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('New fixture', $output);
        [$exit, $output] = $this->cli($installed, $target, ['run', 'create', '--authorize-autonomous', '--goal', 'Fixture', '--criterion', 'Fixture', '--action', 'decide', '--root', $new]);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->cli($installed, $target, ['run', 'show', trim($output), '--json']);
        self::assertSame(0, $exit, $output);
        self::assertSame(['expires_at' => null, 'max_roots' => null], json_decode($output, true, flags: JSON_THROW_ON_ERROR)['limits']);
        foreach ($preserved as $path => $bytes) {
            self::assertSame($bytes, file_get_contents($target.'/'.$path), $path);
        }
    }

    public function testMarkerAmbiguityAndBoundedMissAreNotSafetyGuarantees(): void
    {
        $source = dirname(__DIR__, 3).'/cli/bin/workflow';
        $begin = '<!-- BEGIN KIT WORKFLOW RULES (old) -->';
        $end = '<!-- END KIT WORKFLOW RULES -->';
        foreach ([
            'unmarked' => ["Host rules without markers\n", true],
            'ambiguous' => ["$begin\nold\n<!-- BEGIN KI\nHOST CONTENT\n$end\n", true],
            'bounded-miss' => ["$begin\nold\n<!-- BEG1NN KIT WORKFLOW -->\nHOST CONTENT\n$end\n", false],
        ] as $name => [$before, $held]) {
            $target = $this->root.'/'.$name;
            $this->put($target.'/AGENTS.md', $before);
            [$exit, $output] = $this->cli($source, $this->root, ['install', $target, '--force']);
            self::assertSame(0, $exit, $output);
            if ($held) {
                self::assertSame($before, file_get_contents($target.'/AGENTS.md'));
                self::assertStringContainsString('reviewed manual merge', $output);
            } else {
                self::assertStringNotContainsString('HOST CONTENT', file_get_contents($target.'/AGENTS.md'));
                self::assertStringContainsString('marker checks can miss malformed markers', $output);
            }
        }
    }
}
