<?php

declare(strict_types=1);

namespace Workflow\Tests\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use Workflow\Tests\WorkflowTestCase;

final class InstallScaffoldTest extends WorkflowTestCase
{
    private string $kit;
    private string $runner;

    protected function setUp(): void
    {
        $this->root = '/tmp/opencode/scaffold-test-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
        $this->kit = $this->root.'/kit';
        foreach ([
            'AGENTS.md' => "<!-- BEGIN KIT WORKFLOW RULES (managed) -->\nkit rules\n<!-- END KIT WORKFLOW RULES -->\n",
            'README.md' => 'kit readme',
            'LICENSE' => 'kit license',
            '.agents/skills/example/SKILL.md' => 'kit skill',
            'docs/install.md' => 'kit instructions',
            'docs/.gitignore' => 'kit ignore',
            'docs/opencode.example.json' => '{"$schema":"https://opencode.ai/config.json","default_agent":"workflow-orchestrator","agents":{'
                .'"workflow-orchestrator":{"description":"Coordinates the workflow.","mode":"primary","system":"{file:./.agents/roles/orchestrator.md}"},'
                .'"workflow-explorer":{"description":"Answers one bounded question.","mode":"subagent"},'
                .'"workflow-worker":{"description":"Delivers one approved outcome.","mode":"subagent"},'
                .'"workflow-verifier":{"description":"Independently checks frozen artifacts.","mode":"subagent"}}}',
            'cli/bin/workflow' => '#!/usr/bin/env php',
            'cli/templates/PRD.md' => '# {{PROJECT}} PRD {{DATE}}',
            'cli/templates/Architecture.md' => '# {{PROJECT}} architecture',
            '.workflow/PRD.md' => 'SOURCE HISTORY MUST NOT COPY',
            '.workflow/items/E-999/outputs/private.md' => 'SOURCE OUTPUT MUST NOT COPY',
            'cli/vendor/private.php' => 'do not copy dependencies',
            'cli/tools/private.php' => 'do not copy tools',
        ] as $path => $contents) {
            $this->put($this->kit.'/'.$path, $contents);
        }

        // Load only the command under a synthetic kit root in a fresh process.
        // A containment regression can then copy at most this tiny fixture,
        // never recursively copy the actual repository.
        $this->put(
            $this->kit.'/cli/src/Console/Command/InstallCommand.php',
            (string) file_get_contents(dirname(__DIR__, 2).'/src/Console/Command/InstallCommand.php'),
        );
        $this->runner = $this->root.'/run.php';
        $this->put($this->runner, '<?php
require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';
require '.var_export($this->kit.'/cli/src/Console/Command/InstallCommand.php', true).';
$application = new Symfony\Component\Console\Application();
$application->setAutoExit(false);
$application->addCommand(new Workflow\Console\Command\InstallCommand());
$input = ["command" => "install", "target" => $argv[1], "--name" => "Fixture"];
if (($argv[2] ?? "") === "force") { $input["--force"] = true; }
exit($application->run(new Symfony\Component\Console\Input\ArrayInput($input)));
');
    }

    protected function tearDown(): void
    {
        if (getenv('WORKFLOW_PRESERVE_TEST_FIXTURES') === '1') {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || !$file->isDir()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    /** @return array{int, string} */
    private function install(string $target, bool $force = false, ?string $pathDir = null): array
    {
        $process = proc_open(
            [PHP_BINARY, $this->runner, $target, $force ? 'force' : 'default'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            ['PATH' => $pathDir ?? ''],
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output.$error];
    }

    private function shim(string $directory, string $payload): void
    {
        $this->put($directory.'/opencode', '#!/bin/sh
echo \''.$payload.'\'
');
        chmod($directory.'/opencode', 0755);
    }

    public function testFreshScaffoldExcludesHistoryAndDependenciesAndGivesManualGuidance(): void
    {
        $target = $this->root.'/host/missing/project';
        [$exit, $output] = $this->install($target);
        self::assertSame(0, $exit, $output);
        self::assertSame($this->managedDoc('kit rules'), file_get_contents($target.'/AGENTS.md'));
        self::assertSame('kit readme', file_get_contents($target.'/README.md'));
        self::assertSame('kit license', file_get_contents($target.'/LICENSE'));
        self::assertSame('kit skill', file_get_contents($target.'/.agents/skills/example/SKILL.md'));
        self::assertStringContainsString('Scaffold copied into', $output);
        self::assertStringNotContainsString('opencode debug agents', $output);
        self::assertStringContainsString('# Fixture PRD', file_get_contents($target.'/.workflow/PRD.md'));
        self::assertFileExists($target.'/.workflow/board.html');
        self::assertFileDoesNotExist($target.'/.workflow/items/E-999');
        self::assertFileDoesNotExist($target.'/cli/vendor');
        self::assertFileDoesNotExist($target.'/cli/tools');
        self::assertSame(0755, fileperms($target.'/cli/bin/workflow') & 0777);
        self::assertStringContainsString('created opencode.json', $output);
        $config = json_decode((string) file_get_contents($target.'/opencode.json'), true);
        self::assertSame(
            ['workflow-orchestrator', 'workflow-explorer', 'workflow-worker', 'workflow-verifier'],
            array_keys($config['agents']),
        );
        self::assertSame('workflow-orchestrator', $config['default_agent']);
        self::assertStringContainsString('opencode CLI not found on PATH', $output);
        self::assertStringContainsString('no manual merge is needed for this contract', $output);
        self::assertStringContainsString('composer install --no-dev', $output);
    }

    public function testExistingConfigWithAllAgentsIsConfirmedAndUntouched(): void
    {
        $target = $this->root.'/host/agents-present';
        mkdir($target, 0777, true);
        $config = '{"default_agent":"workflow-orchestrator","agents":{'
            .'"workflow-orchestrator":{"mode":"primary"},"workflow-explorer":{"mode":"subagent"},'
            .'"workflow-worker":{"mode":"subagent"},"workflow-verifier":{"mode":"subagent"},"host-agent":{"mode":"subagent"}}}';
        $this->put($target.'/opencode.json', $config);

        [$exit, $output] = $this->install($target);
        self::assertSame(0, $exit, $output);
        self::assertSame($config, file_get_contents($target.'/opencode.json'));
        self::assertStringContainsString('already defines all four workflow agents; nothing changed', $output);
    }

    public function testExistingConfigMissingAgentsWarnsWithMergeGuidance(): void
    {
        $target = $this->root.'/host/agents-partial';
        mkdir($target, 0777, true);
        $config = '{"agents":{"workflow-orchestrator":{"mode":"primary"},"host-agent":{}}}';
        $this->put($target.'/opencode.json', $config);

        [$exit, $output] = $this->install($target);
        self::assertSame(0, $exit, $output);
        self::assertSame($config, file_get_contents($target.'/opencode.json'));
        self::assertStringContainsString('missing workflow agents: workflow-explorer, workflow-worker, workflow-verifier', $output);
        self::assertStringContainsString('merge them manually', $output);
    }

    public function testUnparseableExistingConfigWarnsAndStaysUntouched(): void
    {
        $target = $this->root.'/host/broken-config';
        mkdir($target, 0777, true);
        $this->put($target.'/opencode.json', '{"agents": trunc');

        [$exit, $output] = $this->install($target);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('not readable JSON', $output);
        self::assertSame('{"agents": trunc', file_get_contents($target.'/opencode.json'));
    }

    public function testCatalogVerificationReportsRegisteredWorkflowAgents(): void
    {
        $shimDir = $this->root.'/shim';
        mkdir($shimDir, 0777, true);
        $this->shim($shimDir, '{"location":{"directory":"any"},"data":[{"id":"workflow-orchestrator","mode":"primary"},{"id":"workflow-explorer","mode":"subagent"},{"id":"workflow-worker","mode":"subagent"},{"id":"workflow-verifier","mode":"subagent"},{"id":"build","mode":"primary"}]}');
        $target = $this->root.'/host/catalog-ok';
        mkdir($target, 0777, true);
        $this->put($target.'/opencode.json', '{"agents":{"workflow-orchestrator":{},"workflow-explorer":{},"workflow-worker":{},"workflow-verifier":{}}}');

        [$exit, $output] = $this->install($target, false, $shimDir);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('catalog: all four workflow agents are registered', $output);
        self::assertStringContainsString('catalog proof only', $output);
    }

    public function testCatalogVerificationWarnsWhenAgentsAreMissing(): void
    {
        $shimDir = $this->root.'/shim-missing';
        mkdir($shimDir, 0777, true);
        $this->shim($shimDir, '{"data":[{"id":"build","mode":"primary"},{"id":"general","mode":"subagent"}]}');
        $target = $this->root.'/host/catalog-missing';
        mkdir($target, 0777, true);
        $this->put($target.'/opencode.json', '{"agents":{"host-agent":{}}}');

        [$exit, $output] = $this->install($target, false, $shimDir);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('catalog reports missing workflow agents: workflow-orchestrator', $output);
        self::assertStringContainsString('reload OpenCode in the target', $output);
    }

    public static function forceModes(): array
    {
        return ['default' => [false], 'force' => [true]];
    }

    #[DataProvider('forceModes')]
    public function testHostAuthorityAndHistoryArePreservedWhileOrdinaryFilesFollowForce(bool $force): void
    {
        $target = $this->root.'/host';
        $preserved = [
            'AGENTS.md', 'README.md', 'LICENSE', '.gitignore', 'opencode.json',
            '.claude/settings.json', 'docs/.gitignore',
            '.workflow/PRD.md', '.workflow/Architecture.md', '.workflow/.gitignore',
            '.workflow/items/E-123/item.md', '.workflow/items/E-123/outputs/host.md',
            'docs/target-only.md',
        ];
        foreach ($preserved as $path) {
            $contents = $path === '.workflow/items/E-123/item.md'
                ? "---\nid: E-123\nkind: epic\ntitle: Host history\nstatus: done\nphase: verify\n---\n\nHost body\n"
                : "host bytes: $path\n\0";
            $this->put($target.'/'.$path, $contents);
            $before[$path] = $contents;
        }
        $this->put($target.'/docs/install.md', 'old instructions');
        $this->put($target.'/.agents/skills/example/SKILL.md', 'old skill');
        $this->put($target.'/.workflow/board.html', 'old derived board');

        [$exit, $output] = $this->install($target, $force);
        self::assertSame(0, $exit, $output);
        foreach ($before as $path => $contents) {
            self::assertSame($contents, file_get_contents($target.'/'.$path), $path);
        }
        self::assertSame($force ? 'kit instructions' : 'old instructions', file_get_contents($target.'/docs/install.md'));
        self::assertSame($force ? 'kit skill' : 'old skill', file_get_contents($target.'/.agents/skills/example/SKILL.md'));
        self::assertNotSame('old derived board', file_get_contents($target.'/.workflow/board.html'));
        self::assertFileDoesNotExist($target.'/.workflow/items/E-999');
    }

    private function managedDoc(string $rules, string $preamble = '', string $postamble = ''): string
    {
        $begin = $preamble === '' ? '' : $preamble."\n\n";
        $end = $postamble === '' ? '' : "\n\n".$postamble."\n";

        return $begin."<!-- BEGIN KIT WORKFLOW RULES (managed) -->\n".$rules."\n<!-- END KIT WORKFLOW RULES -->\n".$end;
    }

    public function testInstallForceRefreshesKitManagedAgentsSectionAndPreservesHostText(): void
    {
        $target = $this->root.'/host-marked';
        mkdir($target, 0777, true);
        // Kit ships a newer managed rule block.
        $this->put($this->kit.'/AGENTS.md', $this->managedDoc('rules v2'));
        // Host installed an older copy and added text on both sides of the block.
        $this->put($target.'/AGENTS.md', $this->managedDoc('rules v1', '# My Project', "## Host notes\nkeep me"));

        [$exit, $output] = $this->install($target, true);
        self::assertSame(0, $exit, $output);
        $agents = (string) file_get_contents($target.'/AGENTS.md');
        self::assertStringContainsString('rules v2', $agents, 'managed block must refresh');
        self::assertStringNotContainsString('rules v1', $agents, 'stale managed block must be replaced');
        self::assertStringContainsString('# My Project', $agents, 'host preamble must survive');
        self::assertStringContainsString('keep me', $agents, 'host postamble must survive');
        self::assertSame($this->managedDoc('rules v2', '# My Project', "## Host notes\nkeep me"), $agents);
        self::assertStringContainsString('Refreshed the marker-delimited AGENTS.md section', $output);
    }

    public function testInstallWithoutForceKeepsMarkedAgentsSectionForManualMerge(): void
    {
        $target = $this->root.'/host-marked-noforce';
        mkdir($target, 0777, true);
        $this->put($this->kit.'/AGENTS.md', $this->managedDoc('rules v2'));
        $before = $this->managedDoc('rules v1', '# My Project', '## Host notes');
        $this->put($target.'/AGENTS.md', $before);

        [$exit, $output] = $this->install($target, false);
        self::assertSame(0, $exit, $output);
        self::assertSame($before, (string) file_get_contents($target.'/AGENTS.md'), 'default install must not touch AGENTS.md');
        self::assertStringContainsString('managed section differs and was preserved', $output);
        self::assertStringNotContainsString('Refreshed the marker-delimited', $output);
    }

    public function testInstallForcePreservesUnmarkedHostAgentsByteForByte(): void
    {
        $target = $this->root.'/host-unmarked';
        mkdir($target, 0777, true);
        $this->put($this->kit.'/AGENTS.md', $this->managedDoc('rules v2'));
        $hostOnly = "# Fully host-authored\n\nno markers here\n";
        $this->put($target.'/AGENTS.md', $hostOnly);

        [$exit, $output] = $this->install($target, true);
        self::assertSame(0, $exit, $output);
        self::assertSame($hostOnly, (string) file_get_contents($target.'/AGENTS.md'), 'marker-free host file is never rewritten');
        self::assertStringContainsString('reviewed manual merge', $output);
    }

    public static function ambiguousMarkers(): array
    {
        $begin = '<!-- BEGIN KIT WORKFLOW RULES (managed) -->';
        $end = '<!-- END KIT WORKFLOW RULES -->';
        return [
            'missing begin' => ["old\n$end"],
            'missing end' => ["$begin\nold"],
            'reversed' => ["$end\n$begin"],
            'duplicate' => ["$begin\nold\n$end\n$begin\nold\n$end"],
            'nested' => ["$begin\n$begin\nold\n$end\n$end"],
            'partial extra' => ["$begin\nold\n$end\n<!-- BEGIN KIT WORKFLOW RULES"],
            'short partial extra' => ["$begin\nold\n$end\n<!-- BEGIN KIT WORKFLOW"],
            'truncated nested begin KI' => ["$begin\nold managed\n<!-- BEGIN KI\nHOST PRIVATE\n$end"],
            'truncated nested end KI' => ["$begin\nold managed\n<!-- END KI\nHOST PRIVATE\n$end"],
            'truncated nested begin K' => ["$begin\nold managed\n<!-- BEGIN K\nHOST PRIVATE\n$end"],
            'truncated before pair' => ["<!-- BEGIN KI\nHOST PRIVATE\n$begin\nold\n$end"],
            'truncated after pair' => ["$begin\nold\n$end\n<!-- END KI\nHOST PRIVATE"],
            'truncated after ordinary comment on same line' => ["$begin\n<!-- ordinary --> <!-- BEGIN KI\nHOST PRIVATE\n$end"],
            'nested hyphen' => ["$begin\nold\n<!-- BEGIN KIT-WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested joined' => ["$begin\nold\n<!-- BEGIN KITWORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested separators' => ["$begin\nold\n<!-- BEGIN KIT_WORKFLOW-RULES -->\nHOST PRIVATE\n$end"],
            'nested truncated workflow' => ["$begin\nold\n<!-- BEGIN KIT-WORKF -->\nHOST PRIVATE\n$end"],
            'nested workflow substitution' => ["$begin\nold\n<!-- BEGIN KIT W0RKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested kit substitution' => ["$begin\nold\n<!-- BEGIN K1T WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested deleted character' => ["$begin\nold\n<!-- BEGIN KIT WRKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested inserted character' => ["$begin\nold\n<!-- BEGIN KIT WOORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested transposition' => ["$begin\nold\n<!-- BEGIN KIT WROKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested end lookalike with annotation' => ["$begin\nold\n<!-- END KIT W0RKFLOW RULES (local) -->\nHOST PRIVATE\n$end"],
            'direction insertion' => ["$begin\nold\n<!-- BEGINN KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'direction substitution' => ["$begin\nold\n<!-- BEG1N KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'direction transposition with payload typo' => ["$begin\nold\n<!-- BGEIN KIT W0RKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'missing direction' => ["$begin\nold\n<!-- KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'unknown direction' => ["$begin\nold\n<!-- OPEN KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'combined extra direction' => ["$begin\nold\n<!-- BEGINN KIT WORKFLOW -->\nHOST PRIVATE\n$end"],
            'combined direction substitution' => ["$begin\nold\n<!-- BEG1N KIT WORKFLOW -->\nHOST PRIVATE\n$end"],
            'case and separators' => ["$begin\nold\n<!-- beginn kIt-_workFlow notes -->\nHOST PRIVATE\n$end"],
            'end extra direction' => ["$begin\nold\n<!-- ENDD KIT-WORKFLOW -->\nHOST PRIVATE\n$end"],
            'end substitution and unclosed' => ["$begin\nold\n<!-- E1D KIT WORKFLOW\nHOST PRIVATE\n$end"],
            'candidate before pair' => ["<!-- BEG1N KIT WORKFLOW -->\n$begin\nold\n$end"],
            'candidate after pair' => ["$begin\nold\n$end\n<!-- BEGINN KIT WORKFLOW -->"],
            'candidate after ordinary on same line' => ["$begin\nold\n<!-- ordinary --> <!-- BEGINN KIT WORKFLOW -->\nHOST PRIVATE\n$end"],
            'marker-like ordinary comment' => ["$begin\nold\n<!-- BEGIN KIT WORKFLOW NOTES -->\nHOST PRIVATE\n$end"],
            'nested malformed opener' => ["$begin\nold\n<!- BEGIN KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested extra opener hyphen' => ["$begin\nold\n<!--- BEGIN KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested extra opener hyphens' => ["$begin\nold\n<!----- END KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested truncated direction' => ["$begin\nold\n<!-- BEGI KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested truncated begin BE' => ["$begin\nold\n<!-- BE KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested truncated begin B' => ["$begin\nold\n<!-- B KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'nested truncated end E' => ["$begin\nold\n<!-- E KIT WORKFLOW RULES -->\nHOST PRIVATE\n$end"],
            'begin lookalike' => ["<!-- BEGIN KIT WORKFLOW RULES EXTRA -->\nold\n$end"],
            'end lookalike' => ["$begin\nold\n<!-- END KIT WORKFLOW RULES EXTRA -->"],
        ];
    }

    public function testUnrelatedCommentsDoNotBlockValidForceRefresh(): void
    {
        $target = $this->root.'/host-unrelated-comments';
        $before = $this->managedDoc("old\n<!-- BEGIN KITTEN -->\n<!-- ordinary -->", "<!-- BEGIN KEEP -->\nhost prefix", "<!-- END KITCHEN -->\nhost suffix");
        $this->put($target.'/AGENTS.md', $before);
        [$exit, $output] = $this->install($target, true);
        self::assertSame(0, $exit, $output);
        self::assertSame($this->managedDoc('kit rules', "<!-- BEGIN KEEP -->\nhost prefix", "<!-- END KITCHEN -->\nhost suffix"), file_get_contents($target.'/AGENTS.md'));
        self::assertStringContainsString('Refreshed the marker-delimited', $output);
        self::assertStringNotContainsString('reviewed manual merge', $output);
        self::assertStringContainsString('Review host customizations and the AGENTS.md replacement region before force', $output);
    }

    public static function validManagedBlocks(): array
    {
        return [
            'unannotated' => ["<!-- BEGIN KIT WORKFLOW RULES -->\nold\n<!-- END KIT WORKFLOW RULES -->"],
            'annotated' => ["<!-- BEGIN KIT WORKFLOW RULES (local annotation) -->\nold\n<!-- END KIT WORKFLOW RULES -->"],
            'crlf and whitespace' => ["<!-- BEGIN KIT WORKFLOW RULES --> \t\r\nold\r\n<!-- END KIT WORKFLOW RULES --> \t"],
            'ordinary nested comments' => ["<!-- BEGIN KIT WORKFLOW RULES -->\n<!-- BEGIN KITTEN -->\n<!-- regular note -->\nold\n<!-- END KIT WORKFLOW RULES -->"],
        ];
    }

    #[DataProvider('validManagedBlocks')]
    public function testValidBlocksRefreshAndPreserveHostSurroundings(string $block): void
    {
        $target = $this->root.'/valid-variation';
        $before = "host prefix\0\n".$block."\nhost suffix\0\n";
        $this->put($target.'/AGENTS.md', $before);
        [$exit, $output] = $this->install($target, true);
        self::assertSame(0, $exit, $output);
        // Trailing whitespace following the END marker belongs to the host suffix.
        $trailing = str_ends_with($block, " \t") ? " \t" : '';
        $expected = "host prefix\0\n".rtrim($this->managedDoc('kit rules'), "\n").$trailing."\nhost suffix\0\n";
        self::assertSame($expected, file_get_contents($target.'/AGENTS.md'));
        self::assertStringContainsString('Refreshed the marker-delimited', $output);
        self::assertStringNotContainsString('reviewed manual merge', $output);
    }

    public function testVerifierTruncatedNestedMarkerRemainsByteForByte(): void
    {
        $target = $this->root.'/verifier-partial';
        $before = "HOST PREFIX\n<!-- BEGIN KIT WORKFLOW RULES (managed) -->\nold managed\n<!-- BEGIN KI\nHOST PRIVATE\n<!-- END KIT WORKFLOW RULES -->\nHOST SUFFIX\n";
        $this->put($target.'/AGENTS.md', $before);
        [$exit, $output] = $this->install($target, true);
        self::assertSame(0, $exit, $output);
        self::assertSame($before, file_get_contents($target.'/AGENTS.md'));
        self::assertStringContainsString('reviewed manual merge', $output);
        self::assertStringNotContainsString('Refreshed the marker-delimited', $output);
    }

    #[DataProvider('ambiguousMarkers')]
    public function testAmbiguousTargetIsNeverChanged(string $markers): void
    {
        foreach ([true, false] as $force) {
            $target = $this->root.'/host-'.($force ? 'force' : 'add');
            $before = "host prefix\n".$markers."\nhost suffix\n";
            $this->put($target.'/AGENTS.md', $before);
            [$exit, $output] = $this->install($target, $force);
            self::assertSame(0, $exit, $output);
            self::assertSame($before, file_get_contents($target.'/AGENTS.md'));
            self::assertStringContainsString('reviewed manual merge', $output);
            self::assertStringNotContainsString('Refreshed the marker-delimited', $output);
        }
    }

    public static function boundedMarkerLimits(): array
    {
        return [
            'two direction edits' => ['BEG1NN KIT WORKFLOW'],
            'short payload with direction typo' => ['BEGINN KIT WORKFLO'],
        ];
    }

    #[DataProvider('boundedMarkerLimits')]
    public function testOutOfFamilyMarkerMayBeReplacedByForce(string $comment): void
    {
        $target = $this->root.'/bounded-limit';
        $before = $this->managedDoc("old\n<!-- ".$comment." -->\nHOST PRIVATE", "prefix\0", "suffix\0");
        $this->put($target.'/AGENTS.md', $before);
        [$exit, $output] = $this->install($target, true);
        self::assertSame(0, $exit, $output);
        self::assertSame($this->managedDoc('kit rules', "prefix\0", "suffix\0"), file_get_contents($target.'/AGENTS.md'));
        self::assertStringContainsString('Refreshed the marker-delimited', $output);
        self::assertStringContainsString('marker checks can miss malformed markers', $output);
    }

    #[DataProvider('ambiguousMarkers')]
    public function testAmbiguousSourceIsHeldWithoutCopy(string $markers): void
    {
        $this->put($this->kit.'/AGENTS.md', $markers);
        $target = $this->root.'/host';
        [$exit, $output] = $this->install($target);
        self::assertSame(1, $exit, $output);
        self::assertFileDoesNotExist($target.'/AGENTS.md');
        self::assertStringContainsString('installation is incomplete', $output);
    }

    #[DataProvider('forceModes')]
    public function testCurrentBlockNeedsNoManualMergeAndPreservesHostBytes(bool $force): void
    {
        $target = $this->root.'/current';
        $before = $this->managedDoc('kit rules', "host prefix\0", "host suffix\0");
        $this->put($target.'/AGENTS.md', $before);
        [$exit, $output] = $this->install($target, $force);
        self::assertSame(0, $exit, $output);
        self::assertSame($before, file_get_contents($target.'/AGENTS.md'));
        self::assertStringContainsString('already current; no manual merge', $output);
    }

    #[DataProvider('forceModes')]
    public function testLinkedConfigIsHeldWithoutReading(bool $force): void
    {
        $target = $this->root.'/config-link';
        $this->put($this->root.'/external/config', '{"secret":"NEVER_PRINT_THIS"}');
        mkdir($target);
        symlink($this->root.'/external/config', $target.'/opencode.json');
        [$exit, $output] = $this->install($target, $force);
        self::assertSame(0, $exit, $output);
        self::assertTrue(is_link($target.'/opencode.json'));
        self::assertSame('{"secret":"NEVER_PRINT_THIS"}', file_get_contents($this->root.'/external/config'));
        self::assertStringContainsString('held without reading', $output);
        self::assertStringNotContainsString('NEVER_PRINT_THIS', $output);
    }

    public function testExistingConfigDirectoryIsHeld(): void
    {
        $target = $this->root.'/config-directory';
        mkdir($target.'/opencode.json', 0777, true);
        [$exit, $output] = $this->install($target);
        self::assertSame(0, $exit, $output);
        self::assertDirectoryExists($target.'/opencode.json');
        self::assertStringContainsString('link or wrong type; held', $output);
    }

    public function testInitializerFailureCanBeReconciledAndRetried(): void
    {
        $target = $this->root.'/partial';
        mkdir($target);
        symlink($this->root.'/missing', $target.'/.workflow');
        [$exit, $output] = $this->install($target);
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('Earlier writes may remain', $output);
        self::assertFileExists($target.'/AGENTS.md');
        self::assertTrue(is_link($target.'/.workflow'));
        unlink($target.'/.workflow'); // This test created this exact link.
        [$exit, $output] = $this->install($target);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('already current; no manual merge', $output);
        self::assertFileExists($target.'/.workflow/PRD.md');
    }

    public static function containedTargets(): array
    {
        return [
            'equal' => ['kit'],
            'descendant' => ['kit/new/target'],
            'ancestor' => ['.'],
            'equal alias' => ['alias'],
            'symlink missing suffix' => ['alias/new/target'],
            'symlink then parent' => ['child-alias/../new/target'],
            'symlink then parent ancestor' => ['alias/..'],
            'missing then parent' => ['kit/missing/../new/target'],
        ];
    }

    #[DataProvider('containedTargets')]
    public function testContainmentRefusesBeforeWriting(string $relative): void
    {
        mkdir($this->kit.'/child');
        symlink($this->kit, $this->root.'/alias');
        symlink($this->kit.'/child', $this->root.'/child-alias');
        $before = $this->snapshot();
        [$exit, $output] = $this->install($this->root.'/'.$relative, true);
        self::assertSame(2, $exit, $output);
        self::assertSame($before, $this->snapshot());
    }

    public function testFilesystemRootIsAnAncestor(): void
    {
        // Exercise the root boundary as a pure guard, not a copy command: even
        // a broken guard must never write the filesystem root during a test.
        $command = new \Workflow\Console\Command\InstallCommand();
        $contains = new \ReflectionMethod($command, 'contains');
        self::assertTrue($contains->invoke($command, '/', $this->kit));
        self::assertFalse($contains->invoke($command, $this->kit, $this->kit.'-sibling'));
    }

    public static function invalidComponents(): array
    {
        return [
            'dangling final' => ['dangling'],
            'dangling before missing' => ['dangling/child'],
            'dangling before parent' => ['dangling/../host'],
            'file final' => ['file'],
            'file before missing' => ['file/child'],
            'file before parent' => ['file/../host'],
            'file symlink before parent' => ['file-link/../host'],
        ];
    }

    #[DataProvider('invalidComponents')]
    public function testInvalidComponentsCannotBeLexicallyBypassed(string $relative): void
    {
        symlink($this->root.'/absent', $this->root.'/dangling');
        $this->put($this->root.'/file', 'not a directory');
        symlink($this->root.'/file', $this->root.'/file-link');
        $before = $this->snapshot();
        [$exit, $output] = $this->install($this->root.'/'.$relative);
        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('dangling or not a directory', $output);
        self::assertSame($before, $this->snapshot());
    }

    public function testOutsideSymlinkThenParentUsesPhysicalParentAndRetainsMissingSuffix(): void
    {
        mkdir($this->root.'/outside/deep', 0777, true);
        symlink($this->root.'/outside/deep', $this->root.'/alias');
        [$exit, $output] = $this->install($this->root.'/alias/../missing/project');
        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->root.'/outside/missing/project/AGENTS.md');
        self::assertFileDoesNotExist($this->root.'/missing');
    }

    public function testRelativeSiblingWithSharedPrefixIsNotContained(): void
    {
        [$exit, $output] = $this->install('kit-sibling');
        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->root.'/kit-sibling/AGENTS.md');
    }

    public function testExistingOutsideSymlinkAliasResolvesToItsDestination(): void
    {
        mkdir($this->root.'/outside');
        symlink($this->root.'/outside', $this->root.'/alias');
        [$exit, $output] = $this->install($this->root.'/alias');
        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->root.'/outside/AGENTS.md');
        self::assertTrue(is_link($this->root.'/alias'));
    }

    #[DataProvider('forceModes')]
    public function testSourceAndDestinationLinksAndTypeCollisionsAreHeld(bool $force): void
    {
        $target = $this->root.'/host';
        $external = $this->root.'/external';
        $this->put($external.'/sentinel', 'external bytes');
        $this->put($external.'/bin/workflow', 'external executable');
        chmod($external.'/bin/workflow', 0600);
        mkdir($target);
        symlink($external.'/sentinel', $target.'/AGENTS.md');
        mkdir($target.'/README.md');
        symlink($external.'/missing', $target.'/LICENSE');
        symlink($external, $target.'/.agents');
        symlink($external, $target.'/cli');
        $this->put($target.'/docs/install.md/host.txt', 'directory collision');
        $this->put($target.'/docs/as-directory', 'file collision');
        $this->put($this->kit.'/docs/as-directory/kit.txt', 'do not descend');
        $this->put($this->kit.'/docs/linked-directory/kit.txt', 'do not follow');
        symlink($external, $target.'/docs/linked-directory');
        symlink($external.'/sentinel', $this->kit.'/docs/source-file-link');
        symlink($external, $this->kit.'/docs/source-directory-link');
        symlink($external.'/missing', $this->kit.'/docs/source-dangling-link');
        symlink($external.'/sentinel', $target.'/docs/.gitignore');
        $this->put($this->kit.'/docs/destination-link', 'kit bytes');
        symlink($external.'/sentinel', $target.'/docs/destination-link');
        $this->put($this->kit.'/docs/dangling-link', 'kit bytes');
        symlink($external.'/absent', $target.'/docs/dangling-link');

        [$exit, $output] = $this->install($target, $force);
        self::assertSame(1, $exit, $output);
        foreach (['AGENTS.md', 'LICENSE', '.agents', 'cli', 'docs/.gitignore', 'docs/destination-link', 'docs/dangling-link', 'docs/linked-directory'] as $link) {
            self::assertTrue(is_link($target.'/'.$link), $link);
        }
        self::assertDirectoryExists($target.'/README.md');
        self::assertSame('directory collision', file_get_contents($target.'/docs/install.md/host.txt'));
        self::assertSame('file collision', file_get_contents($target.'/docs/as-directory'));
        foreach (['source-file-link', 'source-directory-link', 'source-dangling-link'] as $path) {
            self::assertFalse(is_link($target.'/docs/'.$path));
            self::assertFileDoesNotExist($target.'/docs/'.$path);
        }
        self::assertSame('external bytes', file_get_contents($external.'/sentinel'));
        self::assertSame(['bin', 'sentinel'], array_values(array_diff(scandir($external), ['.', '..'])));
        clearstatcache();
        self::assertSame(0600, fileperms($external.'/bin/workflow') & 0777);
    }

    public function testSourceRootLinksAreNotImported(): void
    {
        unlink($this->kit.'/AGENTS.md');
        symlink($this->kit.'/README.md', $this->kit.'/AGENTS.md');
        rename($this->kit.'/.agents', $this->kit.'/source-agents');
        symlink($this->kit.'/source-agents', $this->kit.'/.agents');
        [$exit, $output] = $this->install($this->root.'/host', true);
        self::assertSame(1, $exit, $output);
        self::assertFileDoesNotExist($this->root.'/host/AGENTS.md');
        self::assertDirectoryDoesNotExist($this->root.'/host/.agents');
    }

    #[DataProvider('forceModes')]
    public function testLinkedBinDirectoryIsNotFollowedByCopyOrChmod(bool $force): void
    {
        $external = $this->root.'/external';
        $this->put($external.'/workflow', 'host executable');
        chmod($external.'/workflow', 0600);
        mkdir($this->root.'/host/cli', 0777, true);
        symlink($external, $this->root.'/host/cli/bin');
        [$exit, $output] = $this->install($this->root.'/host', $force);
        self::assertSame(0, $exit, $output);
        self::assertTrue(is_link($this->root.'/host/cli/bin'));
        self::assertSame('host executable', file_get_contents($external.'/workflow'));
        clearstatcache();
        self::assertSame(0600, fileperms($external.'/workflow') & 0777);
        self::assertSame(['workflow'], array_values(array_diff(scandir($external), ['.', '..'])));
    }

    public static function unsafeWorkflowPaths(): array
    {
        return [
            'linked workflow' => ['.workflow', 'link'],
            'workflow file' => ['.workflow', 'file'],
            'linked items' => ['.workflow/items', 'link'],
            'linked PRD' => ['.workflow/PRD.md', 'link'],
            'linked board' => ['.workflow/board.html', 'link'],
            'directory board' => ['.workflow/board.html', 'directory'],
        ];
    }

    #[DataProvider('unsafeWorkflowPaths')]
    public function testInstallerRejectsUnsafeInitializerAndBoardDestinations(string $relative, string $type): void
    {
        $target = $this->root.'/host';
        $path = $target.'/'.$relative;
        mkdir(dirname($path), 0777, true);
        $this->put($this->root.'/external/sentinel', 'untouched');
        if ($type === 'link') {
            symlink($this->root.'/external', $path);
        } elseif ($type === 'directory') {
            mkdir($path);
        } else {
            file_put_contents($path, 'wrong type');
        }
        [$exit, $output] = $this->install($target, true);
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('Unsafe initializer path', $output);
        self::assertStringContainsString('Earlier writes may remain', $output);
        self::assertFileExists($target.'/AGENTS.md');
        self::assertSame('untouched', file_get_contents($this->root.'/external/sentinel'));
        self::assertSame(['sentinel'], array_values(array_diff(scandir($this->root.'/external'), ['.', '..'])));
        self::assertSame($type === 'link', is_link($path));
        if ($type === 'directory') {
            self::assertDirectoryExists($path);
        } elseif ($type === 'file') {
            self::assertSame('wrong type', file_get_contents($path));
        }
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $paths = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            $paths[$file->getPathname()] = $file->isLink() ? 'link:'.readlink($file->getPathname())
                : ($file->isDir() ? 'directory' : (string) file_get_contents($file->getPathname()));
        }
        ksort($paths);

        return $paths;
    }
}
