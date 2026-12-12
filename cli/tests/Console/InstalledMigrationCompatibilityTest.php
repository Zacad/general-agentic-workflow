<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Workflow\Domain\FrontMatter;
use Workflow\Tests\WorkflowTestCase;

final class InstalledMigrationCompatibilityTest extends WorkflowTestCase
{
    protected function tearDown(): void
    {
        if (getenv('WORKFLOW_PRESERVE_TEST_FIXTURES') !== '1') {
            parent::tearDown();
        }
    }

    /** @return array{int, string, string} */
    private function runCli(string $binary, array $arguments, string $cwd): array
    {
        $process = proc_open([PHP_BINARY, $binary, ...$arguments], [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $cwd, ['PATH' => '']);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $out, $err];
    }

    private function copyVendor(string $source, string $target): void
    {
        self::assertFalse(is_link($source));
        mkdir($target, 0777, true);
        foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $entry) {
            self::assertFalse($entry->isLink(), $entry->getPathname());
            $destination = $target.'/'.$entry->getFilename();
            if ($entry->isDir()) {
                $this->copyVendor($entry->getPathname(), $destination);
            } else {
                self::assertTrue(copy($entry->getPathname(), $destination));
            }
        }
    }

    public function testRealInstalledRuntimeAndExistingHistory(): void
    {
        $source = dirname(__DIR__, 3);
        $target = $this->root."/installed project's kit";
        $sourceBin = $source.'/cli/bin/workflow';
        [$exit, $out, $err] = $this->runCli($sourceBin, ['install', $target], $this->root);
        self::assertSame(0, $exit, $out.$err);
        self::assertStringContainsString('no manual merge is needed for this contract', $out);
        self::assertSame(file_get_contents($source.'/AGENTS.md'), file_get_contents($target.'/AGENTS.md'));
        self::assertSame(file_get_contents($source.'/.agents/roles/worker.md'), file_get_contents($target.'/.agents/roles/worker.md'));
        self::assertFileDoesNotExist($target.'/cli/vendor');
        self::assertFileDoesNotExist($target.'/.workflow/items/T-034');
        $config = file_get_contents($target.'/opencode.json');
        self::assertSame(file_get_contents($source.'/docs/opencode.example.json'), $config);

        $installed = $target.'/cli/bin/workflow';
        [$exit, $out, $err] = $this->runCli($installed, ['--help'], $target);
        self::assertSame(1, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('composer install --no-dev --working-dir='.escapeshellarg($target.'/cli'), $err);

        // Copy already available dependencies, never link to the source autoloader.
        $this->copyVendor($source.'/cli/vendor', $target.'/cli/vendor');
        $probe = 'require $argv[1]; echo (new ReflectionClass(Workflow\\Console\\Application::class))->getFileName();';
        $process = proc_open([PHP_BINARY, '-r', $probe, $target.'/cli/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $target, ['PATH' => '']);
        self::assertIsResource($process);
        $classFile = stream_get_contents($pipes[1]);
        $probeErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $probeErr);
        self::assertSame($target.'/cli/src/Console/Application.php', $classFile);
        [$exit, $out, $err] = $this->runCli($installed, ['--help'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['validate'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Empty sample', '--routine', '--owns', 'sample.txt', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        self::assertStringContainsString('current; not approval or permission', $out);
        [$exit, $out, $err] = $this->runCli($installed, ['ready', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        self::assertStringContainsString('current; not approval or permission', $out);
        file_put_contents($target.'/sample.txt', '');
        $hash = hash_file('sha256', $target.'/sample.txt');
        self::assertSame(0, filesize($target.'/sample.txt'));
        [$exit] = $this->runCli($installed, ['close', 'T-001', '--self-check', 'fixture check', '--checked-sha256', str_repeat('0', 64), '--json'], $target);
        self::assertNotSame(0, $exit);
        file_put_contents($target.'/sample.txt', 'changed after check');
        [$exit] = $this->runCli($installed, ['close', 'T-001', '--self-check', 'stale fixture check', '--checked-sha256', $hash, '--json'], $target);
        self::assertNotSame(0, $exit);
        file_put_contents($target.'/sample.txt', '');
        [$exit, $out, $err] = $this->runCli($installed, ['close', 'T-001', '--self-check', 'fixture: empty file checked; no non-file state', '--checked-sha256', $hash, '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['self_checked']);
        self::assertFalse($result['verified']);

        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Review fixture', '--routine', '--owns', 'sample.txt', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['set', 'T-002', 'status=review'], $target);
        self::assertSame(0, $exit, $out.$err);
        $reviewRecord = file_get_contents($target.'/.workflow/items/T-002/item.md');
        [$exit] = $this->runCli($installed, ['close', 'T-002', '--self-check', 'fixture check', '--checked-sha256', $hash], $target);
        self::assertNotSame(0, $exit);
        self::assertSame($reviewRecord, file_get_contents($target.'/.workflow/items/T-002/item.md'));

        // These are synthetic fixture approvals, not human or host authorization.
        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Approval fixture', '--routine', '--owns', 'approval.txt', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $approvalId = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['id'];
        file_put_contents($target.'/approval.txt', '');
        [$exit, $out, $err] = $this->runCli($installed, ['approve', $approvalId], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['set', $approvalId, 'outcome=Changed after approval'], $target);
        self::assertSame(0, $exit, $out.$err);
        $approvalRecord = file_get_contents($target.'/.workflow/items/'.$approvalId.'/item.md');
        [$exit, $out, $err] = $this->runCli($installed, ['brief', $approvalId, '--for', 'worker'], $target);
        self::assertSame(0, $exit, $out.$err);
        self::assertStringContainsString('STALE (recorded approval does not cover current scope)', $out.$err);
        self::assertStringContainsString('Packet access is not permission', $out.$err);
        [$exit] = $this->runCli($installed, ['close', $approvalId, '--self-check', 'fixture check', '--checked-sha256', $hash], $target);
        self::assertNotSame(0, $exit);
        self::assertSame($approvalRecord, file_get_contents($target.'/.workflow/items/'.$approvalId.'/item.md'));

        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Design fixture', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $designId = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['id'];
        [$exit, $out, $err] = $this->runCli($installed, ['approve', $designId], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['brief', $designId, '--for', 'worker'], $target);
        self::assertSame(0, $exit, $out.$err);
        self::assertStringContainsString('design_approval: none', $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['design', $designId, '--text', 'Fixture design', '--approve'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['brief', $designId, '--for', 'worker'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['design', $designId, '--text', 'Revised fixture design'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['brief', $designId, '--for', 'worker'], $target);
        self::assertSame(0, $exit, $out.$err);
        self::assertStringContainsString('STALE (recorded approval does not cover current Design)', $out.$err);

        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Run fixture', '--routine', '--owns', 'run.txt', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $runItemId = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['id'];
        file_put_contents($target.'/run.txt', '');
        [$exit, $out, $err] = $this->runCli($installed, ['run', 'create', '--authorize-autonomous', '--goal', 'Fixture', '--criterion', 'Fixture criterion', '--action', 'scope-approve', '--root', $runItemId, '--expires-at', '2099-01-01T00:00:00Z', '--max-roots', '1'], $target);
        self::assertSame(0, $exit, $out.$err);
        $runId = trim($out);
        [$exit, $out, $err] = $this->runCli($installed, ['approve', $runItemId, '--run', $runId], $target);
        self::assertSame(0, $exit, $out.$err);
        $runRecord = file_get_contents($target.'/.workflow/items/'.$runItemId.'/item.md');
        [$exit, $out, $err] = $this->runCli($installed, ['close', $runItemId, '--self-check', 'fixture check', '--checked-sha256', $hash], $target);
        self::assertNotSame(0, $exit);
        self::assertStringContainsString('automated', $out.$err);
        self::assertSame($runRecord, file_get_contents($target.'/.workflow/items/'.$runItemId.'/item.md'));

        // Current installed code reading a corrupt legacy-style proof, not an old binary.
        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Raw proof fixture', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $rawId = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['id'];
        $rawPath = $target.'/.workflow/items/'.$rawId.'/item.md';
        $parsed = FrontMatter::parse(file_get_contents($rawPath));
        $parsed['data']['status'] = 'review';
        $parsed['data']['verified_at'] = 20261211;
        $parsed['data']['last_result'] = ['role' => 'verifier', 'status' => 'done', 'at' => '20261211'];
        $raw = FrontMatter::render($parsed['data'], $parsed['body']);
        file_put_contents($rawPath, $raw);
        [$exit, $out, $err] = $this->runCli($installed, ['run', 'create', '--authorize-autonomous', '--goal', 'Fixture', '--criterion', 'Fixture criterion', '--action', 'accept-review', '--root', $rawId], $target);
        self::assertSame(0, $exit, $out.$err);
        $acceptRun = trim($out);
        [$exit] = $this->runCli($installed, ['close', $rawId, '--run', $acceptRun, '--reason', 'synthetic', '--json'], $target);
        self::assertNotSame(0, $exit);
        self::assertSame($raw, file_get_contents($rawPath));
        [$exit, $out, $err] = $this->runCli($installed, ['close', $rawId, '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        self::assertFalse(json_decode($out, true, flags: JSON_THROW_ON_ERROR)['verified']);
        self::assertSame(20261211, FrontMatter::parse(file_get_contents($rawPath))['data']['verified_at']);

        [$exit, $out, $err] = $this->runCli($installed, ['new', 'Valid acceptance fixture', '--standalone-reason', 'Fixture', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $validId = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['id'];
        [$exit, $out, $err] = $this->runCli($installed, ['result', $validId, '--role', 'verifier', '--status', 'done', '--finding', 'Synthetic receipt'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['set', $validId, 'status=review'], $target);
        self::assertSame(0, $exit, $out.$err);
        [$exit, $out, $err] = $this->runCli($installed, ['run', 'create', '--authorize-autonomous', '--goal', 'Fixture', '--criterion', 'Fixture criterion', '--action', 'accept-review', '--root', $validId], $target);
        self::assertSame(0, $exit, $out.$err);
        $validRun = trim($out);
        [$exit, $out, $err] = $this->runCli($installed, ['close', $validId, '--run', $validRun, '--reason', 'synthetic', '--json'], $target);
        self::assertSame(0, $exit, $out.$err);
        $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['verified']);
        self::assertSame($validRun, $result['automated_acceptance']['run_id']);

        $hostContract = "host prefix\n".file_get_contents($target.'/AGENTS.md')."\nhost suffix\n";
        file_put_contents($target.'/AGENTS.md', $hostContract);
        $config = "{\"default_agent\":\"host\",\"model\":\"SECRET_SENTINEL\",\"permission\":{\"*\":\"deny\"},\"agents\":{}}\n";
        file_put_contents($target.'/opencode.json', $config);
        file_put_contents($target.'/docs/host-only.md', 'host-only');
        $history = [
            '.workflow/items/T-001/item.md' => file_get_contents($target.'/.workflow/items/T-001/item.md'),
            '.workflow/PRD.md' => file_get_contents($target.'/.workflow/PRD.md'),
            '.workflow/Architecture.md' => file_get_contents($target.'/.workflow/Architecture.md'),
            '.workflow/items/E-900/T-900/item.md' => "legacy nested record\nbinding stop retained\n",
            '.workflow/items/E-900/T-900/outputs/receipt.md' => "legacy receipt\n",
            '.workflow/runs/legacy.json' => "{\"stop\":\"retain\"}\n",
        ];
        foreach ($history as $path => $bytes) {
            if (!is_dir(dirname($target.'/'.$path))) {
                mkdir(dirname($target.'/'.$path), 0777, true);
            }
            file_put_contents($target.'/'.$path, $bytes);
        }
        foreach ([[], ['--force']] as $options) {
            [$exit, $out, $err] = $this->runCli($sourceBin, ['install', $target, ...$options], $this->root);
            self::assertSame(0, $exit, $out.$err);
            self::assertSame($hostContract, file_get_contents($target.'/AGENTS.md'));
            self::assertSame($config, file_get_contents($target.'/opencode.json'));
            self::assertStringNotContainsString('SECRET_SENTINEL', $out.$err);
            self::assertSame('host-only', file_get_contents($target.'/docs/host-only.md'));
            foreach ($history as $path => $bytes) {
                self::assertSame($bytes, file_get_contents($target.'/'.$path), $path);
            }
        }
    }
}
