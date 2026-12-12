<?php

declare(strict_types=1);

namespace Workflow\Tests\Domain;

use PHPUnit\Framework\TestCase;
use Workflow\Domain\FrontMatter;
use Workflow\Domain\InvalidItemException;

final class FrontMatterTest extends TestCase
{
    public function testV2RoundTripUsesExactByteLengthsAndLiteralMarkers(): void
    {
        $data = ['id' => 'T-001', 'kind' => 'task', 'title' => "東京 <!-- workflow-end-v2 1 2 3 -->",
            'outcome' => "goal\n<!-- workflow-body-v2 -->", 'scope' => ['in' => ['one'], 'out' => []],
            'custom' => ['nested' => "a\n---\n\n"]];
        $body = "## Design\n\nFirst\n\n## Design\n\n<!-- workflow-end-v2 1 2 3 -->\n";
        $raw = FrontMatter::renderV2($data, $body);
        self::assertMatchesRegularExpression('/<!-- workflow-end-v2 [0-9]+ [0-9]+ [0-9]+ -->\n\z/', $raw);
        self::assertSame(['data' => $data, 'body' => $body], FrontMatter::parse($raw));
        $legacy = \Workflow\Domain\Item::fromArray($data, $body);
        $parsed = FrontMatter::parse($raw);
        $v2 = \Workflow\Domain\Item::fromArray($parsed['data'], $parsed['body']);
        self::assertSame($legacy->scopeHash(), $v2->scopeHash());
        self::assertSame($legacy->designHash(), $v2->designHash());
    }

    public function testV2RejectsDamagedFramesAndProjection(): void
    {
        $raw = FrontMatter::renderV2(['id' => 'T-001', 'kind' => 'task', 'title' => 'Title'], "## Design\n\ntext\n");
        $cases = [
            $raw.'x',
            substr($raw, 0, -4),
            str_replace('# Title', '# Changed', $raw),
            str_replace('workflow-body-v2', 'workflow-body-v3', $raw),
            preg_replace('/workflow-end-v2 [0-9]+/', 'workflow-end-v2 9999999999999999999999999', $raw),
            preg_replace('/workflow-end-v2 ([0-9]+)/', 'workflow-end-v2 0$1', $raw),
            str_replace('workflow-end-v2', 'workflow-end-v3', $raw),
            $raw."\xff",
        ];
        foreach ($cases as $case) {
            try {
                FrontMatter::parse($case);
                self::fail('Damaged frame was accepted.');
            } catch (InvalidItemException) {
                self::assertTrue(true);
            }
        }
    }

    public function testV2ExactFrameAndBodyNormalization(): void
    {
        $data = ['id' => 'T-001', 'kind' => 'task', 'title' => '🌍'];
        $raw = FrontMatter::renderV2($data, "\r\n## Design\r\n\r\nA\r\n\r\n");
        self::assertMatchesRegularExpression('/\A(.*)\n<!-- workflow-body-v2 -->\n(.*)\n## Workflow metadata\n\n(.*)\n<!-- workflow-end-v2 ([0-9]+) ([0-9]+) ([0-9]+) -->\n\z/s', $raw);
        preg_match('/\A(.*)\n<!-- workflow-body-v2 -->\n(.*)\n## Workflow metadata\n\n(.*)\n<!-- workflow-end-v2 ([0-9]+) ([0-9]+) ([0-9]+) -->\n\z/s', $raw, $m);
        self::assertSame([strlen($m[1]), strlen($m[2]), strlen($m[3])], [(int) $m[4], (int) $m[5], (int) $m[6]]);
        self::assertSame("## Design\n\nA\n", FrontMatter::parse($raw)['body']);
        self::assertSame("\n", FrontMatter::parse(FrontMatter::renderV2($data, ''))['body']);
    }

    public function testV2PreservesRawSegmentBytesAndRejectsBadYaml(): void
    {
        $data = ['id' => 'T-001', 'kind' => 'task', 'title' => 'test'];
        $body = "## Design\r\n\r\nfirst\r\n\r\n## Design\r\nsecond\r\n\r\n";
        $yaml = "id: T-001\nkind: task\ntitle: test\n";
        $intro = \Workflow\Read\HumanItemView::introduction(\Workflow\Domain\Item::fromArray($data, $body));
        $frame = static fn (string $yaml): string => $intro."\n<!-- workflow-body-v2 -->\n".$body
            ."\n## Workflow metadata\n\n".$yaml."\n<!-- workflow-end-v2 ".strlen($intro).' '.strlen($body).' '.strlen($yaml)." -->\n";
        self::assertSame($body, FrontMatter::parse($frame($yaml))['body']);
        try {
            FrontMatter::parse($frame("id: [bad\n"));
            self::fail('Invalid YAML accepted.');
        } catch (InvalidItemException) {
            self::assertTrue(true);
        }
    }

    public function testRoundTripPreservesDataAndBody(): void
    {
        $data = [
            'id' => 'T-001',
            'kind' => 'task',
            'parent' => null,
            'title' => 'Parse: front matter',
            'depends_on' => [],
            'acceptance' => ['one', 'two'],
            'scope' => ['in' => ['a'], 'out' => []],
        ];
        $body = "## Plan\n\nDo the thing.\n\n## Progress\n";

        $rendered = FrontMatter::render($data, $body);
        $parsed = FrontMatter::parse($rendered);

        self::assertSame($data, $parsed['data']);
        self::assertSame($body, $parsed['body']);
    }

