<?php

declare(strict_types=1);

namespace Prism\Acp\Prompt;

use Prism\Acp\Support\Js;

/**
 * Prompt content: what a person sends in one turn, as ACP carries it. A block is ACP's own prompt ContentBlock, field
 * for field (`text`; `image` with base64 `data` and `mimeType`; `resource` holding `text` or a base64 `blob`), as the
 * stdClass the wire delivered, so a client's blocks reach a driver unchanged. A plain string is one text block.
 *
 * Ported from prism-acp-ts src/prompt.ts.
 */
final class Prompt
{
    /** The kinds a driver may declare it takes. */
    public const KINDS = ['text', 'image', 'resource-text', 'resource-blob'];

    /** The image types both providers document taking (Anthropic's vision guide: JPEG, PNG, GIF, WebP). */
    public const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    private const KIND_LABEL = [
        'text' => 'text',
        'image' => 'images',
        'resource-text' => 'text files',
        'resource-blob' => 'binary files',
    ];

    /** The kind of a block, or null when it is not one of ACP's prompt blocks this package knows how to send. */
    public static function blockKind(mixed $block): ?string
    {
        $type = Js::get($block, 'type');
        if ($type === 'text') {
            return 'text';
        }
        if ($type === 'image') {
            return 'image';
        }
        if ($type === 'resource') {
            $resource = Js::get($block, 'resource');
            if (Js::string($resource, 'text') !== null) {
                return 'resource-text';
            }
            if (Js::string($resource, 'blob') !== null) {
                return 'resource-blob';
            }
        }

        return null;
    }

    /**
     * Check a prompt against what a driver takes and return its blocks. Throws PromptRefused for the FIRST block it
     * will not send, so nothing is written for a prompt that would arrive incomplete.
     *
     * @param  string|list<mixed>  $content
     * @param  list<string>  $accepts
     * @return list<\stdClass>
     */
    public static function blocks(string|array $content, array $accepts): array
    {
        $blocks = is_string($content) ? [(object) ['type' => 'text', 'text' => $content]] : $content;
        if ($blocks === []) {
            throw new \InvalidArgumentException('a prompt needs at least one block');
        }
        $checked = [];
        foreach ($blocks as $index => $block) {
            $kind = self::blockKind($block);
            if ($kind === null || ! $block instanceof \stdClass) {
                throw new PromptRefused($index, self::describe($block), 'not a prompt block this driver can send');
            }
            if (! in_array($kind, $accepts, true)) {
                throw new PromptRefused($index, self::describe($block), 'this driver does not take '.self::KIND_LABEL[$kind]);
            }
            if ($kind === 'text' && Js::string($block, 'text') === null) {
                throw new PromptRefused($index, 'text', 'it has no text');
            }
            if ($kind === 'image') {
                $mime = Js::string($block, 'mimeType');
                if ($mime === null || ! in_array($mime, self::IMAGE_TYPES, true)) {
                    throw new PromptRefused($index, self::describe($block), 'images must be one of '.implode(', ', self::IMAGE_TYPES));
                }
                $data = Js::string($block, 'data');
                if ($data === null || $data === '' || preg_match('#\A[A-Za-z0-9+/]+={0,2}\z#', $data) !== 1) {
                    throw new PromptRefused($index, self::describe($block), 'its data is not base64 image bytes');
                }
            }
            if ($kind === 'resource-text' || $kind === 'resource-blob') {
                $resource = Js::get($block, 'resource');
                $uri = Js::string($resource, 'uri');
                if ($uri === null || $uri === '') {
                    throw new PromptRefused($index, self::describe($block), 'it has no uri');
                }
                if ($kind === 'resource-blob' && Js::string($resource, 'blob') === '') {
                    throw new PromptRefused($index, self::describe($block), 'its blob is empty');
                }
            }
            $checked[] = $block;
        }

        return $checked;
    }

