# Reference review through 0.50.0

The executed golden baseline stays at 0.25.1. This review classifies the contracts added by TypeScript release 0.50.0.
It does not claim that PHP implements the latest TypeScript release. Earlier releases are in the
[review through 0.49.0](reference-review-0.49.0.md).

The rows were classified by reading the TypeScript diff between `v0.49.0` and `v0.50.0` and the PHP source. The release
adds three contracts. All three apply to the port and are present, built in the same pass and pinned by shared vectors.

| TS release | Contract | PHP classification | Evidence / gap |
| --- | --- | --- | --- |
| [0.50.0](https://github.com/Particle-Academy/prism-acp-ts/releases/tag/v0.50.0) | Embedded text files are framed as `<file-H uri mimeType>` with the text carried raw, H being 32 hex digits of SHA-256 over the length-prefixed uri, type and text; a prompt holding a frame tag of one of its own files is refused | Applies and present | prism-acp#38; shared byte vectors `file-frame-vectors.json` |
| [0.50.0](https://github.com/Particle-Academy/prism-acp-ts/releases/tag/v0.50.0) | A prompt refusal quotes at most 64 code points of a block's type or mimeType; file-and-hex text is checked only when the prompt frames a file | Applies and present | prism-acp#39 |
| [0.50.0](https://github.com/Particle-Academy/prism-acp-ts/releases/tag/v0.50.0) | A file over the text cap is refused before it is copied or framed | Applies and present | prism-acp#40 |

Changes outside `src/` in this release are TypeScript tests, fixtures, the lockfile, the README lead and the
signing-bundle hash chain. They are not applicable.

The probe is a conservative surface check, so a surface addition forces another review. It is not behavioural
conformance. Advancing the reviewed version never advances the golden baseline, source pin or fixtures. No provider,
model call or credential is used.