    public function testEmptyArraysRenderAsSequences(): void
    {
        $data = ['depends_on' => [], 'scope' => ['in' => [], 'out' => []]];
        $rendered = FrontMatter::render($data, '');

        self::assertStringContainsString('depends_on: []', $rendered);
        self::assertStringContainsString('in: []', $rendered);
        self::assertStringContainsString('out: []', $rendered);
        self::assertSame($data, FrontMatter::parse($rendered)['data']);
    }

    public function testEmptyDataKeepsClosingDelimiterOnItsOwnLine(): void
    {
        $rendered = FrontMatter::render([], 'body');

        self::assertSame("---\n[]\n---\n\nbody\n", $rendered);
        self::assertSame(['data' => [], 'body' => "body\n"], FrontMatter::parse($rendered));
    }

    public function testBraceShapedLiteralTextIsNotRewritten(): void
    {
        $data = [
            'title' => 'JSON: {}',
            'spaced' => 'JSON: { }',
            'literal' => '{}',
            'key JSON: {}' => 'value',
            'multiline' => "JSON: {}\nsecond: { }\n",
        ];

        $rendered = FrontMatter::render($data, '');

        self::assertStringContainsString('JSON: {}', $rendered);
        self::assertSame($data, FrontMatter::parse($rendered)['data']);
    }

    public function testFinalMultilineValuesRetainExactTerminalNewlines(): void
    {
        $values = [
            'none' => "first\nsecond",
            'one' => "first\nsecond\n",
            'many' => "first\nsecond\n\n\n",
            'one blank line' => "\n",
            'many blank lines' => "\n\n\n",
        ];

        foreach ($values as $ending => $value) {
            $variants = [
                'scalar' => ['custom' => $value],
                'nested mapping' => ['custom' => ['text' => $value]],
                'nested sequence' => ['custom' => [$value]],
            ];

            foreach ($variants as $shape => $data) {
                $message = $shape.' with '.$ending.' terminal newlines';
                $rendered = FrontMatter::render($data, 'body');
                $parsed = FrontMatter::parse($rendered);

                self::assertStringContainsString("\n---\n\nbody\n", $rendered, $message);
                self::assertSame($data, $parsed['data'], $message);
                self::assertSame("body\n", $parsed['body'], $message);
                self::assertSame($parsed, FrontMatter::parse(FrontMatter::render($parsed['data'], $parsed['body'])), $message);
            }
        }
    }

    public function testParsePreservesBlockScalarBoundaryNewline(): void
    {
        $blocks = [
            ["|-\n  first\n  second\n", "first\nsecond"],
            ["|\n  first\n  second\n", "first\nsecond\n"],
            ["|+\n  first\n  second\n\n\n", "first\nsecond\n\n\n"],
        ];

        foreach ($blocks as [$block, $value]) {
            foreach (["---\n\nbody\n", "---\n", '---'] as $closing) {
                $parsed = FrontMatter::parse("---\ncustom: ".$block.$closing);

                self::assertSame(['custom' => $value], $parsed['data']);
                self::assertSame(str_contains($closing, 'body') ? "body\n" : '', $parsed['body']);
            }
        }
    }

    public function testNestedUnknownValuesAndDelimiterTextRoundTrip(): void
    {
        $data = [
            'custom' => [
                'unicode' => 'Zażółć gęślą jaźń — 東京 🧪',
                'colon' => 'label: value',
                'delimiters' => ['---', '...', "first\n---\n...\nlast\n\n"],
                'empty' => [],
                'nested' => [
                    ['json' => 'JSON: {}', 'empty' => []],
                    [],
                    ['bool' => false, 'null' => null, 'int' => 7, 'float' => 2.5, 'string' => '001'],
                ],
            ],
        ];
        $body = "## Plan\n\n---\n\nBody delimiter stays in Markdown.\n";

        self::assertSame(['data' => $data, 'body' => $body], FrontMatter::parse(FrontMatter::render($data, $body)));
    }

    public function testRenderKeepsExistingBodyNormalization(): void
    {
        $body = "\r\n\r\n## Plan\r\n\r\nKeep internal spaces.  \r\nLast line. \r\n \t\r\n\r\n";
        $rendered = FrontMatter::render(['title' => 'Body'], $body);

        self::assertSame("---\ntitle: Body\n---\n\n## Plan\n\nKeep internal spaces.  \nLast line.\n", $rendered);
        self::assertSame("## Plan\n\nKeep internal spaces.  \nLast line.\n", FrontMatter::parse($rendered)['body']);
    }

    public function testParseKeepsExistingBodyNormalization(): void
    {
        $parsed = FrontMatter::parse("---\r\ntitle: Body\r\n---\r\n\r\n\r\nbody  \r\n\r\n");

        self::assertSame(['title' => 'Body'], $parsed['data']);
        self::assertSame("body  \n\n", $parsed['body']);
    }

    public function testUnknownKeysArePreserved(): void
    {
        $parsed = FrontMatter::parse("---\nid: T-001\ncustom: keep me\n---\nbody\n");

        self::assertSame('keep me', $parsed['data']['custom']);
        self::assertSame("body\n", $parsed['body']);
    }

    public function testMissingDelimiterIsRejected(): void
    {
        $this->expectException(InvalidItemException::class);
        FrontMatter::parse("id: T-001\nbody\n");
    }

    public function testInvalidYamlIsRejected(): void
    {
        $this->expectException(InvalidItemException::class);
        FrontMatter::parse("---\n: bad\n---\nbody\n");
    }

    public function testUnclosedYamlSequenceIsRejected(): void
    {
        $this->expectException(InvalidItemException::class);
        $this->expectExceptionMessage('Invalid YAML front matter:');
        FrontMatter::parse("---\ncustom: [one, two\n---\nbody\n");
    }
}
