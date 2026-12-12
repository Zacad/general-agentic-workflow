<?php

declare(strict_types=1);

namespace Workflow\Read;

use Workflow\Domain\Item;

final class HumanItemView
{
    public static function introduction(Item $item): string
    {
        $content = $item->scopeIn === [] ? 'none' : implode("\n", array_map(
            static fn (string $entry): string => '- '.$entry,
            $item->scopeIn,
        ));
        $design = self::design($item);
        return "<!-- workflow-item-v2 -->\n# ".($item->title === '' ? 'not written' : $item->title)
            ."\n\n## Goal\n\n".($item->outcome === '' ? 'not written' : $item->outcome)
            ."\n\n## Content\n\n".$content
            ."\n\n## Design\n\n".$design;
    }

    private static function design(Item $item): string
    {
        // Match the section boundaries used by Item::designHash(), without
        // changing the single-section CLI and model contracts.
        $body = str_replace("\r\n", "\n", $item->body);
        preg_match_all('/^##[ \t]+(Plan|Design|Decisions|Progress)[ \t]*$/m', $body, $matches, PREG_OFFSET_CAPTURE);
        $parts = [];
        foreach ($matches[0] as $index => [$heading, $offset]) {
            if ($matches[1][$index][0] !== 'Design') {
                continue;
            }
            $start = $offset + strlen($heading);
            $end = $matches[0][$index + 1][1] ?? strlen($body);
            $text = trim(substr($body, $start, $end - $start));
            $parts[] = ['heading' => $heading, 'text' => $text === '' ? 'not written' : $text];
        }

        if ($parts === []) {
            return 'not written';
        }
        $result = $parts[0]['text'];
        foreach (array_slice($parts, 1) as $part) {
            $result .= "\n\n".$part['heading']."\n\n".$part['text'];
        }
        return $result;
    }

    public static function render(Item $item): string
    {
        return self::introduction($item)."\n\n## Workflow details\n\n"
            .'ID: '.$item->id."\n"
            .'Kind: '.$item->kind->value."\n"
            .'Status: '.$item->status->value."\n"
            .'Phase: '.$item->phase->value."\n"
            .'Priority: '.$item->priority."\n"
            .'Parent: '.($item->parent ?? 'none')."\n"
            .'Dependencies: '.($item->dependsOn === [] ? 'none' : implode(', ', $item->dependsOn))."\n";
    }
}
