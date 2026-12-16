<?php

declare(strict_types=1);

namespace Prism\Acp\Prompt;

/**
 * One block as a driver sends it, built from a single read of the block's fields (see Prompt::prepare). `type` is
 * `text`, `image`, `file` (a text file, already framed: `text` holds the frame and `tag` its tag) or `binary-file`.
 * `index` is the block's position in the prompt.
 */
final class PreparedBlock
{
    public function __construct(
        public readonly string $type,
        public readonly int $index,
        public readonly string $text = '',
        public readonly ?string $mimeType = null,
        public readonly string $data = '',
        public readonly string $tag = '',
        public readonly string $uri = '',
    ) {}
}
