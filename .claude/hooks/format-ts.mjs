// SPDX-License-Identifier: MIT
// PostToolUse hook: run prettier on a .ts file under mcp-server/src/ after Claude edits it.
// Never blocks: a missing prettier (no npm ci yet) or a syntax error is left to the checks.
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';

const root = process.env.CLAUDE_PROJECT_DIR || process.cwd();
let file;
try {
  file = JSON.parse(readFileSync(0, 'utf8'))?.tool_input?.file_path;
} catch {
  process.exit(0);
}
if (typeof file !== 'string') process.exit(0);

const rel = relative(root, file).split(sep).join('/');
if (!/^mcp-server\/src\/.+\.ts$/.test(rel)) process.exit(0);

const mcp = join(root, 'mcp-server');
const prettier = join(mcp, 'node_modules', '.bin', 'prettier');
if (!existsSync(prettier)) process.exit(0);

try {
  execFileSync(prettier, ['--write', '--log-level', 'warn', file], { cwd: mcp, stdio: 'ignore' });
} catch {
  // Unparseable mid-edit; lint and prettier --check report it later.
}
