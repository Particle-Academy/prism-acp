<?php

declare(strict_types=1);

namespace Prism\Acp\Prompt;

/**
 * One block as a driver sends it, built from a single read of the block's fields (see Prompt::prepare). `type` is
 * `text`, `image`, `file` (a text file, already framed: `text` holds the frame and `tag` its tag) or `binary-file`.
 * `index` is the block's position in the prompt.
 */
final readonly class PreparedBlock
{
    public function __construct(
        public string $type,
        public int $index,
        public string $text = '',
        public ?string $mimeType = null,
        public string $data = '',
        public string $tag = '',
        public string $uri = '',
    ) {}
}
