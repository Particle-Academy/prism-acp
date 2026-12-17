<?php

declare(strict_types=1);

/*
 * Run by PromptFileFrameTest in a fresh PHP process started with pcre.jit=0 and pcre.backtrack_limit=1, so no
 * pattern is already compiled or JIT-cached. Prints, as JSON, what each prompt gave: the refusal message, or "sent".
 */

use Prism\Acp\Claude\ClaudeDriver;
use Prism\Acp\Prompt\PromptRefused;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$prompts = [
    [(object) ['type' => 'text', 'text' => 'plain ascii text']],
    [(object) ['type' => 'text', 'text' => "caf\u{E9} \u{0378}"]],
    [(object) ['type' => 'resource', 'resource' => (object) ['uri' => 'file:///a.md', 'text' => "x \u{E9}"]]],
];
$results = [];
foreach ($prompts as $prompt) {
    try {
        ClaudeDriver::promptLine($prompt);
        $results[] = 'sent';
    } catch (PromptRefused $e) {
        $results[] = $e->getMessage();
    }
}
echo json_encode([
    'jit' => ini_get('pcre.jit'),
    'limit' => ini_get('pcre.backtrack_limit'),
    'results' => $results,
]);
