<?php

declare(strict_types=1);

/*
 * Run by PromptFileFrameTest in a fresh PHP process started with pcre.jit=0 and pcre.backtrack_limit=1, so no
 * pattern is already compiled or JIT-cached. Each prompt is chosen so that a different PCRE call is the first to
 * fail on it. Prints, as JSON, what each prompt gave: "sent", or the class and message of what was thrown.
 */

use Prism\Acp\Claude\ClaudeDriver;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$text = static fn (string $t): stdClass => (object) ['type' => 'text', 'text' => $t];
$file = static fn (string $uri, string $t): stdClass => (object) ['type' => 'resource', 'resource' => (object) ['uri' => $uri, 'text' => $t]];
$prompts = [
    // Only the replacement that strips everything but letters and digits has matches to make.
    'strip' => [$text('plain ascii text')],
    // Nothing unassigned, so the unassigned check matches nothing; the projection's first call has a match to make.
    'project, text block' => [$text("caf\u{E9}")],
    'project, text file' => [$file('file:///a.md', "x \u{E9}")],
    // The unassigned check has a match to make.
    'unassigned' => [$text("a \u{0378} b")],
    // The header escape has a match to make, before anything else reads the file.
    'header' => [$file('file:///a "b".md', 'x')],
];
$results = [];
foreach ($prompts as $name => $prompt) {
    try {
        ClaudeDriver::promptLine($prompt);
        $results[$name] = 'sent';
    } catch (Throwable $e) {
        $results[$name] = $e::class.': '.$e->getMessage();
    }
}
echo json_encode([
    'jit' => ini_get('pcre.jit'),
    'limit' => ini_get('pcre.backtrack_limit'),
    'results' => $results,
]);
