<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Approval;
use Workflow\Domain\ItemLifecycle;
use Workflow\Domain\RoutineAssessment;
use Workflow\Domain\Run;
use Workflow\Domain\Status;
use Workflow\Store\ItemStore;
use Workflow\Store\RunStore;
use Workflow\Tests\WorkflowTestCase;

final class LifecycleCommandTest extends WorkflowTestCase
{
    private ItemStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            ['command' => 'init', '--name' => 'lifecycle'],
            ['command' => 'new', 'title' => 'Epic', '--kind' => 'epic'],
            ['command' => 'new', 'title' => 'Target', '--parent' => 'E-001'],
            ['command' => 'new', 'title' => 'Dependency', '--parent' => 'E-001'],
            ['command' => 'set', 'id' => 'T-001', 'assignments' => ['acceptance=Criterion']],
            ['command' => 'plan', 'id' => 'T-001', '--text' => 'Original Plan'],
            ['command' => 'design', 'id' => 'T-001', '--text' => 'Original Design'],
            ['command' => 'approve', 'id' => 'T-001'],
        ] as $input) {
            [$exit, $output] = $this->runCli($input);
            self::assertSame(0, $exit, $output);
        }
        $this->store = new ItemStore($this->root);
    }

    private function runCli(array $input): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput(['--project' => $this->root] + $input), $output);

        return [$exit, $output->fetch()];
    }

    private function runProcess(array $arguments): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/bin/workflow', '--project', $this->root, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output.$error];
    }

    private function verify(array $artifacts = []): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'result', 'id' => 'T-001', '--role' => 'verifier', '--status' => 'done',
            '--finding' => 'Independently checked.', '--artifacts' => $artifacts,
        ]);
        self::assertSame(0, $exit, $output);
        self::assertTrue(ItemLifecycle::hasCurrentVerification($this->store->load('T-001')));
    }

    private function close(): void
    {
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'test setup']);
        self::assertSame(0, $exit, $output);
        self::assertSame(Status::Done, $this->store->load('T-001')->status);
    }

    private function tree(): array
    {
        $tree = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root.'/.workflow', \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($this->root));
            if (str_starts_with($path, '/.workflow/.locks')) {
                continue;
            }
            $tree[$path] = $file->isDir() ? null : file_get_contents($file->getPathname());
        }
        ksort($tree);

        return $tree;
    }

    public static function rawProofLayouts(): iterable
    {
        foreach (['legacy', 'v2'] as $format) {
            foreach (['flat', 'nested'] as $layout) {
                yield $format.' '.$layout => [$format, $layout];
            }
        }
    }

    #[DataProvider('rawProofLayouts')]
    public function testRawProofDifferentialAcrossActualCompletionRoutes(string $format, string $layout): void
    {
        $id = 'T-001';
        $item = $this->store->load($id);
        $path = $this->store->itemPath($id);
        if ($layout === 'nested') {
            $nested = $this->root.'/.workflow/items/E-001/T-001';
            self::assertTrue(rename(dirname($path), $nested));
            $path = $nested.'/item.md';
        }
        $run = 'R-'.str_repeat('d', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Synthetic fixture',
            'success_criteria' => ['Fixture'], 'permissions' => ['actions' => ['accept-review'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1], 'status' => 'active',
            'status_reason' => null, 'recovery' => null, 'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $base = $item->toArray();
        $base['status'] = 'review';
        $base['extension'] = ['number' => 42, 'string' => '42', 'null_value' => null, 'sequence' => [1, '1']];
        $receipt = static fn ($at, $role = 'verifier', $status = 'done'): array =>
            ['role' => $role, 'status' => $status, 'at' => $at, 'note' => 'preserve'];
        $actualClock = \Workflow\Support\Clock::now();
        $cases = [
            ['integer', 20261211, $receipt('20261211'), 'malformed', false],
            ['boolean', true, $receipt('1'), 'malformed', false],
            ['other boolean', false, $receipt('0'), 'malformed', false],
            ['float', 1.5, $receipt('1.5'), 'malformed', false],
            ['numeric string', '20261211', $receipt('20261211'), 'malformed', false],
            ['short string', '1', $receipt('1'), 'malformed', false],
            ['empty', '', $receipt(''), 'malformed', false],
            ['whitespace', ' ', $receipt(' '), 'malformed', false],
            ['invalid date', '2026-02-29T00:00:00Z', $receipt('2026-02-29T00:00:00Z'), 'malformed', false],
            ['missing zone', '2026-01-01T00:00:00', $receipt('2026-01-01T00:00:00'), 'malformed', false],
            ['invalid offset', '2026-01-01T00:00:00+24:00', $receipt('2026-01-01T00:00:00+24:00'), 'malformed', false],
            ['padded', ' 2026-01-01T00:00:00Z ', $receipt(' 2026-01-01T00:00:00Z '), 'malformed', false],
            ['future', '2099-01-01T00:00:00Z', $receipt('2099-01-01T00:00:00Z'), 'future', false],
            ['missing timestamp', '__missing__', $receipt('2026-01-01T00:00:00Z'), 'absent', false],
            ['null timestamp', null, $receipt('2026-01-01T00:00:00Z'), 'absent', false],
            ['missing receipt', '2026-01-01T00:00:00Z', '__missing__', 'malformed', false],
            ['null receipt', '2026-01-01T00:00:00Z', null, 'malformed', false],
            ['scalar receipt', '2026-01-01T00:00:00Z', 'legacy receipt', 'malformed', false],
            ['sequence receipt', '2026-01-01T00:00:00Z', [], 'malformed', false],
            ['empty mapping receipt', '2026-01-01T00:00:00Z', '__empty_map__', 'malformed', false],
            ['missing at', '2026-01-01T00:00:00Z', ['role' => 'verifier', 'status' => 'done'], 'malformed', false],
            ['numeric at', '2026-01-01T00:00:00Z', $receipt(20260101), 'malformed', false],
            ['boolean at', '2026-01-01T00:00:00Z', $receipt(true), 'malformed', false],
            ['sequence at', '2026-01-01T00:00:00Z', $receipt([]), 'malformed', false],
            ['mapping at', '2026-01-01T00:00:00Z', $receipt(['nested' => 'value']), 'malformed', false],
            ['null role', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', null), 'malformed', false],
            ['invalid role', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'invalid'), 'malformed', false],
            ['null status', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'verifier', null), 'malformed', false],
            ['invalid status', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'verifier', 'invalid'), 'malformed', false],
            ['different instant', '2026-01-01T00:00:00Z', $receipt('2026-01-02T00:00:00Z'), 'stale', false],
            ['same instant offset', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00+00:00'), 'stale', false],
            ['worker', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'worker'), 'stale', false],
            ['failed', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z', 'verifier', 'failed'), 'stale', false],
            ['valid Z', '2026-01-01T00:00:00Z', $receipt('2026-01-01T00:00:00Z'), 'current', true],
            ['valid UTC', '2026-01-01T00:00:00+00:00', $receipt('2026-01-01T00:00:00+00:00'), 'current', true],
            ['valid offset', '2026-01-01T01:00:00+01:00', $receipt('2026-01-01T01:00:00+01:00'), 'current', true],
            ['valid fraction', '2026-01-01T00:00:00.123456789Z', $receipt('2026-01-01T00:00:00.123456789Z'), 'current', true],
            ['actual clock', $actualClock, $receipt($actualClock), 'current', true],
        ];
        $board = $this->root.'/.workflow/board.html';
        foreach ($cases as [$name, $timestamp, $lastResult, $classification, $verified]) {
            $data = $base;
            if ($timestamp === '__missing__') unset($data['verified_at']); else $data['verified_at'] = $timestamp;
            if ($lastResult === '__missing__') {
                unset($data['last_result']);
            } else {
                $data['last_result'] = $lastResult === '__empty_map__' ? [] : $lastResult;
            }
            $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
            if ($lastResult === '__empty_map__') {
                self::assertStringContainsString('last_result: []', $raw);
                $raw = str_replace('last_result: []', 'last_result: {}', $raw);
            }
            file_put_contents($path, $raw);
            $typed = ItemStore::typedMetadata($raw, false);
            self::assertSame($classification, ItemLifecycle::classifyRawVerification($typed, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), $name);
            foreach ([false, true] as $json) {
                [$exit, $output] = $this->runCli(['command' => 'validate', '--json' => $json]);
                self::assertSame(0, $exit, $name.' '.$output);
                $expected = match ($classification) {
                    'malformed' => 'malformed or unconfirmed verification',
                    'stale' => 'verification is stale',
                    'future' => 'future and unconfirmed',
                    default => null,
                };
                if ($expected !== null) self::assertStringContainsString($expected, $output, $name);
                self::assertSame($raw, file_get_contents($path));
            }
            $boardBefore = file_get_contents($board);
            [$exit, $output] = $this->runProcess(['close', $id, '--run', $run, '--reason', 'synthetic', '--json']);
            if ($verified) {
                self::assertSame(0, $exit, $name.' '.$output);
                $response = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                self::assertTrue($response['verified']);
                self::assertSame($run, $response['automated_acceptance']['run_id']);
                $accepted = ItemStore::typedMetadata(file_get_contents($path), false);
                self::assertCount(1, $accepted->automated_events);
                self::assertSame('accept-review', $accepted->automated_events[0]->action);
                self::assertSame($run, $accepted->automated_events[0]->run_id);
                unset($accepted->status, $accepted->updated, $accepted->automated_events);
                $expected = clone $typed;
                unset($expected->status, $expected->updated);
                self::assertSame(json_encode($expected, JSON_THROW_ON_ERROR), json_encode($accepted, JSON_THROW_ON_ERROR), $name);
            } else {
                self::assertNotSame(0, $exit, $name.' '.$output);
                self::assertStringNotContainsString('"verified": true', $output);
                self::assertSame($raw, file_get_contents($path));
                self::assertSame($boardBefore, file_get_contents($board));
            }
            file_put_contents($path, $raw);
            [$textExit, $text] = $this->runProcess(['close', $id]);
            self::assertSame(0, $textExit, $name.' '.$text);
            if ($classification === 'stale') {
                self::assertStringContainsString('recorded verification is stale', $text, $name);
            } elseif ($classification === 'malformed') {
                self::assertStringContainsString('verification metadata is malformed or unconfirmed', $text, $name);
            } elseif ($classification === 'future') {
                self::assertStringContainsString('local clock could be wrong', $text, $name);
            } elseif ($classification === 'absent') {
                self::assertStringContainsString('ordinary unverified completion', $text, $name);
            } else {
                self::assertStringNotContainsString('without a current verifier receipt', $text, $name);
            }
            file_put_contents($path, $raw);
            [$exit, $output] = $this->runProcess(['close', $id, '--json']);
            self::assertSame(0, $exit, $name.' '.$output);
            self::assertSame($verified, json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified'], $name);
            $after = ItemStore::typedMetadata(file_get_contents($path), false);
            unset($typed->status, $typed->updated, $after->status, $after->updated);
            self::assertSame(json_encode($typed, JSON_THROW_ON_ERROR), json_encode($after, JSON_THROW_ON_ERROR), $name);
            self::assertSame($format === 'v2', str_starts_with(file_get_contents($path), '<!-- workflow-item-v2 -->'));
        }
        foreach (['[]', '{}'] as $collection) {
            $data = $base;
            $data['verified_at'] = null;
            $data['last_result'] = $receipt('2026-01-01T00:00:00Z');
            $raw = $format === 'v2' ? FrontMatter::renderV2($data, $item->body) : FrontMatter::render($data, $item->body);
            self::assertStringContainsString('verified_at: null', $raw);
            $raw = str_replace('verified_at: null', 'verified_at: '.$collection, $raw);
            if ($format === 'v2') {
                $raw = preg_replace_callback('/(<!-- workflow-end-v2 \d+ \d+ )(\d+)( -->\n)\z/',
                    static fn (array $m): string => $m[1].((int) $m[2] - 2).$m[3], $raw);
            }
            file_put_contents($path, $raw);
            $boardBefore = file_get_contents($board);
            foreach ([['close', $id], ['close', $id, '--json'],
                ['close', $id, '--run', $run, '--reason', 'synthetic', '--json']] as $arguments) {
                [$exit, $output] = $this->runProcess($arguments);
                self::assertNotSame(0, $exit, $output);
                self::assertStringNotContainsString('"verified": true', $output);
                self::assertSame($raw, file_get_contents($path));
                self::assertSame($boardBefore, file_get_contents($board));
            }
            foreach ([false, true] as $json) {
                [$exit, $output] = $this->runCli(['command' => 'validate', '--json' => $json]);
                self::assertNotSame(0, $exit, $output);
                if ($json) self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['ok']);
                self::assertSame($raw, file_get_contents($path));
                self::assertSame($boardBefore, file_get_contents($board));
            }
        }
    }

    public function testCancelledToDonePreservesCancellationAndAttribution(): void
    {
        $item = $this->store->load('T-001');
        $path = $this->store->itemPath('T-001');
        $body = $item->body."\n- Prior cancellation was recorded.\n";
        foreach (['legacy', 'v2'] as $format) {
            foreach ([false, true] as $hasProof) {
                foreach ([false, true] as $force) {
                    $data = $item->toArray();
                    $data['status'] = 'cancelled';
                    $data['verified_at'] = $hasProof ? '2026-01-01T00:00:00Z' : null;
                    $data['last_result'] = $hasProof
                        ? ['role' => 'verifier', 'status' => 'done', 'at' => '2026-01-01T00:00:00Z']
                        : null;
                    $data['extension'] = ['note' => 'preserve'];
                    $raw = $format === 'v2' ? FrontMatter::renderV2($data, $body) : FrontMatter::render($data, $body);
                    file_put_contents($path, $raw);
                    $args = ['command' => 'close', 'id' => 'T-001', '--json' => true];
                    if ($force) $args['--force'] = true;
                    [$exit, $output] = $this->runCli($args);
                    self::assertSame(0, $exit, $output);
                    self::assertSame($hasProof, json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
                    $after = FrontMatter::parse(file_get_contents($path));
                    self::assertSame('done', $after['data']['status']);
                    self::assertSame($data['verified_at'], $after['data']['verified_at']);
                    self::assertSame($data['last_result'], $after['data']['last_result']);
                    self::assertSame($data['extension'], $after['data']['extension']);
                    self::assertStringContainsString('Prior cancellation was recorded.', $after['body']);
                    if ($force && !$hasProof) {
                        self::assertStringContainsString('Verification exception: explicit --force', $after['body']);
                    } else {
                        self::assertStringNotContainsString('Verification exception: explicit --force', $after['body']);
                    }
                    self::assertStringNotContainsString('Accepted:', $after['body']);
                    if (!$force) {
                        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--force' => true, '--json' => true]);
                        self::assertSame(0, $exit, $output);
                        self::assertSame($hasProof, json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
                        $repeat = FrontMatter::parse(file_get_contents($path));
                        self::assertSame($after['data']['verified_at'], $repeat['data']['verified_at']);
                        self::assertSame($after['data']['last_result'], $repeat['data']['last_result']);
                        self::assertSame($after['data']['extension'], $repeat['data']['extension']);
                        self::assertStringNotContainsString('Verification exception: explicit --force', $repeat['body']);
                    }
                }
            }
        }
    }

    public static function historicalCompletionLayouts(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['legacy', 'v2'] as $format) {
                foreach (['flat', 'nested'] as $layout) {
                    yield "$kind $format $layout" => [$kind, $format, $layout];
                }
            }
        }
    }

    #[DataProvider('historicalCompletionLayouts')]
    public function testHistoricalCompletionPreservesAllTypedMetadataAndBodyBytes(string $kind, string $format, string $layout): void
    {
        if ($kind === 'subtask') {
            [$exit, $output] = $this->runCli(['command' => 'new', 'title' => 'Child', '--kind' => 'subtask', '--parent' => 'T-001']);
            self::assertSame(0, $exit, $output);
        }
        $id = $kind === 'task' ? 'T-001' : 'S-001';
        $item = $this->store->load($id);
        $path = $this->store->itemPath($id);
        if ($layout === 'nested') {
            $parentPath = $kind === 'task' ? 'E-001' : 'E-001/T-001';
            $destination = $this->root.'/.workflow/items/'.$parentPath.'/'.$id;
            if (!is_dir(dirname($destination))) self::assertTrue(mkdir(dirname($destination), 0777, true));
            self::assertTrue(rename(dirname($path), $destination));
            $path = $destination.'/item.md';
        }
        $body = "## Plan\r\n\r\nOriginal plan  \r\n\r\n## Design\r\n\r\nOriginal design\r\n"
            ."\r\n## Progress\r\n\r\n- Existing cancellation and receipt.  \r\n  continuation\r\n"
            ."\r\n## Unknown\r\n\r\nKeep trailing spaces  \r\n\r\n";
        $receipt = ['role' => 'verifier', 'status' => 'done', 'at' => '2025-01-01T00:00:00Z', 'extra' => ['x' => 1]];
        foreach (['cancel', 'repeat', 'cancelled-to-done'] as $route) {
            foreach (['current', 'stale', 'integer', 'missing', 'null'] as $proof) {
                foreach ([false, true] as $force) {
                    $data = $item->toArray();
                    $data['status'] = match ($route) { 'cancel' => 'todo', 'repeat' => 'done', default => 'cancelled' };
                    $data['verified_at'] = $proof === 'integer' ? 20261211 : ($proof === 'null' ? null : '2025-01-01T00:00:00Z');
                    $data['last_result'] = $receipt;
                    if ($proof === 'stale') $data['last_result']['at'] = '2025-01-02T00:00:00Z';
                    if ($proof === 'integer') $data['last_result']['at'] = '20261211';
                    if ($proof === 'missing') { unset($data['verified_at'], $data['last_result']); }
                    $data['last_approved_scope'] = ['legacy' => ['number' => 42, 'text' => '  42  ', 'list' => [null, 42, '42']]];
                    $data['extension'] = ['empty_map' => [], 'empty_list' => [], 'null_value' => null, 'mixed' => [1, 1.0, '1']];
                    $raw = $this->historicalFixture($data, $body, $format);
                    file_put_contents($path, $raw);
                    $before = ItemStore::typedMetadata($raw, false);
                    self::assertInstanceOf(\stdClass::class, $before->extension->empty_map);
                    self::assertSame([], $before->extension->empty_list);
                    self::assertTrue(property_exists($before->extension, 'null_value'));
                    self::assertFalse(property_exists($before->extension, 'missing_value'));
                    $args = ['command' => 'close', 'id' => $id, '--json' => true];
                    if ($route === 'cancel') $args['--status'] = 'cancelled';
                    if ($force) $args['--force'] = true;
                    [$exit, $output] = $this->runCli($args);
                    $label = "$kind $format $layout $route $proof force=".($force ? 'yes' : 'no');
                    self::assertSame(0, $exit, $label.' '.$output);
                    $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame($route === 'cancel' ? 'cancelled' : 'done', $result['status'], $label);
                    self::assertSame($proof === 'current', $result['verified'], $label);
                    $afterRaw = file_get_contents($path);
                    $after = ItemStore::typedMetadata($afterRaw, false);
                    unset($before->status, $before->updated, $after->status, $after->updated);
                    self::assertSame(serialize($before), serialize($after), $label);
                    $afterBody = $this->fixtureBody($afterRaw);
                    $prefix = 0;
                    while ($prefix < strlen($body) && ($body[$prefix] ?? null) === ($afterBody[$prefix] ?? null)) $prefix++;
                    $insertedLength = strlen($afterBody) - strlen($body);
                    self::assertGreaterThan(0, $insertedLength, $label);
                    self::assertSame(substr($body, $prefix), substr($afterBody, $prefix + $insertedLength), $label);
                    self::assertStringNotContainsString('Accepted:', $afterBody, $label);
                    $exception = $route === 'cancelled-to-done' && $force && $proof !== 'current';
                    if ($exception) self::assertStringContainsString('Verification exception: explicit --force', $afterBody, $label);
                    else self::assertStringNotContainsString('Verification exception: explicit --force', $afterBody, $label);
                }
            }
        }
        $board = $this->root.'/.workflow/board.html';
        $orphan = dirname($path).'/.item.md.unrelated.tmp';
        file_put_contents($orphan, 'unrelated');
        foreach (['cancel', 'repeat', 'cancelled-to-done'] as $route) {
            foreach (['approval', 'tag', 'bare-tag', 'alias', 'duplicate'] as $invalid) {
                foreach ([false, true] as $force) {
                    $data = $item->toArray();
                    $data['status'] = match ($route) { 'cancel' => 'todo', 'repeat' => 'done', default => 'cancelled' };
                    $data['extension'] = ['empty_map' => [], 'empty_list' => []];
                    if ($invalid === 'approval') $data['approval'] = 'malformed history';
                    $mutation = match ($invalid) {
                        'tag' => 'empty_map: !!str 123',
                        'bare-tag' => 'empty_map: ! 123',
                        'alias' => "empty_map: &anchor [one]\n  alias: *anchor",
                        'duplicate' => "empty_map: {}\n  empty_map: []",
                        default => null,
                    };
                    $raw = $this->historicalFixture($data, $body, $format, $mutation);
                    file_put_contents($path, $raw);
                    file_put_contents($board, 'unchanged board');
                    $args = ['command' => 'close', 'id' => $id, '--json' => true];
                    if ($route === 'cancel') $args['--status'] = 'cancelled';
                    if ($force) $args['--force'] = true;
                    [$exit, $output] = $this->runCli($args);
                    $label = "$kind $format $layout $route $invalid force=".($force ? 'yes' : 'no');
                    self::assertNotSame(0, $exit, $label.' '.$output);
                    self::assertStringNotContainsString('"verified": true', $output, $label);
                    self::assertSame($raw, file_get_contents($path), $label);
                    self::assertSame('unchanged board', file_get_contents($board), $label);
                    self::assertSame('unrelated', file_get_contents($orphan), $label);
                }
            }
        }
    }

    private function historicalFixture(array $data, string $body, string $format, ?string $mutation = null): string
    {
        $raw = $format === 'v2' ? FrontMatter::renderV2($data, $body) : FrontMatter::render($data, $body);
        if ($format === 'legacy') {
            $end = strpos($raw, "\n---\n", 4);
            self::assertNotFalse($end);
            $header = str_replace('empty_map: []', $mutation ?? 'empty_map: {}', substr($raw, 0, $end + 1));
            return $header."---\n".$body;
        }
        self::assertSame(1, preg_match('/\n<!-- workflow-end-v2 (\d+) (\d+) (\d+) -->\n\z/', $raw, $m));
        $intro = substr($raw, 0, (int) $m[1]);
        $offset = (int) $m[1] + strlen("\n<!-- workflow-body-v2 -->\n") + (int) $m[2] + strlen("\n## Workflow metadata\n\n");
        $yaml = str_replace('empty_map: []', $mutation ?? 'empty_map: {}', substr($raw, $offset, (int) $m[3]));
        return $intro."\n<!-- workflow-body-v2 -->\n".$body."\n## Workflow metadata\n\n".$yaml
            ."\n<!-- workflow-end-v2 ".strlen($intro).' '.strlen($body).' '.strlen($yaml)." -->\n";
    }

    private function fixtureBody(string $raw): string
    {
        if (str_starts_with($raw, '<!-- workflow-item-v2 -->')) {
            self::assertSame(1, preg_match('/\n<!-- workflow-end-v2 (\d+) (\d+) (\d+) -->\n\z/', $raw, $m));
            return substr($raw, (int) $m[1] + strlen("\n<!-- workflow-body-v2 -->\n"), (int) $m[2]);
        }
        $end = strpos($raw, "\n---\n", 4);
        self::assertNotFalse($end);
        return substr($raw, $end + 5);
    }

    public function testCloseRejectsInvalidGraphWithoutReplacingItemOrBoard(): void
    {
        $target = $this->store->load('T-001');
        $dependency = $this->store->load('T-002');
        $path = $this->store->itemPath('T-001');
        $dependencyPath = $this->store->itemPath('T-002');
        $dependency->dependsOn = ['T-001'];
        $dependencyRaw = FrontMatter::render($dependency->toArray(), $dependency->body);
        file_put_contents($dependencyPath, $dependencyRaw);
        $board = $this->root.'/.workflow/board.html';
        file_put_contents($board, 'unchanged board');
        foreach (['legacy', 'v2'] as $format) {
            foreach (['missing', 'self', 'cycle', 'parent'] as $case) {
                $data = $target->toArray();
                if ($case === 'missing') $data['depends_on'] = ['T-999'];
                if ($case === 'self') $data['depends_on'] = ['T-001'];
                if ($case === 'cycle') $data['depends_on'] = ['T-002'];
                if ($case === 'parent') $data['parent'] = 'T-002';
                $raw = $format === 'v2' ? FrontMatter::renderV2($data, $target->body) : FrontMatter::render($data, $target->body);
                file_put_contents($path, $raw);
                foreach ([false, true] as $force) {
                    $args = ['close', 'T-001', '--json'];
                    if ($force) $args[] = '--force';
                    [$exit, $output] = $this->runProcess($args);
                    self::assertNotSame(0, $exit, $case.' '.$output);
                    self::assertStringNotContainsString('"verified": true', $output);
                    self::assertSame($raw, file_get_contents($path));
                    self::assertSame($dependencyRaw, file_get_contents($dependencyPath));
                    self::assertSame('unchanged board', file_get_contents($board));
                }
            }
        }
    }

    public static function targetChanges(): iterable
    {
        foreach (['title=Changed', 'outcome=Changed', 'parent=none', 'scope_in=Changed', 'scope_out=Changed',
            'acceptance=Changed', 'depends_on=T-002', 'owns=changed.php'] as $assignment) {
            yield $assignment => [['command' => 'set', 'assignments' => [$assignment]]];
        }
        yield 'Plan' => [['command' => 'plan', '--text' => 'Changed Plan']];
        yield 'Design' => [['command' => 'design', '--text' => 'Changed Design']];
        yield 'Decisions' => [['command' => 'decide', 'decision' => 'Changed decision']];
    }

    #[DataProvider('targetChanges')]
    public function testOpenTargetChangesInvalidateVerificationButNotApprovalMetadata(array $input): void
    {
        $this->verify();
        $approval = $this->store->load('T-001')->approval;
        [$exit, $output] = $this->runCli($input + ['id' => 'T-001']);
        self::assertSame(0, $exit, $output);
        self::assertNull($this->store->load('T-001')->verifiedAt);
        self::assertEquals($approval, $this->store->load('T-001')->approval);
        if (in_array($input['command'], ['plan', 'design', 'decide'], true)
            || ($input['assignments'][0] ?? '') === 'owns=changed.php') {
            self::assertTrue($this->store->load('T-001')->isApproved());
        }
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--json' => true]);
        self::assertSame(0, $exit, $output);
        self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
        self::assertNull($this->store->load('T-001')->verifiedAt);
    }

    public static function invalidatingReceipts(): iterable
    {
        foreach (['worker', 'explorer', 'verifier'] as $role) {
            foreach (['done', 'failed', 'blocked', 'needs-decision'] as $status) {
                if ($role !== 'verifier' || $status !== 'done') {
                    yield $role.' '.$status => [$role, $status];
                }
            }
        }
    }

    #[DataProvider('invalidatingReceipts')]
    public function testReceiptClearsProofWithoutInferringStatus(string $role, string $status): void
    {
        $this->verify();
        $statusBefore = $this->store->load('T-001')->status;
        [$exit, $output] = $this->runCli([
            'command' => 'result', 'id' => 'T-001', '--role' => $role, '--status' => $status,
            '--finding' => 'New receipt.', '--artifacts' => ['new-report.md'],
        ]);
        self::assertSame(0, $exit, $output);
        $item = $this->store->load('T-001');
        self::assertNull($item->verifiedAt);
        self::assertSame($statusBefore, $item->status);
        self::assertContains('new-report.md', $item->artifacts);
    }

    #[DataProvider('invalidatingReceipts')]
    public function testReceiptsOtherThanVerifierDoneNeverPrintTheProofRecordedReminder(string $role, string $status): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'result', 'id' => 'T-001', '--role' => $role, '--status' => $status,
            '--finding' => 'No reminder here.', '--artifacts' => ['report.md'],
        ]);
        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('Verifier proof recorded', $output);
    }

    public function testNormalVerifyPhaseResultCloseSequenceVerifiesResultingArtifactReferences(): void
    {
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=verify']]);
        self::assertSame(0, $exit, $output);
        self::assertSame(Status::Todo, $this->store->load('T-001')->status);
        $this->verify(['verification.md']);
        $proof = $this->store->load('T-001')->verifiedAt;
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=verify', 'priority=7']]);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'Checked.', '--json' => true]);
        self::assertSame(0, $exit, $output);
        self::assertTrue(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
        $item = $this->store->load('T-001');
        self::assertSame(Status::Done, $item->status);
        self::assertSame($proof, $item->verifiedAt);
        self::assertContains('verification.md', $item->artifacts);
        self::assertStringNotContainsString('Verification exception', $item->body);
        self::assertTrue($item->isApproved());
    }

    public function testSetDoneIsAtomicAndCannotBypassVerifiedCloseGate(): void
    {
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['priority=9', 'status=done']]);
        self::assertSame(2, $exit, $output);
        self::assertSame($before, $this->tree());
        $this->verify();
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=done', 'title=Changed']]);
        self::assertSame(2, $exit, $output);
        self::assertSame($before, $this->tree());
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=done']]);
        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('Use workflow close', $output);
        self::assertSame($before, $this->tree());
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'No review applies.']);
        self::assertSame(0, $exit, $output);
        self::assertTrue(ItemLifecycle::hasCurrentVerification($this->store->load('T-001')));
    }

    public static function doneMutations(): iterable
    {
        yield from self::targetChanges();
        foreach (['draft', 'todo', 'in-progress', 'cancelled'] as $status) {
            yield 'reopen '.$status => [['command' => 'set', 'assignments' => ['status='.$status]]];
        }
        foreach (self::invalidatingReceipts() as $name => [$role, $status]) {
            yield 'receipt '.$name => [[
                'command' => 'result', '--role' => $role, '--status' => $status, '--finding' => 'New work.',
            ]];
        }
        yield 'forced cancellation' => [['command' => 'close', '--status' => 'cancelled', '--force' => true]];
    }

    #[DataProvider('doneMutations')]
    public function testDoneMaterialWorkRequiresExplicitFollowUpAndPreservesBytes(array $input): void
    {
        $this->verify();
        $this->close();
        $before = $this->tree();
        [$exit, $output] = $this->runCli($input + ['id' => 'T-001']);
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('create a new follow-up item', $output);
        self::assertSame($before, $this->tree());
        self::assertSame(['E-001', 'T-001', 'T-002'], $this->store->ids());
    }

    public function testDoneAllowsPhasePriorityAndNonmaterialProgressButNotNewVerifierTargets(): void
    {
        $this->verify(['verification.md']);
        $this->close();
        $proof = $this->store->load('T-001')->verifiedAt;
        foreach ([
            ['command' => 'set', 'assignments' => ['priority=1', 'phase=implement']],
            ['command' => 'log', 'message' => 'Historical handoff note.'],
        ] as $input) {
            [$exit, $output] = $this->runCli($input + ['id' => 'T-001']);
            self::assertSame(0, $exit, $output);
        }
        self::assertSame($proof, $this->store->load('T-001')->verifiedAt);
        self::assertSame(Status::Done, $this->store->load('T-001')->status);
        $this->verify(['verification.md']);
        $before = $this->tree();
        [$exit, $output] = $this->runCli([
            'command' => 'result', 'id' => 'T-001', '--role' => 'verifier', '--status' => 'done',
            '--finding' => 'New target.', '--artifacts' => ['different-target.md'],
        ]);
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('create a new follow-up item', $output);
        self::assertSame($before, $this->tree());
    }

    public function testForceRecordsUnverifiedExceptionAndNeverFabricatesVerifierSuccess(): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'result', 'id' => 'T-001', '--role' => 'worker', '--status' => 'done', '--finding' => 'Produced.',
        ]);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->runCli([
            'command' => 'close', 'id' => 'T-001', '--force' => true, '--direct' => true, '--reason' => 'Explicit exception.', '--json' => true,
        ]);
        self::assertSame(0, $exit, $output);
        self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
        $item = $this->store->load('T-001');
        self::assertNull($item->verifiedAt);
        self::assertSame('worker', $item->lastResult['role']);
        self::assertStringContainsString('Verification exception: explicit --force', $item->section('Progress'));
        self::assertStringContainsString('Explicit exception.', $item->section('Progress'));
        [, $output] = $this->runCli(['command' => 'validate']);
        self::assertStringContainsString('done without a verifier receipt', $output);
    }

    public function testForceCannotBypassStructuralRefusal(): void
    {
        $item = $this->store->load('T-001');
        $item->parent = 'T-002';
        file_put_contents($this->store->itemPath('T-001'), FrontMatter::render($item->toArray(), $item->body));
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--force' => true, '--direct' => true, '--reason' => 'test setup']);
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('task parent must be a epic', $output);
        self::assertSame($before, $this->tree());
    }

    public function testClosureCannotClaimCurrentProofWhenReasonChangesTrackedSections(): void
    {
        $this->verify();
        $reason = "Additional text\n\n## Design\n\nA second material design";
        $design = $this->store->load('T-001')->section('Design');
        [$exit, $output] = $this->runCli([
            'command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => $reason, '--confirmation' => "yes\n## Decisions\ninjected", '--json' => true,
        ]);
        self::assertSame(0, $exit, $output);
        self::assertTrue(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
        $item = $this->store->load('T-001');
        self::assertNotNull($item->verifiedAt);
        self::assertSame($design, $item->section('Design'));
        self::assertStringContainsString('    ## Design', $item->body);
        self::assertStringContainsString('    ## Decisions', $item->body);
        self::assertStringNotContainsString('Verification exception: explicit --force', $item->section('Progress'));
    }

    public function testLegacyDoneNoteDoesNotClaimANewForceException(): void
    {
        $item = $this->store->load('T-001');
        $item->status = Status::Done;
        file_put_contents($this->store->itemPath('T-001'), FrontMatter::render($item->toArray(), $item->body));
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'Historical note.']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('existing completed history; no new verification', $output);
        self::assertStringNotContainsString('forced', $output);
        $after = $this->store->load('T-001');
        self::assertNull($after->verifiedAt);
        self::assertStringNotContainsString('Verification exception', $after->body);
    }

    public function testUnrelatedMalformedRecordsDoNotTurnCommittedClosureIntoAFailure(): void
    {
        mkdir($this->store->itemsDir().'/T-090');
        $raw = FrontMatter::render([
            'id' => 'T-091', 'kind' => 'task', 'parent' => 'E-001', 'status' => 'not-a-status',
        ], '');
        file_put_contents($this->store->itemPath('T-090'), $raw);
        $this->verify();
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'test setup']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('child status was not fully checked', $output);
        self::assertTrue(ItemLifecycle::hasCurrentVerification($this->store->load('T-001')));
        self::assertSame(Status::Done, $this->store->load('T-001')->status);
        self::assertSame($raw, file_get_contents($this->store->itemPath('T-090')));
    }

    public function testFollowUpIsCreatedOnlyByAnExplicitNewCommand(): void
    {
        $this->verify();
        $this->close();
        $history = file_get_contents($this->store->itemPath('T-001'));
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=todo']]);
        self::assertSame(2, $exit, $output);
        self::assertFalse($this->store->exists('T-003'));
        [$exit, $output] = $this->runCli([
            'command' => 'new', 'title' => 'Explicit follow-up', '--parent' => 'E-001', '--depends' => ['T-001'],
        ]);
        self::assertSame(0, $exit, $output);
        self::assertSame(Status::Draft, $this->store->load('T-003')->status);
        self::assertNull($this->store->load('T-003')->approval);
        self::assertSame($history, file_get_contents($this->store->itemPath('T-001')));
    }

    private function newRoutine(array $options = []): string
    {
        [$exit, $output] = $this->runCli([
            'command' => 'new', 'title' => 'sample.txt is empty', '--routine' => true,
            '--owns' => ['sample.txt'], '--standalone-reason' => 'Standalone local request', '--json' => true,
        ] + $options);
        self::assertSame(0, $exit, $output);
        $created = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('todo', $created['status']);
        self::assertStringContainsString('not approval or permission', $created['routine_assessment']);
        return $created['id'];
    }

    public function testTwoCommandRoutineRouteRecordsActualSelfAttestedCheck(): void
    {
        $id = $this->newRoutine();
        $item = $this->store->load($id);
        self::assertSame('sample.txt is empty', $item->outcome);
        self::assertSame('derived from caller-supplied title', $item->extra['outcome_source']);
        self::assertSame([], $item->acceptance);
        self::assertNull($item->approval);

        file_put_contents($this->root.'/sample.txt', '');
        $before = hash_file('sha256', $this->root.'/sample.txt');
        $contents = file_get_contents($this->root.'/sample.txt');
        $checkedAt = gmdate('Y-m-d\TH:i:s\Z');
        $after = hash_file('sha256', $this->root.'/sample.txt');
        self::assertSame($before, $after);
        self::assertSame('', $contents);
        $text = 'worker; '.$checkedAt.'; local PHP '.PHP_VERSION.'; read sample.txt: 0 bytes; covers empty-file outcome; no relevant non-file state or material limits';
        [$exit, $output] = $this->runCli([
            'command' => 'close', 'id' => $id, '--self-check' => $text,
            '--checked-sha256' => $before, '--json' => true,
        ]);
        self::assertSame(0, $exit, $output);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('self-check', $result['completion_basis']);
        self::assertTrue($result['self_checked']);
        self::assertFalse($result['verified']);
        $closed = $this->store->load($id);
        self::assertSame(Status::Done, $closed->status);
        self::assertNull($closed->verifiedAt);
        self::assertNull($closed->lastResult);
        self::assertSame($text, $closed->extra['routine_self_checks'][0]['evidence']['text']);
        self::assertSame($before, $closed->extra['routine_self_checks'][0]['evidence']['sha256']);
        self::assertSame('current', RoutineAssessment::evaluate($closed)['status']);
    }

    public function testActualCliArgumentParsingSupportsTwoCommandRoutineRoute(): void
    {
        [$exit, $output] = $this->runProcess([
            'new', 'sample.txt is empty', '--routine', '--owns', 'sample.txt',
            '--standalone-reason', 'Standalone local request', '--json',
        ]);
        self::assertSame(0, $exit, $output);
        $id = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['id'];
        file_put_contents($this->root.'/sample.txt', '');
        $before = hash_file('sha256', $this->root.'/sample.txt');
        $checked = file_get_contents($this->root.'/sample.txt');
        $after = hash_file('sha256', $this->root.'/sample.txt');
        self::assertSame('', $checked);
        self::assertSame($before, $after);
        $evidence = 'worker; '.gmdate('Y-m-d\TH:i:s\Z').'; local PHP; read sample.txt: 0 bytes; covers outcome; no non-file state or material limits';
        [$exit, $output] = $this->runProcess(['close', $id, '--self-check', $evidence, '--checked-sha256', $before, '--json']);
        self::assertSame(0, $exit, $output);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('done', $result['status']);
        self::assertSame('self-check', $result['completion_basis']);
        self::assertFalse($result['verified']);
    }

    public function testRoutineStaleAssessmentRequiresSeparateReassessmentAndFreshCheck(): void
    {
        $id = $this->newRoutine();
        file_put_contents($this->root.'/sample.txt', '');
        [$exit, $output] = $this->runCli(['command' => 'plan', 'id' => $id, '--text' => 'Check the file after the edit.']);
        self::assertSame(0, $exit, $output);
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'Earlier check',
            '--checked-sha256' => hash('sha256', '')]);
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('reassessment is required', $output);
        self::assertSame($before, $this->tree());
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => $id, '--reassess' => true,
            'assignments' => ['title=Unseen change']]);
        self::assertSame(2, $exit, $output);
        self::assertSame($before, $this->tree());
        [$exit, $output] = $this->runProcess(['set', $id, '--reassess']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Routine reassessment recorded', $output);
        self::assertCount(2, $this->store->load($id)->extra['routine_assessments']);
        $actual = file_get_contents($this->root.'/sample.txt');
        self::assertSame('', $actual);
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'worker; freshly read 0 bytes; covers outcome; no non-file state or material limits',
            '--checked-sha256' => hash('sha256', $actual)]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('not independent verification or user acceptance', $output);
    }

    public function testStructuredFailedAttemptIsRecordedAndFreshEvidenceCloses(): void
    {
        $id = $this->newRoutine();
        file_put_contents($this->root.'/sample.txt', '');
        $evidence = [
            'version' => 1, 'checker' => 'worker', 'checked_at' => '2026-12-05T07:01:00Z',
            'environment' => 'local PHP', 'result' => 'unrun', 'checks' => [], 'snapshots' => [],
            'exclusions' => [], 'non_file_state' => 'none', 'limits' => [],
        ];
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'structured evidence',
            '--evidence-text' => json_encode($evidence, JSON_THROW_ON_ERROR), '--json' => true]);
        self::assertSame(1, $exit, $output);
        $record = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('unrun', $record['result']);
        self::assertSame('todo', $record['status']);
        self::assertFalse($record['self_checked']);
        self::assertCount(1, $this->store->load($id)->extra['routine_self_checks']);
        $evidence['result'] = 'pass';
        $evidence['checks'] = [['id' => 'read', 'required' => true, 'method' => 'read file',
            'result' => 'pass', 'observed' => '0 bytes', 'covers' => ['outcome']]];
        $evidence['snapshots'] = [['type' => 'file', 'path' => 'sample.txt', 'sha256' => hash_file('sha256', $this->root.'/sample.txt')]];
        $file = $this->root.'/check-evidence.json';
        file_put_contents($file, json_encode($evidence, JSON_THROW_ON_ERROR));
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'fresh structured evidence',
            '--evidence-file' => $file, '--json' => true]);
        self::assertSame(0, $exit, $output);
        self::assertFalse(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['verified']);
        self::assertCount(2, $this->store->load($id)->extra['routine_self_checks']);
    }

    public function testLegacyReviewAndRunGatesCannotBeBypassedBySelfCheck(): void
    {
        file_put_contents($this->root.'/sample.txt', '');
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => 'T-001', '--self-check' => 'claimed',
            '--checked-sha256' => hash('sha256', '')]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, $this->tree());
        $id = $this->newRoutine();
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['status=review']]);
        self::assertSame(0, $exit, $output);
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'claimed',
            '--checked-sha256' => hash('sha256', '')]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, $this->tree());
        foreach ([
            ['--run' => 'R-'.str_repeat('a', 32)],
            ['--force' => true], ['--direct' => true], ['--confirmation' => 'claimed acceptance'], ['--status' => 'cancelled'],
        ] as $forbidden) {
            [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'claimed',
                '--checked-sha256' => hash('sha256', '')] + $forbidden);
            self::assertSame(2, $exit, $output);
            self::assertSame($before, $this->tree());
        }
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', '--reassess' => true]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, $this->tree());
    }

    public function testRoutineCreationAndEvidenceInputValidationAreAtomic(): void
    {
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--routine' => true, '--kind' => 'epic']);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, $this->tree());
        $id = $this->newRoutine();
        $before = $this->tree();
        foreach ([
            ['--evidence-text' => '{}', '--checked-sha256' => hash('sha256', '')],
            ['--evidence-text' => 'not JSON'],
            ['--evidence-text' => '[]'],
            ['--checked-sha256' => 'invalid'],
        ] as $evidence) {
            [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'claim'] + $evidence);
            self::assertNotSame(0, $exit, $output);
            self::assertSame($before, $this->tree());
        }
    }

    public function testRoutineExplicitOutcomeAndAcceptanceAreNotInvented(): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'new', 'title' => 'Check a file', '--routine' => true, '--outcome' => 'Exact observed outcome',
            '--acceptance' => ['[user] criterion one', '[review] criterion two'], '--owns' => ['sample.txt'],
            '--standalone-reason' => 'Local request', '--json' => true,
        ]);
        self::assertSame(0, $exit, $output);
        $created = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('caller-supplied outcome', $created['outcome_source']);
        $item = $this->store->load($created['id']);
        self::assertSame('Exact observed outcome', $item->outcome);
        self::assertSame(['[user] criterion one', '[review] criterion two'], $item->acceptance);
        self::assertArrayNotHasKey('outcome_source', $item->extra);
    }

    public function testRoutineDirectRunProvenanceAndStaleApprovalRemainGated(): void
    {
        $id = $this->newRoutine();
        file_put_contents($this->root.'/sample.txt', '');
        $item = $this->store->load($id);
        $item->approval = new Approval('2026-12-05T07:01:00+00:00', 'automated', $item->scopeHash(), null, 'scope_hash',
            ['kind' => 'automated', 'run_id' => 'R-'.str_repeat('a', 32)]);
        file_put_contents($this->store->itemPath($id), FrontMatter::render($item->toArray(), $item->body));
        $before = $this->tree();
        foreach ([
            ['command' => 'set', 'id' => $id, '--reassess' => true],
            ['command' => 'close', 'id' => $id, '--self-check' => 'check', '--checked-sha256' => hash('sha256', '')],
        ] as $input) {
            [$exit, $output] = $this->runCli($input);
            self::assertNotSame(0, $exit, $output);
            self::assertStringContainsString('automated', $output);
            self::assertSame($before, $this->tree());
        }
        $item->approval = new Approval('2026-12-05T07:01:00+00:00', 'user', $item->scopeHash());
        file_put_contents($this->store->itemPath($id), FrontMatter::render($item->toArray(), $item->body));
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['title=Changed after approval']]);
        self::assertSame(0, $exit, $output);
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => $id, '--reassess' => true]);
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('stale approvals', $output);
        self::assertSame($before, $this->tree());
    }

    public function testRoutineChangedBytesCannotCloseAndSelfCheckDoesNotExecuteText(): void
    {
        $id = $this->newRoutine();
        file_put_contents($this->root.'/sample.txt', 'before');
        $hash = hash_file('sha256', $this->root.'/sample.txt');
        file_put_contents($this->root.'/sample.txt', 'after');
        $before = $this->tree();
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => 'claimed check',
            '--checked-sha256' => $hash]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, $this->tree());
        $actual = file_get_contents($this->root.'/sample.txt');
        $text = 'worker; actual read '.strlen($actual).' bytes; shell text: touch sentinel; covers outcome; no non-file state or material limits';
        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--self-check' => $text,
            '--checked-sha256' => hash('sha256', $actual)]);
        self::assertSame(0, $exit, $output);
        self::assertFileDoesNotExist($this->root.'/sentinel');
    }

    public function testOrdinaryApprovalCannotEraseDirectRunProvenanceFromRoutineItem(): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'new', 'title' => 'Routine under run', '--parent' => 'E-001',
            '--routine' => true, '--owns' => ['sample.txt'], '--json' => true,
        ]);
        self::assertSame(0, $exit, $output);
        $id = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['id'];
        $run = 'R-'.str_repeat('a', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['scope-approve', 'design-approve'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $this->store->approveScopeForRun($id, $run);
        $path = $this->store->itemPath($id);
        $before = file_get_contents($path);
        foreach ([[], ['--by' => 'human', '--confirmation' => 'yes'], ['--delta' => true]] as $options) {
            [$exit, $output] = $this->runCli(['command' => 'approve', 'id' => $id] + $options);
            self::assertNotSame(0, $exit, $output);
            self::assertStringContainsString('Direct automated approval provenance', $output);
            self::assertSame($before, file_get_contents($path));
            self::assertSame($run, $this->store->load($id)->approval->provenance['run_id']);
        }
        file_put_contents($this->root.'/sample.txt', '');
        [$exit, $output] = $this->runCli([
            'command' => 'close', 'id' => $id, '--self-check' => 'self-attested',
            '--checked-sha256' => hash('sha256', ''),
        ]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, file_get_contents($path));
        $this->store->approveDesignForRun($id, $run, 'Approved run design');
        $before = file_get_contents($path);
        [$exit, $output] = $this->runCli([
            'command' => 'design', 'id' => $id, '--text' => 'Ordinary replacement', '--approve' => true,
        ]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($run, $this->store->load($id)->designApproval->provenance['run_id']);
    }

    public function testOrdinaryDesignApprovalCannotEraseTheOnlyDirectRunMarker(): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'new', 'title' => 'Routine design only', '--parent' => 'E-001',
            '--routine' => true, '--owns' => ['sample.txt'], '--json' => true,
        ]);
        self::assertSame(0, $exit, $output);
        $id = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['id'];
        [$exit, $output] = $this->runCli(['command' => 'approve', 'id' => $id]);
        self::assertSame(0, $exit, $output);
        $run = 'R-'.str_repeat('b', 32);
        (new RunStore($this->root))->create(Run::fromArray([
            'version' => 1, 'id' => $run, 'autonomous' => true, 'goal' => 'Fixture',
            'success_criteria' => ['criterion'],
            'permissions' => ['actions' => ['design-approve'], 'roots' => ['E-001']],
            'limits' => ['expires_at' => '2099-01-01T00:00:00Z', 'max_roots' => 1],
            'status' => 'active', 'status_reason' => null, 'recovery' => null,
            'created_at' => '2020-01-01T00:00:00Z', 'updated_at' => '2020-01-01T00:00:00Z',
        ]));
        $this->store->approveDesignForRun($id, $run, 'Automated design');
        $path = $this->store->itemPath($id);
        $before = file_get_contents($path);
        [$exit, $output] = $this->runCli(['command' => 'design', 'id' => $id,
            '--text' => 'Manual replacement', '--approve' => true]);
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('Direct automated approval provenance', $output);
        self::assertSame($before, file_get_contents($path));
        self::assertNull($this->store->load($id)->approval->provenance);
        self::assertSame($run, $this->store->load($id)->designApproval->provenance['run_id']);
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => $id, '--reassess' => true]);
        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, file_get_contents($path));
    }
}
