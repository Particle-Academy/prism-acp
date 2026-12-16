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
     * The most blocks one prompt may hold. A person's turn is a handful of blocks; ten thousand is far past any real
     * one, and it bounds the work a single prompt can ask of the checks below.
     */
    public const MAX_PROMPT_BLOCKS = 10000;

    /**
     * Check a prompt against what a driver takes, and return it as the driver will send it. Each block's fields are
     * read ONCE; every check and every byte sent comes from that single read. Throws PromptRefused -- naming the first
     * block it will not send, or the prompt as a whole (index -1) -- for more than MAX_PROMPT_BLOCKS blocks; an
     * unknown type, a kind outside `$accepts`, an image of an undocumented type, a block whose required fields are
     * missing or empty, or text that is not valid UTF-8; and a prompt whose emitted text does not hold its file frames
     * exactly as framed (see checkPromptFrames). Matches the TypeScript reference's `preparePrompt`.
     *
     * @param  string|list<mixed>  $content
     * @param  list<string>  $accepts
     * @return list<PreparedBlock>
     */
    public static function prepare(string|array $content, array $accepts): array
    {
        $blocks = is_string($content) ? [(object) ['type' => 'text', 'text' => $content]] : $content;
        if (count($blocks) > self::MAX_PROMPT_BLOCKS) {
            throw new PromptRefused(-1, 'prompt', 'a prompt may hold at most '.self::MAX_PROMPT_BLOCKS.' blocks');
        }
        if ($blocks === []) {
            throw new \InvalidArgumentException('a prompt needs at least one block');
        }
        $prepared = [];
        foreach ($blocks as $index => $block) {
            $kind = self::blockKind($block);
            if ($kind === null || ! $block instanceof \stdClass) {
                throw new PromptRefused($index, self::describe($block), 'not a prompt block this driver can send');
            }
            if (! in_array($kind, $accepts, true)) {
                throw new PromptRefused($index, self::describe($block), 'this driver does not take '.self::KIND_LABEL[$kind]);
            }
            if ($kind === 'text') {
                $text = Js::string($block, 'text');
                if ($text === null) {
                    throw new PromptRefused($index, 'text', 'it has no text');
                }
                if (! mb_check_encoding($text, 'UTF-8')) {
                    throw new PromptRefused($index, 'text', 'it is not valid UTF-8');
                }
                $prepared[] = new PreparedBlock('text', $index, text: $text);

                continue;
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
                $prepared[] = new PreparedBlock('image', $index, mimeType: $mime, data: $data);

                continue;
            }
            $resource = Js::get($block, 'resource');
            $uri = Js::string($resource, 'uri');
            if (! $resource instanceof \stdClass || $uri === null || $uri === '') {
                throw new PromptRefused($index, self::describe($block), 'it has no uri');
            }
            if ($kind === 'resource-blob') {
                $blob = Js::string($resource, 'blob') ?? '';
                if ($blob === '') {
                    throw new PromptRefused($index, self::describe($block), 'its blob is empty');
                }
                $prepared[] = new PreparedBlock('binary-file', $index, mimeType: Js::string($resource, 'mimeType'), data: $blob, uri: $uri);

                continue;
            }
            try {
                [$fileUri, $fileMime, $fileText] = self::fileFields($resource);
            } catch (\InvalidArgumentException) {
                throw new PromptRefused($index, self::describe($block), 'it is not valid UTF-8');
            }
            $tag = self::tagFor($fileUri, $fileMime, $fileText);
            $prepared[] = new PreparedBlock('file', $index, text: self::frame($fileUri, $fileMime, $fileText, $tag), tag: $tag);
        }
        $problem = self::checkPromptFrames($prepared);
        if ($problem !== null) {
            [$at, $reason] = $problem;
            throw new PromptRefused($at, $at < 0 ? 'prompt' : self::describe($blocks[$at]), $reason);
        }

        return $prepared;
    }

    /**
     * Check a prompt against what a driver takes and return its blocks. Throws PromptRefused exactly when prepare()
     * would. A driver sends what prepare() returns; this is for a caller that only wants the verdict.
     *
     * @param  string|list<mixed>  $content
     * @param  list<string>  $accepts
     * @return list<\stdClass>
     */
    public static function blocks(string|array $content, array $accepts): array
    {
        self::prepare($content, $accepts);
        $blocks = is_string($content) ? [(object) ['type' => 'text', 'text' => $content]] : $content;

        return array_values(array_filter($blocks, static fn (mixed $block): bool => $block instanceof \stdClass));
    }

    /**
     * The emitted text as the frame check reads it: NFKC, then case-folded. Requires intl's Normalizer; without it
     * nothing is sent, rather than sent unchecked.
     */
    private static function fold(string $value): string
    {
        if (! class_exists(\Normalizer::class)) {
            throw new \RuntimeException('the intl extension is required to check file frames');
        }
        $normal = \Normalizer::normalize($value, \Normalizer::FORM_KC);
        if (! is_string($normal)) {
            throw new \RuntimeException('text could not be normalised for the file frame check');
        }

        return mb_convert_case($normal, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * Why a folded text does not hold exactly `$allowed` frames, or null when it does. Every `file-` followed by 32
     * hex digits must name a known frame, and each known digest must occur -- anywhere, as any 32-digit window of a
     * run of hex digits -- exactly twice per copy allowed.
     *
     * @param  array<string, int>  $allowed
     * @param  array<string, int>  $known
     */
    private static function frameProblem(string $folded, array $allowed, array $known): ?string
    {
        preg_match_all('/file-([0-9a-f]{32})/', $folded, $names);
        foreach ($names[1] as $digest) {
            if (! isset($known[$digest])) {
                return 'its text names a file frame tag that is not framed in this prompt';
            }
        }
        preg_match_all('/[0-9a-f]{32,}/', $folded, $runs);
        $counts = [];
        foreach ($runs[0] as $run) {
            for ($i = 0, $last = strlen($run) - 32; $i <= $last; $i++) {
                $window = substr($run, $i, 32);
                if (isset($known[$window])) {
                    $counts[$window] = ($counts[$window] ?? 0) + 1;
                }
            }
        }
        foreach (array_keys($known) as $digest) {
            if (($counts[$digest] ?? 0) !== 2 * ($allowed[$digest] ?? 0)) {
                return 'its text contains a file frame tag of this prompt';
            }
        }

        return null;
    }

    /**
     * The frame check, over the prompt's EMITTED text: every text the driver sends (text blocks, and each file as
     * framed), joined in order with nothing between them, folded with NFKC and then case-folded. It holds when every
     * `file-` followed by 32 hex digits names a file framed in this prompt, and each framed file's digest occurs
     * exactly twice per identical copy of that file -- its opening and closing tag, nowhere else. Text that splits a
     * tag across blocks, carries one in a header, or spells one with compatibility or case variants is therefore
     * refused. The check is one linear pass; only a refusal re-reads the blocks one by one, to name the first that is
     * wrong on its own, else the prompt. NFKC and case folding come from each language's Unicode tables, so a
     * character added to Unicode after one of them may fold differently between the three ports.
     *
     * @param  list<PreparedBlock>  $prepared
     * @return array{int, string}|null
     */
    private static function checkPromptFrames(array $prepared): ?array
    {
        $copies = [];
        $segments = [];
        foreach ($prepared as $block) {
            if ($block->type === 'file') {
                $digest = substr($block->tag, 5);
                $copies[$digest] = ($copies[$digest] ?? 0) + 1;
                $segments[] = [$block->index, $block->text, $digest];
            } elseif ($block->type === 'text') {
                $segments[] = [$block->index, $block->text, null];
            }
        }
        $reason = self::frameProblem(self::fold(implode('', array_column($segments, 1))), $copies, $copies);
        if ($reason === null) {
            return null;
        }
        foreach ($segments as [$index, $text, $own]) {
            $local = self::frameProblem(self::fold($text), $own === null ? [] : [$own => 1], $copies);
            if ($local !== null) {
                return [$index, $local];
            }
        }

        return [-1, 'its text, joined, contains a file frame tag of this prompt'];
    }

    /** What is escaped in a header attribute: everything but printable ASCII, and `"`, `&`, `<`, `>` within it. */
    private const FILE_HEADER_ESCAPES = '/[^\x20\x21\x23-\x25\x27-\x3B\x3D\x3F-\x7E]/u';

    /**
     * A text file as prompt text, in a frame whose tag name is derived from the file itself:
     *
     *     <file-0123456789abcdef0123456789abcdef uri="file:///work/notes.md" mimeType="text/markdown">
     *     ...the file's text, exactly as supplied...
     *     </file-0123456789abcdef0123456789abcdef>
     *
     * The uri, the type and the text are chosen by whoever supplied the file. What holds for the returned text, after
     * NFKC and case folding: the frame's digest occurs exactly twice -- in the opening tag and in the closing tag,
     * which is the final line -- and `file-` followed by 32 hex digits occurs nowhere else; otherwise this throws
     * `InvalidArgumentException`. The header is one line naming exactly the supplied uri and type. The text is carried
     * RAW -- not escaped -- so a model can quote and edit it byte for byte. Across a whole prompt, prepare() holds the
     * same over all the text it sends. The bytes are identical to the TypeScript reference's `fileAsText`.
     *
     * - `H` is {@see self::fileFrameTag()}: 32 lowercase hex digits of SHA-256 over the uri, the type and the text. A
     *   text cannot contain its own digest without a SHA-256 fixed point, so no list of lookalike characters is needed.
     * - Header attributes: printable ASCII is kept except `"` `&` `<` `>`, which become `&quot;` `&amp;` `&lt;`
     *   `&gt;`; EVERY other code point becomes `&#xHEX;`, uppercase hex without leading zeros. A `mimeType` that is
     *   not a string is left out, as an absent one is.
     * - The reference first turns unpaired surrogates into U+FFFD. A PHP string cannot hold one: JSON decoding has
     *   already made each U+FFFD. Bytes that are not valid UTF-8 are refused with `InvalidArgumentException`.
     */
    public static function fileAsText(\stdClass $resource): string
    {
        [$uri, $mime, $text] = self::fileFields($resource);
        $tag = self::tagFor($uri, $mime, $text);
        $framed = self::frame($uri, $mime, $text, $tag);
        $digest = substr($tag, 5);
        if (self::frameProblem(self::fold($framed), [$digest => 1], [$digest => 1]) !== null) {
            throw new \InvalidArgumentException('a text file cannot be framed: its text contains a file frame tag');
        }

        return $framed;
    }

    private static function frame(string $uri, ?string $mime, string $text, string $tag): string
    {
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

        return 'file-'.substr($digest, 0, 32);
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
