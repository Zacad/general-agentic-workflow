<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\Phase;
use Workflow\Domain\Status;
use Workflow\Domain\Item;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\Approval;
use Workflow\Store\ItemStore;
use Workflow\Tests\WorkflowTestCase;

final class PlanDesignStateTest extends WorkflowTestCase
{
    private ItemStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            ['command' => 'init', '--name' => 'plan-design-state'],
            ['command' => 'new', 'title' => 'Epic', '--kind' => 'epic'],
            ['command' => 'new', 'title' => 'Target', '--parent' => 'E-001'],
            ['command' => 'plan', 'id' => 'T-001', '--text' => 'Original Plan'],
            ['command' => 'design', 'id' => 'T-001', '--text' => 'Original Design'],
            ['command' => 'approve', 'id' => 'T-001'],
            ['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=verify']],
        ] as $input) {
            $this->succeed($input);
        }
        $this->store = new ItemStore($this->root);
    }

    private function runCli(array|string $input): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $input = is_array($input)
            ? new ArrayInput(['--project' => $this->root] + $input)
            : new StringInput('--project '.escapeshellarg($this->root).' '.$input);
        $exit = $application->run($input, $output);

        return [$exit, $output->fetch()];
    }

    private function succeed(array $input): void
    {
        [$exit, $output] = $this->runCli($input);
        self::assertSame(0, $exit, $output);
    }

    private function source(string $source, string $content): array
    {
        if ($source === 'text') {
            return ['--text' => $content];
        }

        $path = $this->root.'/content.md';
        file_put_contents($path, $content);

        return ['--file' => $path];
    }

    private function staleBoard(): void
    {
        file_put_contents($this->root.'/.workflow/board.html', 'stale board');
    }

    private function assertBoardRefreshed(Phase $phase): void
    {
        $board = (string) file_get_contents($this->root.'/.workflow/board.html');
        self::assertStringNotContainsString('stale board', $board);
        self::assertStringContainsString('task · '.$phase->value.' · p2', $board);
    }

    private function snapshot(): array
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

    private function verify(): void
    {
        $this->succeed([
            'command' => 'result', 'id' => 'T-001', '--role' => 'verifier', '--status' => 'done',
            '--finding' => 'Checked frozen target.',
        ]);
        self::assertNotNull($this->store->load('T-001')->verifiedAt);
    }

    public static function commands(): iterable
    {
        yield 'plan' => ['plan'];
        yield 'design' => ['design'];
    }

    public static function contentOnlyInputs(): iterable
    {
        foreach (['plan', 'design'] as $command) {
            foreach (['text', 'file'] as $source) {
                foreach ([Status::Draft, Status::Todo, Status::InProgress, Status::Cancelled] as $status) {
                    yield "$command $source {$status->value}" => [$command, $source, $status];
                }
            }
        }
    }

    #[DataProvider('contentOnlyInputs')]
    public function testNoFlagsReplaceOnlyContentWithoutRewindingState(string $command, string $source, Status $status): void
    {
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status='.$status->value]]);
        $before = $this->store->load('T-001');
        $this->staleBoard();
        $content = "\n  Revised content\n\n### Checks\n\nKeep $1 and \\ literal.\n";

        $this->succeed(['command' => $command, 'id' => 'T-001'] + $this->source($source, $content));

        $after = $this->store->load('T-001');
        self::assertSame(trim($content), $after->section(ucfirst($command)));
        $other = $command === 'plan' ? 'Design' : 'Plan';
        self::assertSame('Original '.$other, $after->section($other));
        self::assertSame($before->status, $after->status);
        self::assertSame($before->phase, $after->phase);
        self::assertSame($before->approval?->toArray(), $after->approval?->toArray());
        self::assertTrue($after->isApproved());
        $this->assertBoardRefreshed(Phase::Verify);
    }

    public static function phases(): iterable
    {
        foreach (['plan', 'design'] as $command) {
            foreach (Phase::cases() as $phase) {
                yield "$command {$phase->value}" => [$command, $phase];
            }
        }
    }

    #[DataProvider('phases')]
    public function testExplicitPhaseDoesNotInferStatusOrRequirePhaseOrder(string $command, Phase $phase): void
    {
        $approval = $this->store->load('T-001')->approval?->toArray();
        $this->staleBoard();
        $this->succeed([
            'command' => $command, 'id' => 'T-001', '--text' => 'Revised content',
            '--phase' => $phase->value,
        ]);

        $item = $this->store->load('T-001');
        self::assertSame('Revised content', $item->section(ucfirst($command)));
        self::assertSame($phase, $item->phase);
        self::assertSame(Status::Todo, $item->status);
        self::assertSame($approval, $item->approval?->toArray());
        self::assertTrue($item->isApproved());
        $this->assertBoardRefreshed($phase);
    }

    #[DataProvider('commands')]
    public function testStartAloneChangesStatusWithoutChangingPhase(string $command): void
    {
        $approval = $this->store->load('T-001')->approval?->toArray();
        $this->staleBoard();
        $this->succeed(['command' => $command, 'id' => 'T-001', '--text' => 'Revised content', '--start' => true]);

        $item = $this->store->load('T-001');
        self::assertSame('Revised content', $item->section(ucfirst($command)));
        self::assertSame(Status::InProgress, $item->status);
        self::assertSame(Phase::Verify, $item->phase);
        self::assertSame($approval, $item->approval?->toArray());
        self::assertTrue($item->isApproved());
        $this->assertBoardRefreshed(Phase::Verify);
        self::assertStringContainsString('In progress <span class="count">1</span>', (string) file_get_contents($this->root.'/.workflow/board.html'));
    }

    public static function flaggedSources(): iterable
    {
        foreach (['plan', 'design'] as $command) {
            foreach (['text', 'file'] as $source) {
                yield "$command $source" => [$command, $source];
            }
        }
    }

    #[DataProvider('flaggedSources')]
    public function testCombinedFlagsUpdateContentAndStateAndReuseVerificationInvalidation(string $command, string $source): void
    {
        $this->verify();
        $before = $this->store->load('T-001');
        $this->staleBoard();
        $this->succeed([
            'command' => $command, 'id' => 'T-001', '--phase' => 'implement', '--start' => true,
        ] + $this->source($source, 'Revised content'));

        $item = $this->store->load('T-001');
        self::assertSame('Revised content', $item->section(ucfirst($command)));
        self::assertSame(Phase::Implement, $item->phase);
        self::assertSame(Status::InProgress, $item->status);
        self::assertNull($item->verifiedAt);
        self::assertSame($before->approval?->toArray(), $item->approval?->toArray());
        self::assertSame($before->scopeHash(), $item->scopeHash());
        self::assertTrue($item->isApproved());
        $this->assertBoardRefreshed(Phase::Implement);
    }

    #[DataProvider('commands')]
    public function testFlagsAddNoApprovalReadinessOrMissingSectionGate(string $command): void
    {
        $this->succeed([
            'command' => 'new', 'title' => 'Unapproved dependent', '--parent' => 'E-001', '--depends' => ['T-001'],
        ]);
        $this->succeed([
            'command' => $command, 'id' => 'T-002', '--text' => 'First content', '--phase' => 'verify', '--start' => true,
        ]);

        $item = $this->store->load('T-002');
        self::assertSame('First content', $item->section(ucfirst($command)));
        self::assertNull($item->approval);
        self::assertSame(Status::InProgress, $item->status);
        self::assertSame(Phase::Verify, $item->phase);
        self::assertSame(['T-001'], $item->dependsOn);
    }

    public static function invalidInputs(): iterable
    {
        foreach (['plan', 'design'] as $command) {
            foreach (['no source', 'both sources', 'missing file', 'directory', 'invalid phase', 'empty phase',
                'unsupported status', 'unsupported close', 'missing phase value', 'start value', 'extra argument'] as $case) {
                yield "$command $case" => [$command, $case];
            }
        }
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputsPreserveAllRecordAndBoardBytes(string $command, string $case): void
    {
        $source = $this->source('file', 'Revised content');
        $options = match ($case) {
            'no source' => [],
            'both sources' => ['--text' => 'Revised content'] + $source,
            'missing file' => ['--file' => $this->root.'/missing.md'],
            'directory' => ['--file' => $this->root],
            'invalid phase' => ['--text' => 'Revised content', '--phase' => 'release'],
            'empty phase' => ['--text' => 'Revised content', '--phase' => ''],
            'unsupported status' => ['--text' => 'Revised content', '--status' => 'done'],
            'unsupported close' => ['--text' => 'Revised content', '--close' => true],
            default => ['--text' => 'Revised content'],
        };
        $input = ['command' => $command, 'id' => 'T-001'] + $options + ['--phase' => 'implement', '--start' => true];
        $input = match ($case) {
            'missing phase value' => "$command T-001 --text Revised --start --phase",
            'start value' => "$command T-001 --text Revised --phase implement --start=yes",
            'extra argument' => "$command T-001 --text Revised --phase implement --start extra",
            default => $input,
        };
        $before = $this->snapshot();

        [$exit, $output] = $this->runCli($input);

        self::assertNotSame(0, $exit, $output);
        self::assertSame($before, $this->snapshot());
    }

    public static function doneChanges(): iterable
    {
        foreach (['plan', 'design'] as $command) {
            yield "$command content" => [$command, 'Revised content', []];
            yield "$command content and phase" => [$command, 'Revised content', ['--phase' => 'implement']];
            yield "$command combined" => [$command, 'Revised content', ['--phase' => 'implement', '--start' => true]];
            yield "$command reopen only" => [$command, 'Original '.ucfirst($command), ['--start' => true]];
        }
    }

    #[DataProvider('doneChanges')]
    public function testCompletedMaterialEditsAndReopeningUseSharedFollowUpRefusal(string $command, string $content, array $flags): void
    {
        $this->verify();
        $this->succeed(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'test setup']);
        $before = $this->snapshot();

        [$exit, $output] = $this->runCli(['command' => $command, 'id' => 'T-001', '--text' => $content] + $flags);

        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('create a new follow-up item', $output);
        self::assertStringContainsString('explicitly approve its scope', $output);
        self::assertSame($before, $this->snapshot());
        self::assertSame(['E-001', 'T-001'], $this->store->ids());
    }

    public function testDesignApproveRecordsHashOfTheJustWrittenDesignInOneMutation(): void
    {
        [$exit, $output] = $this->runCli([
            'command' => 'design', 'id' => 'T-001', '--text' => 'Approved content',
            '--approve' => true, '--by' => 'adam', '--confirmation' => 'Proceed with this design',
        ]);
        self::assertSame(0, $exit, $output);

        $item = $this->store->load('T-001');
        self::assertSame('Approved content', $item->section('Design'));
        self::assertSame($item->designHash(), $item->designApproval?->hash);
        self::assertSame('adam', $item->designApproval?->by);
        self::assertSame('Proceed with this design', $item->designApproval?->confirmation);
        self::assertTrue($item->isDesignApproved());
        self::assertSame(Status::Todo, $item->status);
        self::assertSame(Phase::Verify, $item->phase);
        // The design gate is separate from the scope approval record.
        self::assertTrue($item->isApproved());
        $raw = (string) file_get_contents($this->store->itemPath('T-001'));
        self::assertStringContainsString('design_hash', $raw);
        self::assertStringContainsString('design_approval', $raw);
        self::assertStringContainsString('Design updated for T-001', $output);
        self::assertStringContainsString('hash: ', $output);
        self::assertStringContainsString('Recorded design approval by adam at ', $output);
        self::assertStringContainsString('— this certifies an explicit user confirmation of design hash ', $output);
        self::assertStringContainsString('if confirmation was implicit, record it via workflow log T-001', $output);
    }

    public function testBareDesignApproveDefaultsToUnspecifiedAndSkipsConfirmation(): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'Approved content', '--approve' => true]);

        $item = $this->store->load('T-001');
        self::assertSame('unspecified', $item->designApproval?->by);
        self::assertNull($item->designApproval?->confirmation);
        self::assertTrue($item->isDesignApproved());
        self::assertStringNotContainsString('confirmation:', (string) file_get_contents($this->store->itemPath('T-001')));
    }

    public function testDesignApproveComposesWithPhaseAndStartFlags(): void
    {
        $this->staleBoard();
        $this->succeed([
            'command' => 'design', 'id' => 'T-001', '--text' => 'Approved content',
            '--phase' => 'implement', '--start' => true, '--approve' => true,
        ]);

        $item = $this->store->load('T-001');
        self::assertSame('Approved content', $item->section('Design'));
        self::assertSame(Phase::Implement, $item->phase);
        self::assertSame(Status::InProgress, $item->status);
        self::assertTrue($item->isDesignApproved());
        self::assertSame($item->designHash(), $item->designApproval?->hash);
        self::assertTrue($item->isApproved());
        $this->assertBoardRefreshed(Phase::Implement);
    }

    public function testContentOnlyDesignWriteStalesTheDesignApprovalButNotScopeApproval(): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'Approved content', '--approve' => true]);
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'Revised content']);

        $item = $this->store->load('T-001');
        self::assertSame('Revised content', $item->section('Design'));
        self::assertTrue($item->hasStaleDesignApproval());
        self::assertTrue($item->isApproved());
        self::assertSame(Status::Todo, $item->status);
        self::assertSame(Phase::Verify, $item->phase);

        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-001', '--for' => 'worker']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('STALE (recorded approval does not cover current Design)', $output);
    }

    public function testRoutineWritesKeepTheDesignApprovalCurrent(): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'Approved content', '--approve' => true]);
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['priority=7']]);
        $this->succeed([
            'command' => 'result', 'id' => 'T-001', '--role' => 'worker', '--status' => 'done',
            '--finding' => 'Produced against the approved design.',
        ]);
        $this->succeed(['command' => 'plan', 'id' => 'T-001', '--text' => 'Revised Plan']);

        $item = $this->store->load('T-001');
        self::assertTrue($item->isDesignApproved());
        self::assertTrue($item->isApproved());
    }

    public function testDesignApproveRefusesEpicsAndPreservesAllBytes(): void
    {
        $before = $this->snapshot();

        [$exit, $output] = $this->runCli([
            'command' => 'design', 'id' => 'E-001', '--text' => 'Epic scope map', '--approve' => true,
        ]);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('tasks and subtasks', $output);
        self::assertSame($before, $this->snapshot());
        self::assertNull($this->store->load('E-001')->designApproval);
    }

    public function testDesignApproveOnDoneUsesTheSharedFollowUpRefusal(): void
    {
        $this->verify();
        $this->succeed(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'test setup']);
        $before = $this->snapshot();

        [$exit, $output] = $this->runCli([
            'command' => 'design', 'id' => 'T-001', '--text' => 'Original Design', '--approve' => true,
        ]);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('create a new follow-up item', $output);
        self::assertStringContainsString('explicitly approve its scope', $output);
        self::assertSame($before, $this->snapshot());
    }

    public function testDesignApproveDoesNotPromoteDraftStatus(): void
    {
        $this->succeed(['command' => 'new', 'title' => 'Draft task', '--parent' => 'E-001']);
        $this->succeed(['command' => 'design', 'id' => 'T-002', '--text' => 'Approved content', '--approve' => true]);

        $item = $this->store->load('T-002');
        self::assertSame(Status::Draft, $item->status);
        self::assertTrue($item->isDesignApproved());
        self::assertNull($item->approval);
    }

    #[DataProvider('commands')]
    public function testUnchangedCompletedContentWithPhaseOnlyIsNotANewHistoryGate(string $command): void
    {
        $this->verify();
        $this->succeed(['command' => 'close', 'id' => 'T-001', '--direct' => true, '--reason' => 'test setup']);
        $before = $this->store->load('T-001');
        $this->succeed([
            'command' => $command, 'id' => 'T-001', '--text' => 'Original '.ucfirst($command), '--phase' => 'plan',
        ]);

        $item = $this->store->load('T-001');
        self::assertSame(Status::Done, $item->status);
        self::assertSame(Phase::Plan, $item->phase);
        self::assertSame($before->verifiedAt, $item->verifiedAt);
        self::assertSame($before->approval?->toArray(), $item->approval?->toArray());
    }

    #[DataProvider('commands')]
    public function testSetRemainsAvailableForManualStateCorrections(string $command): void
    {
        $this->succeed([
            'command' => $command, 'id' => 'T-001', '--text' => 'Revised content', '--phase' => 'implement', '--start' => true,
        ]);
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=todo', 'phase=explore']]);

        $item = $this->store->load('T-001');
        self::assertSame('Revised content', $item->section(ucfirst($command)));
        self::assertSame(Status::Todo, $item->status);
        self::assertSame(Phase::Explore, $item->phase);
        self::assertTrue($item->isApproved());
    }

    public static function designSyntaxCases(): iterable
    {
        yield 'absent' => ["## Plan\n\nP", false];
        yield 'empty EOF' => ["## Design", false];
        yield 'whitespace' => ["## Design \t\n \t\n", false];
        yield 'comments' => ["## Design\n<!-- only\n## Progress\nhidden -->", false];
        yield 'heading only' => ["## Design\n### Heading\n", false];
        yield 'fences only' => ["## Design\n```\n```\n", false];
        yield 'duplicate empty primary' => ["## Design\n## Design\nlater", false];
        yield 'separated empty primary' => ["## Design\n## Progress\nhistory\n## Design\nlater", false];
        yield 'inside comment' => ["<!--\n## Design\nfake\n-->", false];
        yield 'inside fence' => ["```\n## Design\nfake\n```", false];
        yield 'placeholder' => ["## Design\nTBD", true];
        yield 'not yet' => ["## Design\nnot yet designed", true];
        yield 'link' => ["## Design\nhttps://example.test", true];
        yield 'code' => ["## Design\n```php\nreturn 1;\n```", true];
        yield 'fenced C preprocessor' => ["## Design\n```c\n# include <stdio.h>\n```", true];
        yield 'fenced heading-like code' => ["## Design\n~~~c\n# define X 1\n~~~", true];
        yield 'heading outside empty fence' => ["## Design\n### Heading\n```c\n \n```\n", false];
        yield 'comment inside fence' => ["## Design\n```c\n<!-- hidden\nmore hidden -->\n```", false];
        yield 'multiline comment then code' => ["## Design\n<!-- hidden\nstill hidden -->\n```c\n# include <stdio.h>\n```", true];
        yield 'unclosed comment masks fenced code' => ["## Design\n<!-- hidden\n```c\n# include <stdio.h>\n```", false];
        yield 'empty tilde fence' => ["## Design\n~~~~c\n \t\n~~~~", false];
        yield 'shorter delimiter alone' => ["## Design\n````\n```\n````", false];
        yield 'subsection CRLF' => ["## Design\r\n### Choice\r\nActual approach\r\n", true];
        yield 'primary and duplicate' => ["## Design\nprimary\n## Design\nlater", true];
    }

    #[DataProvider('designSyntaxCases')]
    public function testDesignPresenceIsSyntacticAndUsesPrimary(string $body, bool $present): void
    {
        self::assertSame($present, Item::designLayout($body)['present']);
    }

    public function testFencedCIsVisibleAndSupportsSeparateAndAtomicStarts(): void
    {
        $code = "```c\n# include <stdio.h>\n```";
        $this->succeed(['command' => 'new', 'title' => 'C fixture', '--parent' => 'E-001']);
        $this->succeed(['command' => 'design', 'id' => 'T-002', '--text' => $code]);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-002', '--for' => 'verifier', '--json' => true]);
        self::assertSame(0, $exit, $output);
        $packet = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $packet['design']);
        self::assertSame('present', $packet['design_presence']);
        self::assertNull($packet['implementation_start_warning']);
        $this->succeed(['command' => 'set', 'id' => 'T-002', 'assignments' => ['phase=implement']]);
        self::assertNull($this->store->load('T-002')->designApproval);

        $this->succeed(['command' => 'new', 'title' => 'Atomic C fixture', '--parent' => 'E-001']);
        $this->succeed(['command' => 'design', 'id' => 'T-003', '--text' => $code, '--phase' => 'implement', '--start' => true]);
        $item = $this->store->load('T-003');
        self::assertSame($code, $item->designSections()[0]);
        self::assertSame(Phase::Implement, $item->phase);
        self::assertSame(Status::InProgress, $item->status);
        self::assertNull($item->designApproval);
    }

    public static function duplicateWrites(): iterable
    {
        foreach (['text', 'file'] as $source) {
            foreach ([false, true] as $approve) {
                foreach (['', 'new primary'] as $content) {
                    yield "$source approve=".($approve ? 'yes' : 'no')." content=".($content === '' ? 'empty' : 'present') => [$source, $approve, $content];
                }
            }
        }
    }

    #[DataProvider('duplicateWrites')]
    public function testAtomicDesignReplacementPreservesSeparatedDuplicate(string $source, bool $approve, string $content): void
    {
        $this->store->mutate('T-001', static function (Item $item): void {
            $item->body = "## Plan\n\nOriginal Plan\n\n## Design\n\nOld primary\n\n## Progress\n\nHistory\n\n## Design\n\nOld duplicate\n";
        });
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'Old primary', '--approve' => true]);
        $oldApproval = $this->store->load('T-001')->designApproval?->toArray();
        $this->verify();
        $before = $this->snapshot();
        $args = ['command' => 'design', 'id' => 'T-001', '--phase' => 'implement', '--start' => true]
            + $this->source($source, $content);
        if ($approve) {
            $args['--approve'] = true;
        }
        [$exit, $output] = $this->runCli($args);
        if ($content === '') {
            self::assertSame(2, $exit, $output);
            self::assertStringContainsString('implementation marker requires a syntactically present recorded Design', $output);
            self::assertSame($before, $this->snapshot());
            return;
        }
        self::assertSame(0, $exit, $output);
        $item = $this->store->load('T-001');
        self::assertSame(['new primary', 'Old duplicate'], $item->designSections());
        self::assertStringContainsString('History', $item->body);
        self::assertStringContainsString('Additional Design sections were preserved', $output);
        if ($approve) {
            self::assertSame($item->designHash(), $item->designApproval?->hash);
            self::assertStringContainsString('all Design spans', $output);
        } else {
            self::assertSame($oldApproval, $item->designApproval?->toArray());
            self::assertTrue($item->hasStaleDesignApproval());
        }
        self::assertNull($item->verifiedAt);
    }

    public function testRepeatedStartsAndCancelledReopeningRefuseWithoutPrimary(): void
    {
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement', 'status=in-progress']]);
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '']);
        foreach ([
            ['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement']],
            ['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=in-progress']],
            ['command' => 'plan', 'id' => 'T-001', '--text' => 'Plan', '--start' => true],
            ['command' => 'design', 'id' => 'T-001', '--text' => '', '--start' => true],
        ] as $input) {
            $before = $this->snapshot();
            [$exit, $output] = $this->runCli($input);
            self::assertSame(2, $exit, $output);
            self::assertStringContainsString('implementation marker requires a syntactically present recorded Design', $output);
            self::assertSame($before, $this->snapshot());
        }
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=cancelled']]);
        foreach (['draft', 'todo', 'review', 'in-progress'] as $status) {
            $before = $this->snapshot();
            [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status='.$status]]);
            self::assertSame(2, $exit);
            self::assertSame($before, $this->snapshot());
        }
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=design', 'status=draft']]);
    }

    public function testSameStateBlankAtomicDesignCannotUseLaterDuplicateOrChangeProof(): void
    {
        $this->store->mutate('T-001', static function (Item $item): void {
            $item->body = "## Design\n\nprimary\n\n## Progress\n\nHistory\n\n## Design\n\nOld duplicate\n";
        });
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'primary',
            '--phase' => 'implement', '--start' => true, '--approve' => true]);
        $this->verify();
        foreach ([false, true] as $approve) {
            $input = ['command' => 'design', 'id' => 'T-001', '--text' => '',
                '--phase' => 'implement', '--start' => true];
            if ($approve) {
                $input['--approve'] = true;
            }
            $before = $this->snapshot();
            [$exit, $output] = $this->runCli($input);
            self::assertSame(2, $exit, $output);
            self::assertStringNotContainsString('Design updated', $output);
            self::assertSame($before, $this->snapshot());
        }
    }

    #[DataProvider('duplicateWrites')]
    public function testSameStateReplacementUsesCandidatePrimary(string $source, bool $approve, string $content): void
    {
        $this->store->mutate('T-001', static function (Item $item): void {
            $item->body = "## Design\n\nprimary\n\n## Progress\n\nHistory\n\n## Design\n\nLater\n";
        });
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement', 'status=in-progress']]);
        $input = ['command' => 'design', 'id' => 'T-001', '--phase' => 'implement', '--start' => true] + $this->source($source, $content);
        if ($approve) {
            $input['--approve'] = true;
        }
        $before = $this->snapshot();
        [$exit, $output] = $this->runCli($input);
        if ($content === '') {
            self::assertSame(2, $exit, $output);
            self::assertSame($before, $this->snapshot());
            return;
        }
        self::assertSame(0, $exit, $output);
        $item = $this->store->load('T-001');
        self::assertSame(['new primary', 'Later'], $item->designSections());
        self::assertSame($approve ? $item->designHash() : null, $item->designApproval?->hash);
    }

    public function testAmbiguousLayoutRefusesDesignWriteAndStartWithoutChangingBytes(): void
    {
        foreach (["<!--\n## Design\nfake\n-->", "```\n## Design\nfake\n```", "<!-- unclosed"] as $body) {
            $path = $this->store->itemPath('T-001');
            $parsed = FrontMatter::parse((string) file_get_contents($path));
            file_put_contents($path, FrontMatter::render($parsed['data'], $body));
            foreach ([
                ['command' => 'design', 'id' => 'T-001', '--text' => 'new'],
                ['command' => 'design', 'id' => 'T-001', '--text' => 'new', '--phase' => 'implement'],
            ] as $input) {
                $before = $this->snapshot();
                [$exit, $output] = $this->runCli($input);
                self::assertSame(2, $exit, $output);
                self::assertStringContainsString('ambiguous Design layout', $output);
                self::assertSame($before, $this->snapshot());
            }
        }
    }

    public static function creationCases(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach ([false, true] as $routine) {
                yield "$kind routine=".($routine ? 'yes' : 'no') => [$kind, $routine];
            }
        }
    }

    #[DataProvider('creationCases')]
    public function testNewImplementRefusesWithoutCreatingItem(string $kind, bool $routine): void
    {
        $before = $this->snapshot();
        $args = ['command' => 'new', 'title' => 'Missing Design', '--kind' => $kind,
            '--parent' => $kind === 'task' ? 'E-001' : 'T-001', '--phase' => 'implement'];
        if ($routine) {
            $args['--routine'] = true;
        }
        [$exit, $output] = $this->runCli($args);
        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('Cannot create task in implementation phase without a recorded Design; create it in plan or design phase, record its Design, then request phase=implement.', $output);
        self::assertSame($before, $this->snapshot());
    }

    public static function assignmentOrders(): iterable
    {
        yield 'phase first' => [['phase=implement', 'status=in-progress']];
        yield 'status first' => [['status=in-progress', 'phase=implement']];
    }

    #[DataProvider('assignmentOrders')]
    public function testSetMissingDesignRefusalAndRecovery(array $assignments): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '']);
        $before = $this->snapshot();
        [$exit, $output] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => $assignments]);
        self::assertSame(2, $exit, $output);
        self::assertSame($before, $this->snapshot());
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'A choice']);
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => $assignments]);
        self::assertNull($this->store->load('T-001')->designApproval);
    }

    public function testLastAssignmentWinsButInvalidEarlierValueIsStillRejected(): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '']);
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement', 'phase=design']]);
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=invalid', 'phase=design']]);
        self::assertSame(2, $exit);
        self::assertSame($before, $this->snapshot());
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=design', 'phase=IMPLEMENT']]);
        self::assertSame(2, $exit);
        self::assertSame($before, $this->snapshot());
    }

    #[DataProvider('assignmentOrders')]
    public function testCancellationDetourAndCombinedReopen(array $assignments): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '']);
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement', 'status=cancelled']]);
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => $assignments]);
        self::assertSame(2, $exit);
        self::assertSame($before, $this->snapshot());
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'Chosen']);
        $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => $assignments]);
        self::assertSame(Phase::Implement, $this->store->load('T-001')->phase);
    }

    public function testDuplicateReplacementOnCrLfLegacyAndV2(): void
    {
        foreach (['legacy', 'v2'] as $format) {
            $path = $this->store->itemPath('T-001');
            $parsed = FrontMatter::parse((string) file_get_contents($path));
            $body = "## Design\r\n\r\nOld\r\n\r\n## Decisions\r\n\r\nHistory\r\n\r\n## Design\r\n\r\nLater\r\n";
            $raw = $format === 'legacy' ? str_replace("\n", "\r\n", FrontMatter::render($parsed['data'], str_replace("\r\n", "\n", $body)))
                : FrontMatter::renderV2($parsed['data'], $body);
            file_put_contents($path, $raw);
            $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => 'New primary']);
            $item = $this->store->load('T-001');
            self::assertSame(['New primary', 'Later'], $item->designSections());
            self::assertStringContainsString('History', $item->body);
        }
    }

    public function testAdjacentDuplicatesSurviveNonStartingEdit(): void
    {
        $this->store->mutate('T-001', static function (Item $item): void {
            $item->body = "## Design\n\nprimary\n\n## Design\n\nsecond\n\n## Progress\n\nhistory\n";
        });
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '']);
        $item = $this->store->load('T-001');
        self::assertSame(['', 'second'], $item->designSections());
        self::assertStringContainsString('history', $item->body);
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'plan', 'id' => 'T-001', '--text' => 'P', '--phase' => 'implement']);
        self::assertSame(2, $exit);
        self::assertSame($before, $this->snapshot());
    }

    public function testRoutineDesignAndReassessmentRemainSeparateFromMarker(): void
    {
        $this->succeed(['command' => 'new', 'title' => 'Routine', '--routine' => true,
            '--standalone-reason' => 'Synthetic fixture', '--owns' => ['routine.txt']]);
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-002', 'assignments' => ['phase=implement']]);
        self::assertSame(2, $exit);
        self::assertSame($before, $this->snapshot());
        $this->succeed(['command' => 'design', 'id' => 'T-002', '--text' => 'Chosen approach', '--phase' => 'implement', '--start' => true]);
        $item = $this->store->load('T-002');
        self::assertNull($item->designApproval);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => 'T-002', '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('stale; assessment fingerprint', $output);
        $this->succeed(['command' => 'set', 'id' => 'T-002', '--reassess' => true]);
        $this->succeed(['command' => 'brief', 'id' => 'T-002', '--for' => 'worker']);
    }

    public function testPlanAndDesignStartsInOtherPhasesDoNotRequireDesign(): void
    {
        $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '']);
        foreach (['plan', 'explore', 'design', 'verify'] as $phase) {
            $this->succeed(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase='.$phase, 'status=todo']]);
            $this->succeed(['command' => 'plan', 'id' => 'T-001', '--text' => 'P', '--start' => true]);
            $this->succeed(['command' => 'design', 'id' => 'T-001', '--text' => '', '--start' => true]);
            self::assertSame($phase, $this->store->load('T-001')->phase->value);
        }
    }

    public function testMalformedLegacyRecordIsNotSilentlyRewritten(): void
    {
        $path = $this->store->itemPath('T-001');
        $parsed = FrontMatter::parse((string) file_get_contents($path));
        $parsed['data']['phase'] = 'not-a-phase';
        file_put_contents($path, FrontMatter::render($parsed['data'], $parsed['body']));
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement']]);
        self::assertNotSame(0, $exit);
        self::assertSame($before, $this->snapshot());
    }

    public function testMalformedYamlRefusesWithoutRewriting(): void
    {
        $path = $this->store->itemPath('T-001');
        file_put_contents($path, "---\nid: [unterminated\n---\n## Design\n");
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'set', 'id' => 'T-001', 'assignments' => ['phase=implement']]);
        self::assertNotSame(0, $exit);
        self::assertSame($before, $this->snapshot());
    }

    public static function legacyStartCases(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                foreach (['set-phase', 'set-status', 'plan-phase', 'plan-start', 'design-start',
                    'repeat-phase', 'repeat-status', 'plan-combined', 'design-combined', 'reopen'] as $route) {
                    yield "$kind $layout $route" => [$kind, $layout, $route];
                }
            }
        }
    }

    #[DataProvider('legacyStartCases')]
    public function testLegacyMarkerRoutesRefuseAndRecover(string $kind, string $layout, string $route): void
    {
        $id = $kind === 'task' ? 'T-002' : 'S-001';
        $parent = $kind === 'task' ? 'E-001' : 'T-001';
        $phase = in_array($route, ['set-phase', 'plan-phase'], true) ? 'design' : 'implement';
        $status = $route === 'reopen' ? 'cancelled' : (in_array($route,
            ['plan-start', 'design-start', 'repeat-phase', 'repeat-status', 'plan-combined', 'design-combined'], true)
            ? 'in-progress' : 'todo');
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Legacy fixture',
            'phase' => $phase, 'status' => $status];
        $body = "## Design\n\n## Progress\n\nHistory\n\n## Design\n\nOld duplicate\n";
        $prefix = $layout === 'flat' ? '' : ($kind === 'task' ? 'E-001/' : 'E-001/T-001/');
        $directory = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, $body));
        $input = match ($route) {
            'set-phase' => ['command' => 'set', 'id' => $id, 'assignments' => ['phase=implement']],
            'set-status' => ['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress']],
            'plan-phase' => ['command' => 'plan', 'id' => $id, '--text' => 'P', '--phase' => 'implement'],
            'plan-start' => ['command' => 'plan', 'id' => $id, '--text' => 'P', '--start' => true],
            'design-start' => ['command' => 'design', 'id' => $id, '--text' => '', '--start' => true],
            'repeat-phase' => ['command' => 'set', 'id' => $id, 'assignments' => ['phase=implement']],
            'repeat-status' => ['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress']],
            'plan-combined' => ['command' => 'plan', 'id' => $id, '--text' => 'P', '--phase' => 'implement', '--start' => true],
            'design-combined' => ['command' => 'design', 'id' => $id, '--text' => '', '--phase' => 'implement', '--start' => true],
            'reopen' => ['command' => 'set', 'id' => $id, 'assignments' => ['status=draft']],
        };
        $before = $this->snapshot();
        [$exit, $output] = $this->runCli($input);
        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('implementation marker requires a syntactically present recorded Design', $output);
        self::assertSame($before, $this->snapshot());
        $this->succeed(['command' => 'design', 'id' => $id, '--text' => 'Primary']);
        if (in_array($route, ['design-start', 'design-combined'], true)) {
            $input['--text'] = 'Primary';
        }
        $this->succeed($input);
        self::assertSame(['Primary', 'Old duplicate'], $this->store->load($id)->designSections());
        self::assertNull($this->store->load($id)->designApproval);
    }

    public static function legacyReopenCases(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                foreach (['draft', 'todo', 'review', 'in-progress'] as $status) {
                    yield "$kind $layout $status" => [$kind, $layout, $status];
                }
            }
        }
    }

    #[DataProvider('legacyReopenCases')]
    public function testEveryLegacyReopenStateRefusesAndRepairs(string $kind, string $layout, string $status): void
    {
        $id = $kind === 'task' ? 'T-002' : 'S-001';
        $parent = $kind === 'task' ? 'E-001' : 'T-001';
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Legacy fixture',
            'phase' => 'implement', 'status' => 'cancelled'];
        $prefix = $layout === 'flat' ? '' : ($kind === 'task' ? 'E-001/' : 'E-001/T-001/');
        $directory = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, "## Design\n\n## Progress\n\nHistory\n\n## Design\n\nLater\n"));
        $before = $this->snapshot();
        [$exit] = $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['status='.$status]]);
        self::assertSame(2, $exit);
        self::assertSame($before, $this->snapshot());
        $this->succeed(['command' => 'design', 'id' => $id, '--text' => 'Primary']);
        $this->succeed(['command' => 'set', 'id' => $id, 'assignments' => ['status='.$status]]);
        self::assertSame($status, $this->store->load($id)->status->value);
        self::assertSame(['Primary', 'Later'], $this->store->load($id)->designSections());
    }

    public static function legacyDuplicateReplacementCases(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                foreach (['text', 'file'] as $source) {
                    foreach ([false, true] as $approve) {
                        foreach (['entry', 'repeated'] as $state) {
                            foreach (['empty' => '', 'whitespace' => " \t\n", 'present' => 'New primary'] as $label => $content) {
                                yield implode(' ', [$kind, $layout, $source, $approve ? 'approve' : 'no approval', $state, $label])
                                    => [$kind, $layout, $source, $approve, $state, $content];
                            }
                        }
                    }
                }
            }
        }
    }

    #[DataProvider('legacyDuplicateReplacementCases')]
    public function testLegacySameStateDuplicateReplacement(string $kind, string $layout, string $source, bool $approve, string $state, string $content): void
    {
        $id = $kind === 'task' ? 'T-002' : 'S-001';
        $parent = $kind === 'task' ? 'E-001' : 'T-001';
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Legacy fixture',
            'phase' => $state === 'entry' ? 'design' : 'implement', 'status' => $state === 'entry' ? 'todo' : 'in-progress'];
        $prefix = $layout === 'flat' ? '' : ($kind === 'task' ? 'E-001/' : 'E-001/T-001/');
        $directory = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, "## Design\n\nOld primary\n\n## Progress\n\nHistory\n\n## Design\n\nLater\n"));
        $input = ['command' => 'design', 'id' => $id, '--phase' => 'implement', '--start' => true] + $this->source($source, $content);
        if ($approve) {
            $input['--approve'] = true;
        }
        $before = $this->snapshot();
        [$exit, $output] = $this->runCli($input);
        if (trim($content) === '') {
            self::assertSame(2, $exit, $output);
            self::assertSame($before, $this->snapshot());
            return;
        }
        self::assertSame(0, $exit, $output);
        $item = $this->store->load($id);
        self::assertSame(['New primary', 'Later'], $item->designSections());
        self::assertStringContainsString('History', $item->body);
        self::assertSame($approve ? $item->designHash() : null, $item->designApproval?->hash);
    }

    public static function legacyRepairCases(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                yield "$kind $layout" => [$kind, $layout];
            }
        }
    }

    #[DataProvider('legacyRepairCases')]
    public function testLegacyNonStartingRepairsRemainAvailable(string $kind, string $layout): void
    {
        $id = $kind === 'task' ? 'T-002' : 'S-001';
        $parent = $kind === 'task' ? 'E-001' : 'T-001';
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Legacy fixture',
            'phase' => 'implement', 'status' => 'in-progress'];
        $prefix = $layout === 'flat' ? '' : ($kind === 'task' ? 'E-001/' : 'E-001/T-001/');
        $directory = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, "## Plan\n\nP\n\n## Design\n\n## Progress\n"));
        $this->succeed(['command' => 'brief', 'id' => $id, '--for' => 'orchestrator']);
        $this->succeed(['command' => 'log', 'id' => $id, 'message' => 'Synthetic repair']);
        $this->succeed(['command' => 'set', 'id' => $id, 'assignments' => ['priority=4']]);
        $this->succeed(['command' => 'plan', 'id' => $id, '--text' => 'Updated plan']);
        $this->succeed(['command' => 'design', 'id' => $id, '--text' => '']);
        $this->succeed(['command' => 'set', 'id' => $id, 'assignments' => ['phase=design']]);
        self::assertSame('design', $this->store->load($id)->phase->value);
        self::assertFalse($this->store->load($id)->hasPresentDesign());
    }

    public static function legacyDesignWorkCases(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                foreach (['plan', 'explore', 'design', 'verify'] as $phase) {
                    foreach (['plan', 'design', 'set'] as $route) {
                        yield "$kind $layout $phase $route" => [$kind, $layout, $phase, $route];
                    }
                }
            }
        }
    }

    #[DataProvider('legacyDesignWorkCases')]
    public function testLegacyNonImplementationStartsStayAvailable(string $kind, string $layout, string $phase, string $route): void
    {
        $id = $kind === 'task' ? 'T-002' : 'S-001';
        $parent = $kind === 'task' ? 'E-001' : 'T-001';
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Legacy fixture',
            'phase' => $phase, 'status' => 'draft'];
        $prefix = $layout === 'flat' ? '' : ($kind === 'task' ? 'E-001/' : 'E-001/T-001/');
        $directory = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, "## Design\n\n"));
        $input = $route === 'set'
            ? ['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress']]
            : ['command' => $route, 'id' => $id, '--text' => $route === 'plan' ? 'Plan' : '', '--start' => true];
        $this->succeed($input);
        $item = $this->store->load($id);
        self::assertSame($phase, $item->phase->value);
        self::assertSame(Status::InProgress, $item->status);
        self::assertFalse($item->hasPresentDesign());
    }

    public static function approvalPresenceMatrix(): iterable
    {
        foreach (['task', 'subtask'] as $kind) {
            foreach (['flat', 'nested'] as $layout) {
                foreach (['none', 'current', 'stale'] as $approval) {
                    foreach ([false, true] as $present) {
                        foreach (['set-phase', 'set-combined', 'plan-phase', 'plan-combined', 'design-atomic'] as $route) {
                            yield "$kind $layout $approval ".($present ? 'present' : 'missing')." $route" => [$kind, $layout, $approval, $present, $route];
                        }
                    }
                }
            }
        }
    }

    #[DataProvider('approvalPresenceMatrix')]
    public function testDesignPresenceDoesNotDependOnApprovalState(string $kind, string $layout, string $approval, bool $present, string $route): void
    {
        $id = $kind === 'task' ? 'T-002' : 'S-001';
        $parent = $kind === 'task' ? 'E-001' : 'T-001';
        $data = ['id' => $id, 'kind' => $kind, 'parent' => $parent, 'title' => 'Legacy fixture',
            'phase' => 'design', 'status' => 'draft'];
        $body = $present ? "## Design\n\nChosen\n" : "## Design\n\n";
        $item = Item::fromArray($data, $body);
        if ($approval !== 'none') {
            $data['design_approval'] = Approval::forDesign('2026-01-01T00:00:00Z', 'fixture',
                $approval === 'current' ? $item->designHash() : str_repeat('0', 64))->toArray();
        }
        $prefix = $layout === 'flat' ? '' : ($kind === 'task' ? 'E-001/' : 'E-001/T-001/');
        $directory = $this->root.'/.workflow/items/'.$prefix.$id;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/item.md', FrontMatter::render($data, $body));
        $before = $this->snapshot();
        $input = match ($route) {
            'set-phase' => ['command' => 'set', 'id' => $id, 'assignments' => ['phase=implement']],
            'set-combined' => ['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress', 'phase=implement']],
            'plan-phase' => ['command' => 'plan', 'id' => $id, '--text' => 'P', '--phase' => 'implement'],
            'plan-combined' => ['command' => 'plan', 'id' => $id, '--text' => 'P', '--phase' => 'implement', '--start' => true],
            'design-atomic' => ['command' => 'design', 'id' => $id, '--text' => $present ? 'Chosen' : '', '--phase' => 'implement', '--start' => true],
        };
        [$exit, $output] = $this->runCli($input);
        self::assertSame($present ? 0 : 2, $exit, $output);
        if (!$present) {
            self::assertSame($before, $this->snapshot());
        } else {
            self::assertSame($data['design_approval'] ?? null, $this->store->load($id)->designApproval?->toArray());
        }
    }
}
