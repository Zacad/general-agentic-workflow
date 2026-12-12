<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\FrontMatter;
use Workflow\Store\ItemStore;
use Workflow\Tests\WorkflowTestCase;

final class CommandTest extends WorkflowTestCase
{
    /**
     * @return array{0: int, 1: string}
     */
    private function runCli(array $input): array
    {
        $application = new Application();
        $application->setAutoExit(false);

        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput(['--project' => $this->root] + $input), $output);

        return [$exit, $output->fetch()];
    }

    private function idFrom(string $output): string
    {
        if (preg_match('/([ETS]-\d+)/', $output, $match) !== 1) {
            self::fail('No item id in output: '.$output);
        }

        return $match[1];
    }

    public function testHappyPathAndApprovalStability(): void
    {
        [$exit] = $this->runCli(['command' => 'init', '--name' => 'test']);
        self::assertSame(0, $exit);

        [$exit, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        self::assertSame(0, $exit);
        $epic = $this->idFrom($output);

        [$exit, $output] = $this->runCli([
            'command' => 'new',
            'title' => 'Build the codec',
            '--kind' => 'task',
            '--parent' => $epic,
            '--owns' => ['cli/src/'],
        ]);
        self::assertSame(0, $exit);
        $task = $this->idFrom($output);

        [$exit] = $this->runCli([
            'command' => 'set',
            'id' => $task,
            'assignments' => [
                'acceptance=Round-trips without loss; Unknown keys preserved',
                'scope_in=Parsing; Round-trip',
                'scope_out=Migration',
            ],
        ]);
        self::assertSame(0, $exit);

        [$exit] = $this->runCli(['command' => 'approve', 'id' => $task, '--by' => 'adam']);
        self::assertSame(0, $exit);

        [$exit] = $this->runCli([
            'command' => 'plan',
            'id' => $task,
            '--text' => "1. Parse the front matter.\n2. Test the round-trip.",
        ]);
        self::assertSame(0, $exit);

        [$exit] = $this->runCli([
            'command' => 'decide',
            'id' => $task,
            'decision' => 'Use symfony/yaml; it is already a dependency.',
        ]);
        self::assertSame(0, $exit);

        // The design gate is the last readiness gate before worker dispatch.
        [$exit] = $this->runCli([
            'command' => 'design',
            'id' => $task,
            '--text' => 'Parse the front matter; test the round-trip.',
            '--approve' => true,
            '--by' => 'adam',
        ]);
        self::assertSame(0, $exit);

        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('approval: current', $output);
        self::assertStringContainsString('Round-trips without loss', $output);
        self::assertStringContainsString('1. Parse the front matter.', $output);
        self::assertStringContainsString('Use symfony/yaml', $output);

        // Routine changes must not invalidate the approval.
        $this->runCli(['command' => 'set', 'id' => $task, 'assignments' => ['status=in-progress', 'phase=implement']]);
        $this->runCli([
            'command' => 'result',
            'id' => $task,
            '--role' => 'worker',
            '--status' => 'done',
            '--finding' => 'Codec implemented.',
            '--artifacts' => ['cli/src/Domain/FrontMatter.php'],
        ]);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('stale', $output);

        // A scope change must invalidate it.
        $this->runCli(['command' => 'set', 'id' => $task, 'assignments' => ['acceptance=A different criterion']]);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('approval is stale', $output);

        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('STALE (recorded approval does not cover current scope)', $output);
        self::assertStringContainsString('Packet access is not permission', $output);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'orchestrator']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('STALE', $output);

        // Re-approval restores readiness.
        $this->runCli(['command' => 'approve', 'id' => $task, '--by' => 'adam']);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('approval: current', $output);
        [$exit] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
    }

    public function testResultCreatesNoExtraFiles(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);

        $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--status' => 'done',
            '--finding' => 'Done.',
            '--artifacts' => ['one.md', 'two.md'],
        ]);

        $entries = array_values(array_diff(scandir($this->root.'/.workflow/items/'.$id), ['.', '..']));
        self::assertSame(['item.md'], $entries);

        $item = file_get_contents($this->root.'/.workflow/items/'.$id.'/item.md');
        self::assertStringContainsString('Finding: Done.', $item);
        self::assertStringContainsString('artifacts:', $item);
    }

    public function testReadyRespectsDependenciesAndReportsApprovalHistory(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'First', '--kind' => 'epic']);
        $epic = $this->idFrom($output);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'A', '--kind' => 'task', '--parent' => $epic]);
        $a = $this->idFrom($output);

        [, $output] = $this->runCli([
            'command' => 'new',
            'title' => 'B',
            '--kind' => 'task',
            '--parent' => $epic,
            '--depends' => [$a],
        ]);
        $b = $this->idFrom($output);

        $this->runCli(['command' => 'approve', 'id' => $a]);
        $this->runCli(['command' => 'approve', 'id' => $b]);
        $this->runCli(['command' => 'design', 'id' => $a, '--text' => 'Design A.', '--approve' => true]);

        // A is ready. B waits for A.
        [, $output] = $this->runCli(['command' => 'ready', '--json' => true]);
        $ready = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertContains($a, array_column($ready, 'id'));
        self::assertNotContains($b, array_column($ready, 'id'));

        // Completing A makes B schedulable without inventing a Design approval.
        $this->runCli(['command' => 'close', 'id' => $a, '--status' => 'done', '--force' => true, '--direct' => true, '--reason' => 'test setup']);
        [, $output] = $this->runCli(['command' => 'ready', '--json' => true]);
        $ready = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertContains($b, array_column($ready, 'id'));

        $this->runCli(['command' => 'design', 'id' => $b, '--text' => 'Design B.', '--approve' => true]);
        [, $output] = $this->runCli(['command' => 'ready', '--json' => true]);
        $ready = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertContains($b, array_column($ready, 'id'));

        // A stale approval remains visible without withholding B.
        $this->runCli(['command' => 'set', 'id' => $b, 'assignments' => ['acceptance=changed']]);
        [, $output] = $this->runCli(['command' => 'ready', '--json' => true]);
        $ready = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertContains($b, array_column($ready, 'id'));
    }

    public function testWorkerBriefReportsOptionalDesignApprovalHistory(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task', '--parent' => $epic]);
        $task = $this->idFrom($output);
        $this->runCli(['command' => 'set', 'id' => $task, 'assignments' => ['acceptance=Criterion']]);
        $this->runCli(['command' => 'approve', 'id' => $task]);

        // The packet reports absent approval without treating access as permission.
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('design_approval: none', $output);
        self::assertStringContainsString('Packet access is not permission', $output);

        [$exit, $json] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker', '--json' => true]);
        self::assertSame(0, $exit, $json);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('none', $packet['design_approval']);
        self::assertStringContainsString('Packet access is not permission', $packet['coordination_notice']);

        foreach (['orchestrator', 'explorer', 'verifier'] as $role) {
            [$exit] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => $role]);
            self::assertSame(0, $exit, $role);
        }

        // Ready and status show the schedulable item and its missing Design.
        [, $output] = $this->runCli(['command' => 'ready', '--json' => true]);
        self::assertContains($task, array_column(json_decode($output, true, flags: JSON_THROW_ON_ERROR), 'id'));
        [, $output] = $this->runCli(['command' => 'status', '--json' => true]);
        $ready = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['ready'];
        $row = $ready[array_search($task, array_column($ready, 'item'), true)];
        self::assertSame('missing', $row['design_presence']);

        // Optional approval is visible everywhere.
        $this->runCli(['command' => 'design', 'id' => $task, '--text' => 'Task design.', '--approve' => true, '--by' => 'adam']);
        [, $output] = $this->runCli(['command' => 'ready', '--json' => true]);
        self::assertContains($task, array_column(json_decode($output, true, flags: JSON_THROW_ON_ERROR), 'id'));
        [, $output] = $this->runCli(['command' => 'status', '--json' => true]);
        self::assertNotContains(
            $task,
            array_column(json_decode($output, true, flags: JSON_THROW_ON_ERROR)['waiting'], 'item'),
        );
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('design_approval: current (adam, ', $output);

        // Any Design change stales the approval again.
        $this->runCli(['command' => 'design', 'id' => $task, '--text' => 'Revised design.']);
        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('STALE (recorded approval does not cover current Design)', $output);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Design approval is stale', $output);

        // Re-approval of the current Design restores a clean project.
        $this->runCli(['command' => 'design', 'id' => $task, '--text' => 'Revised design.', '--approve' => true]);
        [$exit] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
    }

    public function testVerifierReceiptAndBoard(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Board item', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);

        $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--role' => 'verifier',
            '--status' => 'done',
            '--finding' => 'Criterion passes.',
        ]);
        $this->runCli(['command' => 'close', 'id' => $id, '--status' => 'done', '--direct' => true, '--reason' => 'test setup']);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('done without a verifier receipt', $output);

        [$exit] = $this->runCli(['command' => 'board']);
        self::assertSame(0, $exit);

        $board = $this->root.'/.workflow/board.html';
        self::assertFileExists($board);
        $html = (string) file_get_contents($board);
        self::assertStringContainsString('Board item', $html);
        self::assertStringNotContainsString('href=', $html);
        self::assertStringNotContainsString('item.md', $html);
        self::assertStringContainsString('<meta http-equiv="refresh" content="5">', $html);
    }

    public function testBoardRefreshesAfterStateChanges(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);

        $board = $this->root.'/.workflow/board.html';
        self::assertFileExists($board);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'First title', '--kind' => 'epic']);
        $id = $this->idFrom($output);

        $html = (string) file_get_contents($board);
        self::assertStringContainsString('First title', $html);
        self::assertStringContainsString('Draft <span class="count">1</span>', $html);

        $this->runCli(['command' => 'approve', 'id' => $id]);
        $html = (string) file_get_contents($board);
        self::assertStringContainsString('Todo <span class="count">1</span>', $html);

        $this->runCli([
            'command' => 'set',
            'id' => $id,
            'assignments' => ['title=Renamed title', 'priority=7'],
        ]);
        $html = (string) file_get_contents($board);
        self::assertStringContainsString('Renamed title', $html);
        self::assertStringContainsString('p7', $html);

        $this->runCli(['command' => 'close', 'id' => $id, '--status' => 'done', '--force' => true, '--direct' => true, '--reason' => 'test setup']);
        $html = (string) file_get_contents($board);
        self::assertStringContainsString('Done <span class="count">1</span>', $html);
        self::assertStringContainsString('Renamed title', $html);
    }

    public function testNewJsonStaysCleanWhenBoardRefreshes(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);

        [$exit, $output] = $this->runCli([
            'command' => 'new',
            'title' => 'JSON item',
            '--json' => true,
        ]);

        self::assertSame(0, $exit);
        $data = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('T-001', $data['id']);
    }

    public function testCloseDoneRequiresVerifierReceipt(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Unverified', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);

        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--status' => 'done', '--direct' => true, '--reason' => 'test setup']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('no verifier receipt', $output);

        $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--role' => 'verifier',
            '--status' => 'done',
            '--finding' => 'Checked against the criteria.',
        ]);

        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--status' => 'done', '--direct' => true, '--reason' => 'test setup']);
        self::assertSame(0, $exit, $output);
    }

    public function testCloseForceOverridesVerifierRequirement(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Forced close', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);

        [$exit, $output] = $this->runCli([
            'command' => 'close',
            'id' => $id,
            '--status' => 'done',
            '--force' => true,
        ]);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('forced', $output);
    }

    public function testValidateWarnsAboutMissingPlanBeforeImplementation(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Planned later', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);
        $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress', 'phase=implement']]);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('implement without a plan', $output);

        $this->runCli(['command' => 'plan', 'id' => $id, '--text' => '1. Do the work.']);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
        self::assertStringNotContainsString('without a plan', $output);
    }

    public function testBriefWarnsAboutMissingPlanInImplementation(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Brief without plan', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);
        $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress', 'phase=implement']]);

        [, $output] = $this->runCli(['command' => 'brief', 'id' => $id]);
        self::assertStringContainsString('no Plan recorded', $output);

        $this->runCli(['command' => 'plan', 'id' => $id, '--text' => '1. Do the work.']);

        [, $output] = $this->runCli(['command' => 'brief', 'id' => $id]);
        self::assertStringNotContainsString('no Plan recorded', $output);
    }

    public function testStatusCapsLongSections(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);

        for ($i = 1; $i <= 8; $i++) {
            $this->runCli(['command' => 'new', 'title' => 'Draft '.$i, '--kind' => 'task']);
        }

        [$exit, $output] = $this->runCli(['command' => 'status']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('drafts (8)', $output);
        self::assertStringContainsString('… and 3 more', $output);
    }

    public function testVerifierBriefOmitsTheProducerClaim(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);
        $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--role' => 'worker',
            '--status' => 'done',
            '--finding' => 'Producer says it is fine.',
        ]);

        [, $output] = $this->runCli(['command' => 'brief', 'id' => $id, '--for' => 'verifier']);
        self::assertStringNotContainsString('Producer says it is fine.', $output);
        self::assertStringContainsString('producer claim: omitted', $output);
    }

    public function testClosingAParentWarnsAboutOpenChildren(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        [, $output] = $this->runCli([
            'command' => 'new',
            'title' => 'Child',
            '--kind' => 'task',
            '--parent' => $epic,
        ]);
        $child = $this->idFrom($output);

        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $epic, '--status' => 'done', '--force' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('children still open: '.$child, $output);
    }

    public function testJsonReadsAndGraph(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);

        [, $output] = $this->runCli([
            'command' => 'new',
            'title' => 'Task',
            '--kind' => 'task',
            '--parent' => $epic,
            '--depends' => [$epic],
        ]);
        $task = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $epic]);
        $this->runCli(['command' => 'approve', 'id' => $task]);
        $this->runCli(['command' => 'design', 'id' => $task, '--text' => 'Task design.', '--approve' => true]);

        foreach ([
            ['command' => 'status', '--json' => true],
            ['command' => 'ready', '--json' => true],
            ['command' => 'brief', 'id' => $task, '--for' => 'orchestrator', '--json' => true],
            ['command' => 'deps', 'id' => $task, '--json' => true],
            ['command' => 'validate', '--json' => true],
        ] as $input) {
            [$exit, $output] = $this->runCli($input);
            self::assertSame(0, $exit, $output);
            $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
        }

        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker', '--json' => true]);
        self::assertSame(0, $exit, $output);
        $packet = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$epic.' (todo)'], $packet['dependencies']);
        self::assertStringContainsString('Packet access is not permission', $packet['coordination_notice']);

        [$exit, $output] = $this->runCli(['command' => 'deps', '--graph' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString(sprintf('"%s" --> "%s"', $epic, $task), $output);
    }

    public function testShowSectionAndInitIdempotence(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [$exit, $output] = $this->runCli(['command' => 'init', '--name' => 'test']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Already initialized', $output);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'epic']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'plan', 'id' => $id, '--text' => "1. Do the work.\n2. Check it."]);

        [$exit, $output] = $this->runCli(['command' => 'show', 'id' => $id, '--section' => 'Plan']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('1. Do the work.', $output);
    }

    public function testSetRejectsUnknownFieldWithoutWriting(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Original', '--kind' => 'epic']);
        $id = $this->idFrom($output);

        [$exit] = $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['nope=1']]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('Original', (string) file_get_contents($this->root.'/.workflow/items/'.$id.'/item.md'));
    }

    public function testConcurrentWriteIsRefused(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'epic']);
        $id = $this->idFrom($output);

        $store = new \Workflow\Store\ItemStore($this->root);
        $lockDirectory = $this->root.'/.workflow/.locks';
        $factory = new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\FlockStore($lockDirectory));
        $lock = $factory->createLock('workflow-write');
        self::assertTrue($lock->acquire(false));

        try {
            $store->mutate($id, static function ($item): void {
                $item->title = 'Should not be written';
            });
            self::fail('A concurrent write should have been refused.');
        } catch (\Workflow\Domain\WorkflowException) {
            // Expected: the lock is held by another writer.
        } finally {
            $lock->release();
        }

        $store->mutate($id, static function ($item): void {
            $item->title = 'Sequential write works';
        });
        self::assertStringContainsString('Sequential write works', (string) file_get_contents($this->root.'/.workflow/items/'.$id.'/item.md'));
    }

    public function testReviewPrintsEpicPlanDesignAndChildren(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        $this->runCli(['command' => 'set', 'id' => $epic, 'assignments' => ['scope_in=Epic scope', 'acceptance=Epic criterion']]);
        $this->runCli(['command' => 'plan', 'id' => $epic, '--text' => 'Epic plan.']);
        $this->runCli(['command' => 'design', 'id' => $epic, '--text' => 'Epic design.']);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Child', '--kind' => 'task', '--parent' => $epic]);
        $child = $this->idFrom($output);
        $this->runCli(['command' => 'set', 'id' => $child, 'assignments' => ['scope_in=Child scope', 'acceptance=Child criterion']]);

        [$exit, $output] = $this->runCli(['command' => 'review', 'id' => $epic]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('## Decomposition', $output);
        self::assertStringContainsString('Epic plan.', $output);
        self::assertStringContainsString('Epic design.', $output);
        self::assertStringContainsString($child, $output);
        self::assertStringContainsString('Child criterion', $output);
    }

    public function testApprovePrintsActualScopeValues(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => [
            'outcome=Observable outcome',
            'scope_in=First scope;Second scope',
            'acceptance=First criterion;Second criterion',
        ]]);

        [$exit, $output] = $this->runCli(['command' => 'approve', 'id' => $id]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('kind: task', $output);
        self::assertStringContainsString('parent: none', $output);
        self::assertStringContainsString('title: Task', $output);
        self::assertStringContainsString('Observable outcome', $output);
        self::assertStringContainsString('First scope', $output);
        self::assertStringContainsString('Second scope', $output);
        self::assertStringContainsString('First criterion', $output);
        self::assertStringContainsString('Second criterion', $output);
        self::assertStringContainsString('hash:', $output);
    }

    public function testValidateReportsMissingItemsGracefully(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('OK', $output);
    }

    public function testBriefShowsDesignAndParentDesignAndWarnsWhenMissing(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        $this->runCli(['command' => 'design', 'id' => $epic, '--text' => 'Epic architecture.']);
        $this->runCli(['command' => 'plan', 'id' => $epic, '--text' => 'Epic plan.']);

        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task', '--parent' => $epic]);
        $task = $this->idFrom($output);
        $this->runCli(['command' => 'plan', 'id' => $task, '--text' => 'Task plan.']);
        [$exit, $refusal] = $this->runCli(['command' => 'set', 'id' => $task, 'assignments' => ['status=in-progress', 'phase=implement']]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('implementation marker requires a syntactically present recorded Design', $refusal);

        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('parent design:', $output);
        self::assertStringContainsString('Epic architecture.', $output);
        self::assertStringContainsString('no syntactically present Design', $output);

        $this->runCli(['command' => 'design', 'id' => $task, '--text' => 'Task design.']);
        [$exit] = $this->runCli(['command' => 'set', 'id' => $task, 'assignments' => ['status=in-progress', 'phase=implement']]);
        self::assertSame(0, $exit);
        [, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertStringContainsString('Task design.', $output);
        self::assertStringNotContainsString('no syntactically present Design', $output);
    }

    public function testExplorerBriefWarnsWhenPlanIsMissing(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Explore', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['status=in-progress', 'phase=explore']]);

        [, $output] = $this->runCli(['command' => 'brief', 'id' => $id, '--for' => 'explorer']);
        self::assertStringContainsString('no Plan recorded', $output);
    }

    public function testCloseWarnsButDoesNotRefuseWhenDesignIsMissing(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'No design', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $id]);
        $this->runCli(['command' => 'result', 'id' => $id, '--role' => 'verifier', '--status' => 'done', '--finding' => 'Checked.']);

        [$exit, $output] = $this->runCli(['command' => 'close', 'id' => $id, '--status' => 'done', '--direct' => true, '--reason' => 'test setup']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('without a design', $output);
    }

    public function testDesignCommandAndPlanDefault(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Design me', '--kind' => 'epic']);
        $id = $this->idFrom($output);

        $item = (new ItemStore($this->root))->load($id);
        self::assertSame('plan', $item->phase->value);
        self::assertStringContainsString('## Design', $item->body);

        [$exit] = $this->runCli([
            'command' => 'design',
            'id' => $id,
            '--text' => "1. Canonical numbers.\n2. Section outline.",
        ]);
        self::assertSame(0, $exit);

        [$exit, $output] = $this->runCli(['command' => 'show', 'id' => $id, '--section' => 'Design']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Canonical numbers.', $output);

        [$exit] = $this->runCli(['command' => 'set', 'id' => $id, 'assignments' => ['phase=design']]);
        self::assertSame(0, $exit);
    }

    public function testSetRejectsDuplicateListFieldsAndAcceptsSemicolonValues(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'epic']);
        $id = $this->idFrom($output);

        [$exit, $output] = $this->runCli([
            'command' => 'set',
            'id' => $id,
            'assignments' => ['scope_in=a', 'scope_in=b'],
        ]);
        self::assertSame(2, $exit);
        self::assertStringContainsString("Duplicate field 'scope_in'", $output);

        [$exit, $output] = $this->runCli([
            'command' => 'set',
            'id' => $id,
            'assignments' => ['scope_in=a;b', 'acceptance=c1;c2'],
        ]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('scope_in: 2 value(s)', $output);

        $item = (new ItemStore($this->root))->load($id);
        self::assertSame(['a', 'b'], $item->scopeIn);
        self::assertSame(['c1', 'c2'], $item->acceptance);
    }

    public function testBriefAndReviewPreservePolishCharacters(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--parent' => $epic]);
        $task = $this->idFrom($output);

        [$exit] = $this->runCli([
            'command' => 'plan',
            'id' => $task,
            '--text' => "**Pytanie:** Czy pociągi mają być opisane?\n\n**Stop:** sprawdzają to źródła.",
        ]);
        self::assertSame(0, $exit);

        [$exit, $output] = $this->runCli(['command' => 'brief', 'id' => $task, '--for' => 'worker']);
        self::assertSame(0, $exit);
        self::assertTrue(mb_check_encoding($output, 'UTF-8'));
        self::assertStringContainsString('pociągi', $output);
        self::assertStringContainsString('mają', $output);

        [$exit, $output] = $this->runCli(['command' => 'review', 'id' => $epic]);
        self::assertSame(0, $exit);
        self::assertTrue(mb_check_encoding($output, 'UTF-8'));
        self::assertStringContainsString('sprawdzają', $output);
    }

    public function testPlanWithTopLevelSubsectionsDoesNotDuplicate(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $path = $this->root.'/.workflow/items/'.$id.'/item.md';

        $this->runCli([
            'command' => 'plan',
            'id' => $id,
            '--text' => "**Cel:** pierwszy\n\n## 1. Etap\nstary",
        ]);
        $this->runCli([
            'command' => 'plan',
            'id' => $id,
            '--text' => "**Cel:** drugi\n\n## 1. Etap\nnowy",
        ]);

        $body = (string) file_get_contents($path);
        self::assertSame(1, substr_count($body, '## Plan'));
        self::assertSame(1, substr_count($body, '## 1. Etap'));
        self::assertStringContainsString('drugi', $body);
        self::assertStringNotContainsString('pierwszy', $body);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemFormats')]
    public function testReplacingASectionCollapsesAnExistingDuplicate(string $format): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $path = $this->root.'/.workflow/items/'.$id.'/item.md';

        $parsed = FrontMatter::parse((string) file_get_contents($path));
        $body = $parsed['body'];
        $body = str_replace("## Design", "## Plan\n\nstary plan\n\n## Design", $body);
        file_put_contents($path, $format === 'legacy' ? FrontMatter::render($parsed['data'], $body) : FrontMatter::renderV2($parsed['data'], $body));

        [$exit] = $this->runCli(['command' => 'plan', 'id' => $id, '--text' => 'nowy plan']);
        self::assertSame(0, $exit);

        $body = FrontMatter::parse((string) file_get_contents($path))['body'];
        self::assertSame(1, substr_count($body, '## Plan'));
        self::assertStringContainsString('nowy plan', $body);
        self::assertStringNotContainsString('stary plan', $body);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemFormats')]
    public function testValidateWarnsAboutDuplicateAndUnexpectedHeadings(string $format): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $path = $this->root.'/.workflow/items/'.$id.'/item.md';

        $parsed = FrontMatter::parse((string) file_get_contents($path));
        $body = $parsed['body'];
        $body = str_replace(
            "## Design",
            "## Plan\n\nduplicate\n\n## 1. Not a section\n\n## Design",
            $body,
        );
        file_put_contents($path, $format === 'legacy' ? FrontMatter::render($parsed['data'], $body) : FrontMatter::renderV2($parsed['data'], $body));

        [$exit, $output] = $this->runCli(['command' => 'validate']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('## Plan appears 2 times', $output);
        self::assertStringContainsString('unexpected top-level heading "## 1. Not a section"', $output);
    }

    public static function itemFormats(): iterable
    {
        yield 'legacy' => ['legacy'];
        yield 'v2' => ['v2'];
    }

    public function testInitAdvisesFillingTheProjectDocuments(): void
    {
        [$exit, $output] = $this->runCli(['command' => 'init', '--name' => 'test']);
        self::assertSame(0, $exit);
        self::assertStringContainsString(
            'Fill .workflow/PRD.md before framing the first epic; fill .workflow/Architecture.md at epic design.',
            $output,
        );
    }

    public function testBriefMarksParentDesignPresenceAndCarriesTheReceiptDecision(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task', '--parent' => $epic]);
        $task = $this->idFrom($output);

        [$exit, $json] = $this->runCli(['command' => 'brief', 'id' => $task, '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($packet['parent_design_present']);

        [, $text] = $this->runCli(['command' => 'brief', 'id' => $task]);
        self::assertStringContainsString(
            'warning: parent '.$epic.' has no recorded Design; the canonical scope map is missing',
            $text,
        );

        $this->runCli(['command' => 'design', 'id' => $epic, '--text' => 'Scope map.']);
        [$exit, $json] = $this->runCli(['command' => 'brief', 'id' => $task, '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($packet['parent_design_present']);
        [, $text] = $this->runCli(['command' => 'brief', 'id' => $task]);
        self::assertStringNotContainsString('no recorded Design', $text);
    }

    public function testBriefOmitsParentDesignFieldWithoutAParentAndAddsReceiptDecisionForNonVerifiers(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Solo', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'result', 'id' => $id, '--status' => 'needs-decision', '--finding' => 'Question.', '--decision' => "Pick a format\nsecond line"]);

        [$exit, $json] = $this->runCli(['command' => 'brief', 'id' => $id, '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('parent_design_present', $packet);
        self::assertSame('Pick a format second line', $packet['item']['last_result']['decision']);

        [, $text] = $this->runCli(['command' => 'brief', 'id' => $id]);
        self::assertStringContainsString('Pick a format', $text);

        [$exit, $json] = $this->runCli(['command' => 'brief', 'id' => $id, '--for' => 'verifier', '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('last_result', $packet['item']);
    }

    public function testBriefOmitsNoneDecisions(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Solo', '--kind' => 'task']);
        $id = $this->idFrom($output);
        $this->runCli(['command' => 'result', 'id' => $id, '--status' => 'done', '--finding' => 'Fine.', '--decision' => 'none']);

        [$exit, $json] = $this->runCli(['command' => 'brief', 'id' => $id, '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('decision', $packet['item']['last_result']);
    }

    public function testReadyReportsMissingParentDesignWarnings(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Task', '--kind' => 'task', '--parent' => $epic]);
        $task = $this->idFrom($output);
        $this->runCli(['command' => 'approve', 'id' => $task]);
        $this->runCli(['command' => 'design', 'id' => $task, '--text' => 'Task design.', '--approve' => true]);

        [$exit, $json] = $this->runCli(['command' => 'ready', '--json' => true]);
        self::assertSame(0, $exit);
        $rows = array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), null, 'id');
        self::assertSame(
            ['parent '.$epic.' has no recorded Design (canonical scope map)'],
            $rows[$task]['warnings'],
        );

        [, $text] = $this->runCli(['command' => 'ready']);
        self::assertStringContainsString('warning: '.$task.' parent '.$epic.' has no recorded Design (canonical scope map)', $text);

        $this->runCli(['command' => 'design', 'id' => $epic, '--text' => 'Scope map.']);
        [$exit, $json] = $this->runCli(['command' => 'ready', '--json' => true]);
        self::assertSame(0, $exit);
        $rows = array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), null, 'id');
        self::assertSame([], $rows[$task]['warnings']);
    }

    public function testReviewPacketIncludesDecisionsAndBoundedPrdExcerpt(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Epic', '--kind' => 'epic']);
        $epic = $this->idFrom($output);
        $this->runCli(['command' => 'decide', 'id' => $epic, 'decision' => 'Keep records as single Markdown files.']);

        [$exit, $json] = $this->runCli(['command' => 'review', 'id' => $epic, '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('template', $packet['prd']['state']);
        self::assertStringContainsString('Keep records as single Markdown files.', $packet['epic']['decisions']);

        file_put_contents($this->root.'/.workflow/PRD.md', "# PRD\n\n## Goals\n\n1. Exact goals.\n\n## Non-goals\n\n1. No migration.\n");
        [$exit, $json] = $this->runCli(['command' => 'review', 'id' => $epic, '--json' => true]);
        self::assertSame(0, $exit);
        $packet = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('filled', $packet['prd']['state']);
        self::assertSame('1. Exact goals.', $packet['prd']['goals']);
        self::assertSame('1. No migration.', $packet['prd']['non_goals']);

        [, $text] = $this->runCli(['command' => 'review', 'id' => $epic]);
        self::assertStringContainsString('PRD .workflow/PRD.md: filled', $text);
        self::assertStringContainsString('goals:'."\n".'  1. Exact goals.', $text);
        self::assertStringContainsString('non-goals:'."\n".'  1. No migration.', $text);
        self::assertStringContainsString('decisions:', $text);
        self::assertStringContainsString('· Keep records as single Markdown files.', $text);
    }

    public function testApproveStoresConfirmationAndPrintsTheAttestation(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'task']);
        $id = $this->idFrom($output);

        [$exit, $json] = $this->runCli([
            'command' => 'approve',
            'id' => $id,
            '--by' => 'adam',
            '--confirmation' => 'Yes, approve this exact scope',
            '--json' => true,
        ]);
        self::assertSame(0, $exit);
        self::assertSame('Yes, approve this exact scope', json_decode($json, true, flags: JSON_THROW_ON_ERROR)['confirmation']);

        $item = (new ItemStore($this->root))->load($id);
        self::assertSame('Yes, approve this exact scope', $item->approval->confirmation);
        self::assertStringContainsString('confirmation', (string) file_get_contents((new ItemStore($this->root))->itemPath($id)));

        // An open item with a recorded confirmation raises no advisory.
        $warnings = implode("\n", json_decode(
            $this->runCli(['command' => 'validate', '--json' => true])[1],
            true,
            flags: JSON_THROW_ON_ERROR,
        )['warnings']);
        self::assertStringNotContainsString('no recorded confirmation quote', $warnings);

        [$exit, $text] = $this->runCli(['command' => 'approve', 'id' => $id, '--by' => 'adam', '--confirmation' => 'Reconfirmed']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Recorded approval by adam at ', $text);
        self::assertStringContainsString('— this certifies an explicit user confirmation of hash ', $text);
        self::assertStringContainsString('if confirmation was implicit, record it via workflow log '.$id, $text);
    }

    public function testBareApproveDefaultsToUnspecifiedInsteadOfFabricatingAUser(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'task']);
        $id = $this->idFrom($output);

        [$exit, $text] = $this->runCli(['command' => 'approve', 'id' => $id]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Approved '.$id.' by unspecified', $text);

        $item = (new ItemStore($this->root))->load($id);
        self::assertSame('unspecified', $item->approval->by);

        $warnings = implode("\n", json_decode(
            $this->runCli(['command' => 'validate', '--json' => true])[1],
            true,
            flags: JSON_THROW_ON_ERROR,
        )['warnings']);
        self::assertStringContainsString('approval has no recorded confirmation quote', $warnings);
    }

    public function testResultAndDecidePrintTheirAdvisoryAffordances(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'task']);
        $id = $this->idFrom($output);

        [$exit, $text] = $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--status' => 'needs-decision',
            '--finding' => 'Question.',
            '--decision' => 'Pick a format.',
        ]);
        self::assertSame(0, $exit);
        self::assertStringContainsString(
            'Decision noted on receipt — if the user resolved this, also run: workflow decide '.$id,
            $text,
        );

        [$exit, $text] = $this->runCli(['command' => 'decide', 'id' => $id, 'decision' => 'Use the fixed format.']);
        self::assertSame(0, $exit);
        self::assertStringContainsString(
            'Decision recorded. If this changes project-level facts, reconcile .workflow/PRD.md or .workflow/Architecture.md now.',
            $text,
        );
    }

    public function testOrdinaryCloseAllowsTasksAndSubtasksInOpenStates(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        $store = new ItemStore($this->root);
        $store->create(\Workflow\Domain\Item::fromArray([
            'id' => 'T-900', 'kind' => 'task', 'parent' => null, 'standalone_reason' => 'fixture', 'title' => 'parent',
        ], ''));
        foreach (['task', 'subtask'] as $kind) {
            foreach (['draft', 'todo', 'in-progress', 'review'] as $index => $status) {
                $id = ($kind === 'task' ? 'T-' : 'S-').(100 + $index);
                $store->create(\Workflow\Domain\Item::fromArray([
                    'id' => $id, 'kind' => $kind, 'parent' => $kind === 'task' ? null : 'T-900',
                    'standalone_reason' => $kind === 'task' ? 'fixture' : null,
                    'title' => 'fixture', 'status' => $status,
                ], ''));
                [$exit, $json] = $this->runCli(['command' => 'close', 'id' => $id, '--json' => true]);
                self::assertSame(0, $exit, $json);
                self::assertFalse(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['verified']);
                $body = $store->load($id)->body;
                self::assertStringNotContainsString('Accepted:', $body);
                self::assertStringNotContainsString('Verification exception:', $body);
            }
        }
        $store->create(\Workflow\Domain\Item::fromArray([
            'id' => 'T-901', 'kind' => 'task', 'parent' => null, 'standalone_reason' => 'fixture', 'title' => 'flags',
        ], ''));
        [$exit, $text] = $this->runCli(['command' => 'close', 'id' => 'T-901', '--force' => true, '--direct' => true, '--confirmation' => 'user: accepted']);
        self::assertSame(0, $exit, $text);
        $body = $store->load('T-901')->body;
        self::assertStringContainsString('Accepted: user: accepted', $body);
        self::assertStringContainsString('Direct close explicitly requested', $body);
        self::assertStringContainsString('Verification exception: explicit --force', $body);
    }

    public function testCloseGateExemptsCancellation(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Dropped', '--kind' => 'task', '--standalone-reason' => 'Gate test']);
        $id = $this->idFrom($output);
        [$exit, $text] = $this->runCli(['command' => 'close', 'id' => $id, '--status' => 'cancelled', '--reason' => 'Not needed']);
        self::assertSame(0, $exit, $text);
    }

    public function testVerifierDoneReceiptHintsTheReviewVsCloseDecision(): void
    {
        $this->runCli(['command' => 'init', '--name' => 'test']);
        [, $output] = $this->runCli(['command' => 'new', 'title' => 'Item', '--kind' => 'task']);
        $id = $this->idFrom($output);

        [$exit, $text] = $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--role' => 'verifier',
            '--status' => 'done',
            '--finding' => 'Independently checked.',
        ]);
        self::assertSame(0, $exit, $text);
        self::assertStringContainsString('workflow close '.$id, $text);
        self::assertStringContainsString('applicable review, acceptance, run and external gates', $text);
        self::assertStringNotContainsString('workflow set '.$id.' status=review', $text);

        [$exit, $json] = $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--role' => 'verifier',
            '--status' => 'done',
            '--finding' => 'Independently checked again.',
            '--json' => true,
        ]);
        self::assertSame(0, $exit, $json);
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['id', 'role', 'status', 'at'], array_keys($decoded));
        self::assertSame($id, $decoded['id']);
        self::assertSame('verifier', $decoded['role']);
        self::assertSame('done', $decoded['status']);
        self::assertStringNotContainsString('status=review', $json);

        [$exit, $text] = $this->runCli([
            'command' => 'result',
            'id' => $id,
            '--status' => 'done',
            '--finding' => 'Implemented.',
        ]);
        self::assertSame(0, $exit, $text);
        self::assertStringNotContainsString('status=review', $text);
    }
}
