# Reference review through 0.49.0

The executed golden baseline stays at 0.25.1. This review classifies the contracts added by TypeScript release 0.49.0.
It does not claim that PHP implements the latest TypeScript release. Earlier releases are in the
[review through 0.48.0](reference-review-0.48.0.md).

The row was classified by reading the TypeScript diff between `v0.48.0` and `v0.49.0` and the PHP source. The release
adds one contract. It applies to the port and is recorded as a gap.

| TS release | Contract | PHP classification | Evidence / gap |
| --- | --- | --- | --- |
| [0.49.0](https://github.com/Particle-Academy/prism-acp-ts/releases/tag/v0.49.0) | `claudeAccountRateLimits`: `claudeAccounts.readRateLimits(configDir)` reads one Claude account's limit windows with no session and no turn, through the CLI's own `get_usage` control request. It returns the shared `RateLimitReading` with the new optional `window.scope.model` and `reasonCode`, parsed by `claudeUsageRateLimitReading`, never throws, and is cached per binary and directory under a timeout | Applies and missing | PHP has no `ClaudeAccounts` surface and no `get_usage` read (surface probe), and no provider-neutral reading to extend (G-373); G-394 |

Changes outside `src/` in this release are TypeScript tests, test fixtures moved off retired `*-4-*` model ids (G-369),
the publish workflow and signing-bundle tooling. They are not applicable.

The probe is a conservative surface check, so a surface addition forces another review. It is not behavioural
conformance. Advancing the reviewed version never advances the golden baseline, source pin or fixtures. No provider,
model call or credential is used.
