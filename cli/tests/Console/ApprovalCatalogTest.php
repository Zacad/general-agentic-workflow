<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Workflow\Console\Application;
use Workflow\Domain\Item;
use Workflow\Read\ProjectView;
use Workflow\Tests\WorkflowTestCase;

final class ApprovalCatalogTest extends WorkflowTestCase
{
    /** @return array{int, string} */
    private function call(array $arguments): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $exit = $application->run(new ArrayInput(['--project' => $this->root] + $arguments), $output);

        return [$exit, $output->fetch()];
    }

    public function testCatalogAndOrdinaryMetadataReads(): void
    {
        $root = file_get_contents(dirname(__DIR__, 3).'/AGENTS.md');
        self::assertIsString($root);
        foreach ([
            'Destructive operations affecting existing data or work',
            'Spending money or using paid services',
            'Creating a local Git commit',
            'Publishing, pushing, deploying or otherwise changing an external system',
            'Ordinary public research and downloads',
            'without turning proposed',
            'record an adequate Design before implementation',
            'an anonymous, non-chargeable metadata read within a research task',
            'does not need a new approval',
            'response target or a ten-minute working estimate',
        ] as $clause) {
            self::assertStringContainsString($clause, $root);
        }
        self::assertStringNotContainsString('Respect the actual user request, exclusions, permissions, dependencies', $root);
    }

    public function testEachCatalogActionIsAnIndependentRequirement(): void
    {
        $root = file_get_contents(dirname(__DIR__, 3).'/AGENTS.md');
        self::assertIsString($root);
        $root = preg_replace('/\s+/', ' ', $root);
        $catalog = explode('Ordinary public research', explode('## Approval catalog ', $root, 2)[1] ?? '', 2)[0];
        foreach ([
            'Destructive operations affecting existing data or work',
            'Spending money or using paid services',
            'Creating a local Git commit',
            'Publishing, pushing, deploying or otherwise changing an external system',
        ] as $action) {
            self::assertStringContainsString($action, $catalog);
            self::assertStringNotContainsString($action, str_replace($action, '[omitted]', $catalog));
        }
        self::assertStringNotContainsString('public research', $catalog);
        self::assertStringNotContainsString('ordinary edits', $catalog);
    }

    public function testImplementationRequiresDesignWithoutApproval(): void
    {
        self::assertSame(0, $this->call(['command' => 'init'])[0]);
        self::assertSame(0, $this->call([
            'command' => 'new', 'title' => 'Metadata inquiry',
            '--standalone-reason' => 'Independent investigation',
        ])[0]);
        [$exit] = $this->call(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=in-progress', 'phase=implement']]);
        self::assertNotSame(0, $exit);
        self::assertSame(0, $this->call(['command' => 'design', 'id' => 'T-001', '--text' => 'Inspect public metadata and record the result.'])[0]);
        self::assertSame(0, $this->call(['command' => 'set', 'id' => 'T-001', 'assignments' => ['status=in-progress', 'phase=implement']])[0]);
    }

    public function testEpicReadinessDoesNotRequireScopeApproval(): void
    {
        self::assertSame(0, $this->call(['command' => 'init'])[0]);
        self::assertSame(0, $this->call(['command' => 'new', 'title' => 'Research', '--kind' => 'epic'])[0]);
        self::assertSame(0, $this->call(['command' => 'set', 'id' => 'E-001', 'assignments' => ['status=todo']])[0]);
        [$exit, $text] = $this->call(['command' => 'ready', '--json' => true]);
        self::assertSame(0, $exit, $text);
        $rows = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('E-001', $rows[0]['id']);
        self::assertSame(0, $this->call(['command' => 'set', 'id' => 'E-001', 'assignments' => ['status=in-progress']])[0]);
        [$exit, $text] = $this->call(['command' => 'validate', '--json' => true]);
        self::assertSame(0, $exit, $text);
        $validation = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([], $validation['errors']);
        self::assertStringNotContainsString('without approval', $text);
        self::assertStringNotContainsString('not approved yet', $text);
    }

    public function testLegacyDesignApprovalInspectorRemainsCallable(): void
    {
        $item = Item::fromArray([
            'id' => 'T-001', 'kind' => 'task', 'title' => 'Legacy',
            'status' => 'todo', 'standalone_reason' => 'Fixture',
        ], "## Design\n\nA solution.\n");
        $view = new ProjectView(new \Workflow\Store\ItemStore($this->root));
        self::assertSame('design not approved', $view->designGateReason($item));
        self::assertNull($view->blockReason($item, ['T-001' => $item]));
    }
}
