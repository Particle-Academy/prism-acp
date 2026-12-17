<?php

declare(strict_types=1);

/*
 * Test-only. Prompt draws each frame key with an unqualified random_bytes(32), which PHP resolves in the
 * Prism\Acp\Prompt namespace first. This file is loaded through autoload-dev "files", so it exists only in this
 * package's own test runs, never in an installed copy, and it is loaded before any Prompt call.
 */

namespace Tests\Support {
    /**
     * The frame key the tests pin. `fixed` null means the package's real CSPRNG; every key drawn is recorded, so a test
     * can check that none of it reaches the output.
     */
    final class FrameKey
    {
        public static ?string $fixed = null;

        /** @var list<string> */
        public static array $drawn = [];
    }
}

namespace Prism\Acp\Prompt {
    use Tests\Support\FrameKey;

    function random_bytes(int $length): string
    {
        $key = FrameKey::$fixed ?? \random_bytes(max(1, $length));
        FrameKey::$drawn[] = $key;

        return $key;
    }
}
