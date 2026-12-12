<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Item;
use Workflow\Domain\Run;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Tests\WorkflowTestCase;

final class RunGateRaceTest extends WorkflowTestCase
{
    private const RUN = 'R-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private ItemStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new ItemStore($this->root);
        $this->store->create(Item::fromArray(['id' => 'E-001', 'kind' => 'epic', 'parent' => null, 'title' => 'Root'], ''));
        $this->store->create(Item::fromArray(['id' => 'T-001', 'kind' => 'task', 'parent' => 'E-001', 'title' => 'Task', 'outcome' => 'before'], ''));
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => self::RUN, 'autonomous' => true, 'goal' => 'Goal', 'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['scope-approve', 'accept-review'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1], 'status' => 'active',
            'status_reason' => null, 'recovery' => null, 'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $this->store->approveScopeForRun('T-001', self::RUN);
        $this->store->recordReceipt('T-001', ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z'], [], '- verified');
        $this->store->mutate('T-001', static function (Item $item): void { $item->status = Status::Review; });
    }

    public static function races(): iterable
    {
        yield 'material scope' => ['scope'];
        yield 'review state' => ['review'];
    }

    private function command(array $args): array
    {
        $app = new Application(); $app->setAutoExit(false); $out = new BufferedOutput();
        $status = $app->run(new ArrayInput(['--project' => $this->root] + $args), $out);
        return [$status, $out->fetch()];
    }

