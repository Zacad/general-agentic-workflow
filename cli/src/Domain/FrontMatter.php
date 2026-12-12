<?php

declare(strict_types=1);

namespace Workflow\Domain;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class FrontMatter
{
    /**
     * @return array{data: array<string, mixed>, body: string}
     */
    public static function parse(string $raw): array
    {
        if (str_starts_with($raw, '<!-- workflow-item-v2 -->')) {
            return self::parseV2($raw);
        }
        $raw = str_replace("\r\n", "\n", $raw);

        if (!str_starts_with($raw, "---\n")) {
            throw new InvalidItemException('Missing opening "---" front matter delimiter.');
        }

        $end = strpos($raw, "\n---\n", 4);
        if ($end === false) {
            if (str_ends_with($raw, "\n---")) {
                $end = strlen($raw) - 4;
            } else {
                throw new InvalidItemException('Missing closing "---" front matter delimiter.');
            }
        }

        // The newline before the delimiter belongs to YAML block scalars.
        $yaml = substr($raw, 4, $end - 3);
        $body = substr($raw, $end + 5);

        return ['data' => self::parseYaml($yaml), 'body' => ltrim($body, "\n")];
    }

    private static function parseYaml(string $yaml): array
    {
        try {
            $data = Yaml::parse($yaml);
            // Preserve the distinction between an empty YAML mapping and list.
            $typed = Yaml::parse($yaml, Yaml::PARSE_OBJECT_FOR_MAP);
            if ($typed instanceof \stdClass && property_exists($typed, 'automated_events')) {
                if (!is_array($typed->automated_events)) {
                    throw new InvalidItemException('automated_events must be a YAML sequence.');
                }
                foreach ($typed->automated_events as $event) {
                    if (!$event instanceof \stdClass) {
                        throw new InvalidItemException('Each automated event must be a YAML mapping.');
                    }
                }
            }
        } catch (ParseException $exception) {
            throw new InvalidItemException('Invalid YAML front matter: '.$exception->getMessage(), 0, $exception);
        }

        if ($data === null) {
            $data = [];
        }

        if (!is_array($data)) {
            throw new InvalidItemException('Front matter must be a YAML mapping.');
        }

        return $data;
    }

    private static function parseV2(string $raw): array
    {
        if (!preg_match('//u', $raw)) {
            throw new InvalidItemException('V2 item must be UTF-8.');
        }
        if (!preg_match('/\n<!-- workflow-end-v2 (0|[1-9][0-9]*) (0|[1-9][0-9]*) (0|[1-9][0-9]*) -->\n\z/', $raw, $match, PREG_OFFSET_CAPTURE)) {
            throw new InvalidItemException('Invalid v2 item footer.');
        }
        $end = $match[0][1];
        $lengths = [];
        foreach (array_slice($match, 1) as [$decimal]) {
            if (strlen($decimal) > strlen((string) $end)
                || (strlen($decimal) === strlen((string) $end) && strcmp($decimal, (string) $end) > 0)) {
                throw new InvalidItemException('Invalid v2 segment length.');
            }
            $lengths[] = (int) $decimal;
        }
        [$i, $b, $y] = $lengths;
        $sep1 = "\n<!-- workflow-body-v2 -->\n";
        $sep2 = "\n## Workflow metadata\n\n";
        $offset = 0;
        $take = static function (int $length) use ($raw, $end, &$offset): string {
            if ($length > $end - $offset) {
                throw new InvalidItemException('Invalid v2 segment bounds.');
            }
            $value = substr($raw, $offset, $length);
            $offset += $length;
            return $value;
        };
        $intro = $take($i);
        if (!str_starts_with($intro, "<!-- workflow-item-v2 -->\n") || $take(strlen($sep1)) !== $sep1) {
            throw new InvalidItemException('Invalid v2 introduction or separator.');
        }
        $body = $take($b);
        if ($take(strlen($sep2)) !== $sep2) {
            throw new InvalidItemException('Invalid v2 metadata separator.');
        }
        $yaml = $take($y);
        if ($offset !== $end) {
            throw new InvalidItemException('Invalid v2 segment consumption.');
        }
        $data = self::parseYaml($yaml);
        $item = Item::fromArray($data, $body);
        if ($intro !== \Workflow\Read\HumanItemView::introduction($item)) {
            throw new InvalidItemException('V2 introduction does not match canonical content.');
        }
        return ['data' => $data, 'body' => $body];
    }

    /** @param array<string, mixed> $data */
    public static function renderV2(array $data, string $body): string
    {
        $body = rtrim(ltrim(str_replace("\r\n", "\n", $body), "\n"))."\n";
        $yaml = Yaml::dump($data, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        if (!str_ends_with($yaml, "\n")) {
            $yaml .= "\n";
        }
        $intro = \Workflow\Read\HumanItemView::introduction(Item::fromArray($data, $body));
        return $intro."\n<!-- workflow-body-v2 -->\n".$body."\n## Workflow metadata\n\n".$yaml
            ."\n<!-- workflow-end-v2 ".strlen($intro).' '.strlen($body).' '.strlen($yaml)." -->\n";
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function render(array $data, string $body): string
    {
        $yaml = Yaml::dump($data, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        // Keep scalar newlines intact, adding only a missing delimiter boundary.
        if (!str_ends_with($yaml, "\n")) {
            $yaml .= "\n";
        }
        $body = ltrim(str_replace("\r\n", "\n", $body), "\n");

        return "---\n".$yaml."---\n\n".rtrim($body)."\n";
    }
}