    /**
     * What is escaped in a file's text: `<`, an `&` that starts something entity-shaped, and the characters a model may
     * read as `<` besides `<` itself -- Unicode's confusables for `<` (U+02C2, U+1438, U+16B2, U+2039, U+276E,
     * U+1D236), its compatibility forms (U+FE64 small, U+FF1C fullwidth), the angle brackets (U+2329, U+276C, U+27E8,
     * U+29FC, U+3008), and the invisible tag characters U+E0000..U+E007F, which spell ASCII without showing anything.
     * Spelled out code point by code point, identically to the TypeScript reference and the Python port.
     */
    private const FILE_TEXT_ESCAPES = '/<|&(?=[#A-Za-z])|[\x{02C2}\x{1438}\x{16B2}\x{2039}\x{2329}\x{276C}\x{276E}\x{27E8}\x{29FC}\x{3008}\x{FE64}\x{FF1C}\x{1D236}\x{E0000}-\x{E007F}]/u';

    /** What is escaped in a header attribute: everything but printable ASCII, and `"`, `&`, `<`, `>` within it. */
    private const FILE_HEADER_ESCAPES = '/[^\x20\x21\x23-\x25\x27-\x3B\x3D\x3F-\x7E]/u';

    /**
     * A text file as prompt text, framed so the model can tell where the file starts and ends and which file it is:
     *
     *     <file uri="file:///work/notes.md" mimeType="text/markdown">
     *     ...the file's text...
     *     </file>
     *
     * The uri, the type and the text are chosen by whoever supplied the file, so none of them may end the frame or
     * open another one. The frame's own `<file` and `</file>` are the ONLY two tags in the output, whatever the input.
     * The bytes are identical to the TypeScript reference's `fileAsText`.
     *
     * - Header attributes (uri, mimeType): printable ASCII is kept except `"` `&` `<` `>`, which become `&quot;`
     *   `&amp;` `&lt;` `&gt;`; EVERY other code point becomes `&#xHEX;`. The header is one line of plain ASCII.
     * - Body: `<` becomes `&lt;`; `&` becomes `&amp;` when the next character is `#` or an ASCII letter; and each
     *   character a model may read as `<` (FILE_TEXT_ESCAPES) becomes `&#xHEX;`. Everything else is kept as written.
     * - A `mimeType` that is not a string is left out, as an absent one is.
     *
     * Hex is uppercase, without leading zeros. Text that is not valid UTF-8 is refused: it cannot be framed as text.
     */
    public static function fileAsText(\stdClass $resource): string
    {
        $mime = Js::string($resource, 'mimeType');
        $type = $mime === null ? '' : ' mimeType="'.self::fileHeaderValue($mime).'"';

        return '<file uri="'.self::fileHeaderValue(Js::string($resource, 'uri') ?? '').'"'.$type.">\n"
            .self::fileBodyText(Js::string($resource, 'text') ?? '')."\n</file>";
    }

    private static function hexRef(string $character): string
    {
        return '&#x'.strtoupper(dechex((int) mb_ord($character, 'UTF-8'))).';';
    }

    private static function fileBodyText(string $text): string
    {
        $out = preg_replace_callback(self::FILE_TEXT_ESCAPES, static fn (array $m): string => match ($m[0]) {
            '<' => '&lt;',
            '&' => '&amp;',
            default => self::hexRef($m[0]),
        }, $text);
        if ($out === null) {
            throw new \InvalidArgumentException('a text file must be valid UTF-8');
        }

        return $out;
    }

    private static function fileHeaderValue(string $value): string
    {
        $out = preg_replace_callback(self::FILE_HEADER_ESCAPES, static fn (array $m): string => match ($m[0]) {
            '"' => '&quot;',
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            default => self::hexRef($m[0]),
        }, $value);
        if ($out === null) {
            throw new \InvalidArgumentException('a text file\'s uri and type must be valid UTF-8');
        }

        return $out;
    }

    /** What a block is, for a refusal: its MIME type where it has one, else its ACP type. */
    private static function describe(mixed $block): string
    {
        if (! $block instanceof \stdClass) {
            return match (true) {
                is_string($block) => 'string',
                is_int($block), is_float($block) => 'number',
                is_bool($block) => 'boolean',
                // JavaScript's typeof: null and an array are both "object".
                default => 'object',
            };
        }
        $resource = Js::get($block, 'resource');
        $mime = Js::string($block, 'mimeType') ?? Js::string($resource, 'mimeType');
        $type = Js::string($block, 'type') ?? 'untyped';

        return $mime === null ? $type : "{$type} {$mime}";
    }
}