    public function testRunAcceptanceUsesRawProofAndPreservesLegacyMetadata(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $base = $item->toArray();
        $receipt = static fn ($at, $role = 'verifier', $status = 'done'): array =>
            ['at' => $at, 'role' => $role, 'status' => $status];
        $cases = [
            [20261211, $receipt('20261211')],
            [true, $receipt('1')],
            [false, $receipt('0')],
            [1.5, $receipt('1.5')],
            [null, $receipt('2026-01-01T00:00:00Z')],
            ['', $receipt('')],
            ['20261211', $receipt('20261211')],
            ['2026-02-29T00:00:00Z', $receipt('2026-02-29T00:00:00Z')],
            ['2026-01-01T00:00:00', $receipt('2026-01-01T00:00:00')],
            ['2026-01-01T00:00:00+24:00', $receipt('2026-01-01T00:00:00+24:00')],
            [' 2026-01-01T00:00:00Z ', $receipt(' 2026-01-01T00:00:00Z ')],
            ['2099-01-01T00:00:00Z', $receipt('2099-01-01T00:00:00Z')],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-02T00:00:00Z')],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00+00:00')],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'worker')],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'verifier', 'failed')],
            ['2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', null)],
            ['2026-01-01T00:00:00Z', $receipt(null)],
            ['2026-01-01T00:00:00Z', []],
            ['2026-01-01T00:00:00Z', 'scalar receipt'],
        ];
        foreach (['legacy', 'v2'] as $format) {
            foreach ($cases as [$value, $lastResult]) {
                $data = $base;
                $data['verified_at'] = $value;
                $data['last_result'] = $lastResult;
                $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
                file_put_contents($path, $raw);
                $board = $this->root.'/.workflow/board.html';
                $boardBefore = is_file($board) ? file_get_contents($board) : null;
                [$code, $output] = $this->command(['command' => 'close', 'id' => 'T-001', '--run' => self::RUN, '--reason' => 'test', '--json' => true]);
                self::assertNotSame(0, $code, $format.' '.var_export($value, true));
                self::assertStringNotContainsString('"verified": true', $output);
                self::assertSame($raw, file_get_contents($path));
                self::assertSame($boardBefore, is_file($board) ? file_get_contents($board) : null);
            }
        }

        foreach (['legacy', 'v2'] as $format) {
            $data = $base;
            $data['last_approved_scope']['unknown_nested'] = ['note' => 'retain me'];
            $data['extension'] = ['list' => [1, '1', null], 'note' => '  exact  '];
            $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
            file_put_contents($path, $raw);
            [$code, $output] = $this->command(['command' => 'close', 'id' => 'T-001', '--run' => self::RUN, '--reason' => 'test', '--json' => true]);
            self::assertSame(0, $code, $output);
            self::assertTrue(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
            $after = FrontMatter::parse(file_get_contents($path));
            self::assertSame($data['last_approved_scope'], $after['data']['last_approved_scope']);
            self::assertSame($data['extension'], $after['data']['extension']);
            self::assertSame($data['last_result'], $after['data']['last_result']);
            self::assertSame($data['verified_at'], $after['data']['verified_at']);
            self::assertCount(1, $after['data']['automated_events']);
            self::assertSame('accept-review', $after['data']['automated_events'][0]['action']);
            self::assertSame(self::RUN, $after['data']['automated_events'][0]['run_id']);
        }
    }

    public function testRunAcceptancePreservesTypedEmptyContainersAndCrLfBody(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $raw = FrontMatter::render($item->toArray(), $item->body);
        $delimiter = strpos($raw, "\n---\n", 4);
        self::assertNotFalse($delimiter);
        $yaml = substr($raw, 0, $delimiter)."\nextension:\n  empty_map: {}\n  empty_list: []\n  number: 42\n  string: '42'";
        $body = "\r\n## Progress\r\n\r\nold trailing spaces  \r\n\r\n## Unknown\r\n\r\nlegacy\r\n";
        $raw = $yaml."\n---\n".$body;
        file_put_contents($path, $raw);
        [$code, $output] = $this->command(['command' => 'close', 'id' => 'T-001', '--run' => self::RUN, '--reason' => 'test', '--json' => true]);
        self::assertSame(0, $code, $output);
        $after = file_get_contents($path);
        self::assertStringEndsWith($body, $after);
        self::assertStringContainsString('empty_map: {}', $after);
        self::assertStringContainsString('empty_list: []', $after);
        self::assertSame(['empty_map' => [], 'empty_list' => [], 'number' => 42, 'string' => '42'], FrontMatter::parse($after)['data']['extension']);
    }

    public function testRunAcceptanceRefusesUnvalidatedRawDependenciesAndAliases(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $data = $item->toArray();
        $data['depends_on'] = [['hidden' => 'T-099']];
        $badDependency = FrontMatter::render($data, $item->body);
        $normal = FrontMatter::render($item->toArray(), $item->body);
        $delimiter = strpos($normal, "\n---\n", 4);
        self::assertNotFalse($delimiter);
        $alias = substr($normal, 0, $delimiter)."\nextension:\n  first: &example value\n  second: *example".substr($normal, $delimiter);
        foreach ([$badDependency, $alias] as $raw) {
            file_put_contents($path, $raw);
            $board = $this->root.'/.workflow/board.html';
            $boardBefore = is_file($board) ? file_get_contents($board) : null;
            [$code] = $this->command(['command' => 'close', 'id' => 'T-001', '--run' => self::RUN, '--reason' => 'test', '--json' => true]);
            self::assertNotSame(0, $code);
            self::assertSame($raw, file_get_contents($path));
            self::assertSame($boardBefore, is_file($board) ? file_get_contents($board) : null);
        }
    }

    public function testRunAcceptanceRefusesCollectionTimestampWithoutCoercion(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $data = $item->toArray();
        $data['verified_at'] = null;
        foreach (['legacy', 'v2'] as $format) {
            foreach (['[]', '{}'] as $value) {
                $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
                self::assertStringContainsString('verified_at: null', $raw);
                $raw = str_replace('verified_at: null', 'verified_at: '.$value, $raw);
                if ($format === 'v2') {
                    $raw = preg_replace_callback('/(<!-- workflow-end-v2 \d+ \d+ )(\d+)( -->\n)\z/',
                        static fn (array $m): string => $m[1].((int) $m[2] - 2).$m[3], $raw);
                }
                file_put_contents($path, $raw);
                $board = $this->root.'/.workflow/board.html';
                $beforeBoard = is_file($board) ? file_get_contents($board) : null;
                [$code, $output] = $this->command(['command' => 'close', 'id' => 'T-001', '--run' => self::RUN, '--reason' => 'synthetic', '--json' => true]);
                self::assertNotSame(0, $code);
                self::assertStringNotContainsString('"verified": true', $output);
                self::assertSame($raw, file_get_contents($path));
                self::assertSame($beforeBoard, is_file($board) ? file_get_contents($board) : null);
            }
        }
    }

    public function testRunAcceptanceDoesNotReplaceExternallyChangedRawItem(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $raw = FrontMatter::render($item->toArray(), $item->body);
        file_put_contents($path, $raw);
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        $orphan = dirname($path).'/.item.md.unrelated.tmp';
        file_put_contents($orphan, 'unrelated');
        $raced = str_replace("title: Task\n", "title: 'Raced Task'\n", $raw);
        self::assertNotSame($raw, $raced);
        $script = <<<'PHP'
namespace Workflow\Store {
    function fsync($handle) {
        file_put_contents($GLOBALS['target'], $GLOBALS['changed']);
        return \fsync($handle);
    }
}
namespace {
    require $argv[1];
    $GLOBALS['target'] = $argv[3];
    $GLOBALS['changed'] = base64_decode($argv[4]);
    try {
        (new Workflow\Store\ItemStore($argv[2]))->acceptReviewForRun('T-001', $argv[5], 'test');
        echo 'unexpected success';
        exit(1);
    } catch (\Throwable $e) {
        echo $e->getMessage();
    }
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root, $path, base64_encode($raced), self::RUN], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        self::assertStringContainsString('changed while preparing', $out);
        self::assertSame($raced, file_get_contents($path));
        self::assertSame('unchanged board', file_get_contents($board));
        self::assertSame('unrelated', file_get_contents($orphan));
        self::assertNull(FrontMatter::parse($raced)['data']['automated_events'] ?? null);
    }

    public static function finalAuthorityFailures(): iterable
    {
        yield 'revocation' => ['revoked'];
        yield 'expiry' => ['expired'];
    }

    #[DataProvider('finalAuthorityFailures')]
    public function testActualRunCloseRechecksAuthorityImmediatelyBeforeRename(string $failure): void
    {
        $path = $this->store->itemPath('T-001');
        $before = file_get_contents($path);
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        $orphan = dirname($path).'/.item.md.unrelated.tmp';
        file_put_contents($orphan, 'unrelated');
        $script = <<<'PHP'
namespace Workflow\Store {
    function fsync($handle) {
        $record = json_decode(file_get_contents($GLOBALS['runpath']), true, flags: JSON_THROW_ON_ERROR);
        if ($GLOBALS['failure'] === 'revoked') {
            $record['status'] = 'revoked';
            $record['status_reason'] = 'synthetic stop';
        } else {
            $record['limits']['expires_at'] = '2021-01-01T00:00:00Z';
        }
        file_put_contents($GLOBALS['runpath'], json_encode($record, JSON_THROW_ON_ERROR));
        return \fsync($handle);
    }
}
namespace {
    require $argv[1];
    $GLOBALS['runpath'] = $argv[2].'/.workflow/runs/'.$argv[3].'.json';
    $GLOBALS['failure'] = $argv[4];
    $app = new Workflow\Console\Application();
    $app->setAutoExit(false);
    $out = new Symfony\Component\Console\Output\BufferedOutput();
    $code = $app->run(new Symfony\Component\Console\Input\ArrayInput([
        '--project' => $argv[2], 'command' => 'close', 'id' => 'T-001',
        '--run' => $argv[3], '--reason' => 'synthetic', '--json' => true,
    ]), $out);
    echo json_encode(['code' => $code, 'output' => $out->fetch()], JSON_THROW_ON_ERROR);
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root, self::RUN, $failure], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err);
        $result = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        self::assertNotSame(0, $result['code']);
        self::assertStringContainsString('authority denied', strtolower($result['output']));
        self::assertStringNotContainsString('"verified": true', $result['output']);
        self::assertSame($before, file_get_contents($path));
        self::assertSame('unchanged board', file_get_contents($board));
        self::assertSame('unrelated', file_get_contents($orphan));
        self::assertNull(FrontMatter::parse($before)['data']['automated_events'] ?? null);
    }

    public function testActualRunCloseRejectsInvalidInitialAuthorityWithoutWriting(): void
    {
        $this->store->create(Item::fromArray(['id' => 'E-002', 'kind' => 'epic', 'parent' => null, 'title' => 'Other'], ''));
        $runs = new RunStore($this->root);
        $template = $runs->load(self::RUN)->toArray();
        $path = $this->store->itemPath('T-001');
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        foreach (['wrong-action', 'wrong-root', 'revoked', 'expired', 'malformed'] as $index => $case) {
            $record = $template;
            $record['id'] = 'R-'.str_repeat((string) ($index + 1), 32);
            if ($case === 'wrong-action') $record['permissions']['actions'] = ['decide'];
            if ($case === 'wrong-root') $record['permissions']['roots'] = ['E-002'];
            if ($case === 'revoked') { $record['status'] = 'revoked'; $record['status_reason'] = 'synthetic'; }
            if ($case === 'expired') $record['limits']['expires_at'] = '2021-01-01T00:00:00Z';
            $runPath = $this->root.'/.workflow/runs/'.$record['id'].'.json';
            if ($case === 'malformed') {
                file_put_contents($runPath, '{"malformed":');
            } else {
                $initial = $record;
                if ($case === 'revoked') { $initial['status'] = 'active'; $initial['status_reason'] = null; }
                if ($case === 'expired') $initial['limits']['expires_at'] = '2099-01-01T00:00:00Z';
                $runs->create(Run::fromArray($initial));
                if (in_array($case, ['revoked', 'expired'], true)) {
                    file_put_contents($runPath, json_encode($record, JSON_THROW_ON_ERROR));
                }
            }
            $before = file_get_contents($path);
            $runBytes = file_get_contents($runPath);
            [$code, $output] = $this->command(['command' => 'close', 'id' => 'T-001', '--run' => $record['id'], '--reason' => 'synthetic', '--json' => true]);
            self::assertNotSame(0, $code, $case.' '.$output);
            self::assertStringNotContainsString('"verified": true', $output);
            self::assertSame($before, file_get_contents($path));
            self::assertSame($runBytes, file_get_contents($runPath));
            self::assertSame('unchanged board', file_get_contents($board));
            self::assertNull(FrontMatter::parse($before)['data']['automated_events'] ?? null);
        }
    }

    #[DataProvider('races')]
    public function testGateIsReevaluatedAfterContendingWriterCommits(string $case): void
    {
        $script = <<<'PHP'
namespace Workflow\Store {
    function rename($from, $to) {
        echo "LOCKED\n"; flush();
        if (trim(fgets(STDIN)) !== 'commit') exit(9);
        return \rename($from, $to);
    }
}
namespace {
    require $argv[1];
    try {
        (new Workflow\Store\ItemStore($argv[2]))->mutate('T-001', function ($item) use ($argv) {
            if ($argv[3] === 'scope') $item->outcome = 'after';
            else $item->status = Workflow\Domain\Status::InProgress;
        });
        echo "COMMITTED\n";
    } catch (\Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(2); }
}
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $this->root, $case], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertSame("LOCKED\n", fgets($pipes[1]));
        $action = function () use ($case): void {
            if ($case === 'scope') $this->store->approveScopeForRun('T-001', self::RUN, true);
            else $this->store->acceptReviewForRun('T-001', self::RUN, 'rationale');
        };
        try { $action(); self::fail('Concurrent action acquired lock'); }
        catch (WorkflowException $e) { self::assertStringContainsString('retry', $e->getMessage()); }
        fwrite($pipes[0], "commit\n"); fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $err); self::assertSame("COMMITTED\n", $out);
        $path = $this->store->itemPath('T-001'); $before = file_get_contents($path);
        try { $action(); self::fail('Stale gate accepted'); }
        catch (WorkflowException $e) { self::assertStringContainsString($case === 'scope' ? 'material' : 'in review', $e->getMessage()); }
        self::assertSame($before, file_get_contents($path));
        $args = $case === 'scope'
            ? ['command' => 'approve', 'id' => 'T-001', '--delta' => true]
            : ['command' => 'close', 'id' => 'T-001', '--run' => self::RUN, '--reason' => 'accepted', '--json' => true];
        $board = $this->root.'/.workflow/board.html';
        $boardBefore = is_file($board) ? file_get_contents($board) : null;
        [$code, $output] = $this->command($args); self::assertNotSame(0, $code);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($boardBefore, is_file($board) ? file_get_contents($board) : null);
        if ($case === 'review') {
            self::assertStringNotContainsString('"verified": true', $output);
            self::assertNull(FrontMatter::parse($before)['data']['automated_events'] ?? null);
        }
    }

    public function testOrdinaryCloseRecordsOnlySuppliedConfirmation(): void
    {
        $this->store->create(Item::fromArray([
            'id' => 'T-002', 'kind' => 'task', 'parent' => null,
            'standalone_reason' => 'Independent fixture', 'title' => 'Independent', 'status' => 'in-progress',
        ], "## Progress\n"));
        [$code, $output] = $this->command(['command' => 'close', 'id' => 'T-002', '--confirmation' => 'caller confirmation', '--json' => true]);
        self::assertSame(0, $code, $output);
        self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
        $item = $this->store->load('T-002');
        self::assertStringContainsString('Accepted: caller confirmation', $item->body);
        self::assertStringNotContainsString('Verification exception', $item->body);
        self::assertNull($item->automatedEvents);
    }
}
