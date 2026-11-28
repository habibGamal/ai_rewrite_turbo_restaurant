// Teaches @e2e-dev/acp 0.1.4 to recognise agy's calls of the e2e step tools.
//
// e2e only lets the agent act through its own step tools (an MCP server named `e2e_step`),
// and stops a step when the agent runs any other tool. @e2e-dev/acp knows how the Claude
// and Codex adapters label an MCP call, but agy labels it differently: it sets the call's
// `name` to `mcp_<server>_<tool>` (for example `mcp_e2e_step_tap`), with no `_meta`, and
// runs it without asking. Without this patch every agy step fails with
// "The agent ran a tool of its own without asking (Run mcp_e2e_step_tap)".
//
// `name` is filled in by agy itself, not by text the model writes, so it is as safe to trust
// as Claude Code's `_meta.claudeCode.toolName`. Runs on `npm install` (postinstall); safe to
// run twice. Remove it once @e2e-dev/acp handles agy.
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const file = fileURLToPath(new URL('../node_modules/@e2e-dev/acp/dist/session.js', import.meta.url));
if (!existsSync(file)) process.exit(0);

const marker = '// e2e-agy-patch';
let source = readFileSync(file, 'utf8');
if (source.includes(marker)) process.exit(0);

const anchor = "    if (meta.is_mcp_tool_call === true || requestMeta?.['is_mcp_tool_approval'] === true)";
if (!source.includes(anchor)) {
  console.error('[e2e] patch-acp-agy: @e2e-dev/acp changed; check whether it handles agy now and update e2e/scripts/patch-acp-agy.mjs');
  process.exit(1);
}

// agy also saves each screenshot a step tool returns as a file in its own session folder
// ("Resource offloaded to file:///.../.gemini/antigravity-cli/brain/<session>/.system_generated/steps/<n>/media_<m>.png")
// and a long text result as .../steps/<n>/output.txt, then opens that file with its read_file
// tool, without asking. That only re-reads what e2e itself sent, so a read_file of exactly
// such a path is allowed too; any other read (the repo, the app's files) still stops the step.
const patch = `    ${marker}: agy names an MCP call mcp_<server>_<tool> in the call's own \`name\` field.
    const agyPrefix = \`mcp_\${MCP_SERVER_NAME}_\`;
    if (typeof toolCall.name === 'string' && toolCall.name.startsWith(agyPrefix))
        return ours.has(toolCall.name.slice(agyPrefix.length));
    if (toolCall.name === 'read_file' && toolCall.kind === 'read') {
        const agyPath = toolCall.rawInput?.Path ?? toolCall.rawInput?.path;
        return typeof agyPath === 'string'
            && /[\\\\/]\\.gemini[\\\\/]antigravity-cli[\\\\/]brain[\\\\/][0-9a-f-]+[\\\\/]\\.system_generated[\\\\/]steps[\\\\/]\\d+[\\\\/](media_\\d+\\.(png|jpe?g|webp)|output\\.txt)$/i.test(agyPath)
            && Object.keys(toolCall.rawInput).length === 1;
    }
`;
source = source.replace(anchor, patch + anchor);
writeFileSync(file, source);
console.log('[e2e] patched @e2e-dev/acp to recognise agy step-tool calls');
