<?php

declare(strict_types=1);

namespace Workflow\Tests\Store;

use Workflow\Domain\Item;
use Workflow\Domain\Phase;
use Workflow\Domain\Run;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Tests\WorkflowTestCase;

final class ItemAtomicWriteTest extends WorkflowTestCase
{
    public function testWriteFailuresLeaveExistingItemAndUnrelatedTemporaryFileUntouched(): void
    {
        $store = new ItemStore($this->root);
        $store->create(Item::fromArray(['id' => 'E-001', 'kind' => 'epic', 'title' => 'Original'], ''));
        $path = $store->itemPath('E-001');
        $original = file_get_contents($path);
        $orphan = dirname($path).'/.item.md.orphan.tmp';
        file_put_contents($orphan, 'unrelated');
        $script = <<<'PHP'
namespace Workflow\Store {
    function fwrite($h, $data) {
        static $partial = false;
        if ($GLOBALS['fault'] === 'write') {
            if (!$partial) { $partial = true; return \fwrite($h, substr($data, 0, 5)); }
            return false;
        }
        return \fwrite($h, $data);
    }
    function fflush($h) { return $GLOBALS['fault'] === 'flush' ? false : \fflush($h); }
    function fsync($h) { return $GLOBALS['fault'] === 'fsync' ? false : \fsync($h); }
    function fclose($h) { $result = \fclose($h); return $GLOBALS['fault'] === 'close' ? false : $result; }
    function rename($from, $to) { return $GLOBALS['fault'] === 'rename' ? false : \rename($from, $to); }
}
namespace {
    require $argv[1]; $GLOBALS['fault'] = $argv[3];
    try {
        (new Workflow\Store\ItemStore($argv[2]))->mutate('E-001', function ($item) { $item->title = 'Changed'; });
        exit(2);
    } catch (Workflow\Domain\WorkflowException $e) { echo $e->getMessage(); }
}
PHP;
        foreach (['write', 'flush', 'fsync', 'close', 'rename'] as $fault) {
            $process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root, $fault], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
            $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $fault.': '.$out.' '.$err);
            self::assertStringContainsString('Cannot ', $out);
            self::assertSame($original, file_get_contents($path), $fault);
            self::assertSame('unrelated', file_get_contents($orphan));
            self::assertSame([$orphan], glob(dirname($path).'/.item.md.*.tmp'));
        }
    }

    public function testMissingDesignRefusalPreservesItemAndOrphan(): void
    {
        $store = new ItemStore($this->root);
        $store->create(Item::fromArray(['id' => 'T-001', 'kind' => 'task', 'standalone_reason' => 'fixture'], "## Design\n\n"));
        $path = $store->itemPath('T-001');
        $before = file_get_contents($path);
        $orphan = dirname($path).'/.item.md.orphan.tmp';
        file_put_contents($orphan, 'unrelated');
        try {
            $store->mutate('T-001', static function (Item $item): void { $item->phase = Phase::Implement; });
            self::fail('Missing Design was accepted');
        } catch (WorkflowException $exception) {
            self::assertStringContainsString('implementation marker requires', $exception->getMessage());
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame('unrelated', file_get_contents($orphan));
        $store->mutate('T-001', static function (Item $item): void {
            $item->body = "## Design\n\nChosen\n";
            $item->phase = Phase::Implement;
        });
        self::assertSame(Phase::Implement, $store->load('T-001')->phase);
        self::assertSame('unrelated', file_get_contents($orphan));
    }

    public function testCompletionRouteWriteFailuresPreserveItemsBoardAndOrphans(): void
    {
        $store = new ItemStore($this->root);
        $store->create(Item::fromArray(['id' => 'E-001', 'kind' => 'epic', 'title' => 'Fixture'], ''));
        $store->create(Item::fromArray(['id' => 'T-001', 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Ordinary'], ''));
        $routine = Item::fromArray(['id' => 'T-002', 'kind' => 'task', 'parent' => 'E-001',
            'title' => 'Self-check', 'outcome' => 'Fixture', 'owns' => ['target.txt']], '');
        $store->createRoutine($routine);
        file_put_contents($this->root.'/target.txt', 'fixture');
        $store->create(Item::fromArray(['id' => 'T-003', 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Run'], ''));
        $store->recordReceipt('T-003', ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z'], [], '- Synthetic proof');
        $store->mutate('T-003', static function (Item $item): void { $item->status = Status::Review; });
        $run = 'R-'.str_repeat('a', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Fixture', 'success_criteria' => ['Fixture'],
            'permissions' => ['actions' => ['accept-review'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1], 'status' => 'active',
            'status_reason' => null, 'recovery' => null, 'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        $script = <<<'PHP'
namespace Workflow\Store {
    function fwrite($h, $data) {
        static $partial = false;
        if ($GLOBALS['fault'] === 'write') {
            if (!$partial) { $partial = true; return \fwrite($h, substr($data, 0, 5)); }
            return false;
        }
        return \fwrite($h, $data);
    }
    function fflush($h) { return $GLOBALS['fault'] === 'flush' ? false : \fflush($h); }
    function fsync($h) { return $GLOBALS['fault'] === 'fsync' ? false : \fsync($h); }
    function fclose($h) { $result = \fclose($h); return $GLOBALS['fault'] === 'close' ? false : $result; }
    function rename($from, $to) { return $GLOBALS['fault'] === 'rename' ? false : \rename($from, $to); }
}
namespace {
    require $argv[1];
    $GLOBALS['fault'] = $argv[4];
    $app = new Workflow\Console\Application();
    $app->setAutoExit(false);
    $out = new Symfony\Component\Console\Output\BufferedOutput();
    $args = ['--project' => $argv[2], 'command' => 'close', 'id' => $argv[3], '--json' => true];
    if ($argv[3] === 'T-002') {
        $args['--self-check'] = 'synthetic';
        $args['--checked-sha256'] = hash('sha256', 'fixture');
    } elseif ($argv[3] === 'T-003') {
        $args['--run'] = $argv[5];
        $args['--reason'] = 'synthetic';
    }
    $code = $app->run(new Symfony\Component\Console\Input\ArrayInput($args), $out);
    echo json_encode(['code' => $code, 'output' => $out->fetch()], JSON_THROW_ON_ERROR);
}
PHP;
        foreach (['T-001', 'T-002', 'T-003'] as $id) {
            $path = $store->itemPath($id);
            $before = file_get_contents($path);
            $orphan = dirname($path).'/.item.md.unrelated.tmp';
            file_put_contents($orphan, 'unrelated');
            foreach (['write', 'flush', 'fsync', 'close', 'rename'] as $fault) {
                $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root, $id, $fault, $run], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
                $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
                self::assertSame(0, proc_close($proc), $id.' '.$fault.' '.$err);
                $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
                self::assertNotSame(0, $result['code'], $id.' '.$fault.' '.$result['output']);
                $expected = match ($fault) {
                    'write' => 'Cannot write temporary file',
                    'flush', 'fsync' => 'Cannot flush temporary file',
                    'close' => 'Cannot close temporary file',
                    'rename' => 'Cannot replace file',
                };
                self::assertStringContainsString($expected, $result['output'], $id.' '.$fault);
                self::assertStringNotContainsString('"verified": true', $result['output']);
                self::assertSame($before, file_get_contents($path));
                self::assertSame('unchanged board', file_get_contents($board));
                self::assertSame('unrelated', file_get_contents($orphan));
                self::assertSame([$orphan], glob(dirname($path).'/.item.md.*.tmp'));
            }
        }
    }
}
