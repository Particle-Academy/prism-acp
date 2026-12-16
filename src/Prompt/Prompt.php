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
     * will not send -- including a text block or file whose text contains the frame tag of ANY text file in the same
     * prompt -- so nothing is written for a prompt that would arrive incomplete or with a frame that could be closed
     * early. Each file's tag is computed before any text is checked.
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
        // Every file's frame tag, then every text in the prompt against all of them: a text holding any tag of this
        // prompt -- its own or another file's -- could close that frame early, so the prompt is refused instead.
        $tags = [];
        foreach ($checked as $index => $block) {
            $resource = Js::get($block, 'resource');
            if (self::blockKind($block) === 'resource-text' && $resource instanceof \stdClass) {
                try {
                    $tags[] = self::fileFrameTag($resource);
                } catch (\InvalidArgumentException) {
                    throw new PromptRefused($index, self::describe($block), 'it is not valid UTF-8');
                }
            }
        }
        foreach ($checked as $index => $block) {
            $text = self::blockKind($block) === 'text' ? Js::string($block, 'text') : Js::string(Js::get($block, 'resource'), 'text');
            foreach ($tags as $tag) {
                if ($text !== null && str_contains($text, $tag)) {
                    throw new PromptRefused($index, self::describe($block), 'its text contains a file frame tag of this prompt');
                }
            }
        }

        return $checked;
    }

    /**
     * A digest that replaces SHA-256's, for tests only: a text holding its own tag needs a SHA-256 fixed point, so the
     * refusal of one can only be reached with the digest pinned. Never set outside a test.
     *
     * @var array<'sha256', string>
     */
    private static array $pinnedDigest = [];

    /** What is escaped in a header attribute: everything but printable ASCII, and `"`, `&`, `<`, `>` within it. */
    private const FILE_HEADER_ESCAPES = '/[^\x20\x21\x23-\x25\x27-\x3B\x3D\x3F-\x7E]/u';

    /**
     * A text file as prompt text, in a frame whose tag name is derived from the file itself:
     *
     *     <file-0123456789abcdef0123456789abcdef uri="file:///work/notes.md" mimeType="text/markdown">
     *     ...the file's text, exactly as supplied...
     *     </file-0123456789abcdef0123456789abcdef>
     *
     * The uri, the type and the text are chosen by whoever supplied the file. The guarantee: the closing tag
     * `</file-H>` occurs exactly once, as the final line, and the header is one line naming exactly the supplied uri
     * and type. The text is carried RAW -- not escaped -- so a model can quote and edit it byte for byte. The bytes are
     * identical to the TypeScript reference's `fileAsText`.
     *
     * - `H` is {@see self::fileFrameTag()}: 32 lowercase hex digits of SHA-256 over the uri, the type and the text. A
     *   text cannot contain `file-H` without containing its own digest; if it ever does, it is refused, not framed.
     * - Across a prompt, {@see self::blocks()} refuses any text block or file whose text contains the frame tag of ANY
     *   file in the same prompt, so each `</file-H>` the model reads occurs exactly once, as the last line of its frame.
     * - Header attributes: printable ASCII is kept except `"` `&` `<` `>`, which become `&quot;` `&amp;` `&lt;`
     *   `&gt;`; EVERY other code point becomes `&#xHEX;`, uppercase hex without leading zeros. A `mimeType` that is
     *   not a string is left out, as an absent one is.
     * - The reference first turns unpaired surrogates into U+FFFD. A PHP string cannot hold one: JSON decoding has
     *   already made each U+FFFD. Bytes that are not valid UTF-8 are refused with `InvalidArgumentException`.
     */
    public static function fileAsText(\stdClass $resource): string
    {
        [$uri, $mime, $text] = self::fileFields($resource);

        return self::frame($uri, $mime, $text, self::tagFor($uri, $mime, $text));
    }

    /** The frame itself, refusing a text that holds its tag. Separate from the digest so a test can reach the refusal. */
    private static function frame(string $uri, ?string $mime, string $text, string $tag): string
    {
        if (str_contains($text, $tag)) {
            throw new \InvalidArgumentException('a text file cannot be framed: its text contains its own frame tag');
        }
        $type = $mime === null ? '' : ' mimeType="'.self::fileHeaderValue($mime).'"';

        return '<'.$tag.' uri="'.self::fileHeaderValue($uri).'"'.$type.">\n".$text."\n</".$tag.'>';
    }

    /**
     * The tag a file's frame carries: `file-` and the first 32 lowercase hex digits of SHA-256 over, in order,
     *
     * - the uri: its UTF-8 byte length as an unsigned 64-bit big-endian integer, then its UTF-8 bytes;
     * - the type: one byte 0x00 when there is none (absent or not a string), else 0x01, then its length and bytes;
     * - the text: its length and bytes as above.
     */
    public static function fileFrameTag(\stdClass $resource): string
    {
        [$uri, $mime, $text] = self::fileFields($resource);

        return self::tagFor($uri, $mime, $text);
    }

    /** @return array{string, ?string, string} */
    private static function fileFields(\stdClass $resource): array
    {
        $uri = Js::string($resource, 'uri') ?? '';
        $mime = Js::string($resource, 'mimeType');
        $text = Js::string($resource, 'text') ?? '';
        foreach ([$uri, $mime ?? '', $text] as $field) {
            if (! mb_check_encoding($field, 'UTF-8')) {
                throw new \InvalidArgumentException('a text file\'s uri, type and text must be valid UTF-8');
            }
        }

        return [$uri, $mime, $text];
    }

    private static function tagFor(string $uri, ?string $mime, string $text): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, pack('J', strlen($uri)).$uri);
        hash_update($hash, $mime === null ? "\x00" : "\x01".pack('J', strlen($mime)).$mime);
        hash_update($hash, pack('J', strlen($text)));
        hash_update($hash, $text);
        $digest = hash_final($hash);

        return 'file-'.substr(self::$pinnedDigest['sha256'] ?? $digest, 0, 32);
    }

    private static function fileHeaderValue(string $value): string
    {
        $out = preg_replace_callback(self::FILE_HEADER_ESCAPES, static fn (array $m): string => match ($m[0]) {
            '"' => '&quot;',
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            default => '&#x'.strtoupper(dechex((int) mb_ord($m[0], 'UTF-8'))).';',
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
        $type = self::oneLine(Js::string($block, 'type') ?? 'untyped');

        return $mime === null ? $type : $type.' '.self::oneLine($mime);
    }

    /** The sender's words in a refusal, written as the frame header writes them: one line of plain ASCII. */
    private static function oneLine(string $value): string
    {
        return self::fileHeaderValue(mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8'));
    }
}
