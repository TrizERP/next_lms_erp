// Type-checks the named Next.js files with the frontend's own TypeScript and tsconfig, and prints only THEIR problems as JSON.
// Usage (cwd = the frontend folder): node ts-check.cjs [--overlay=DIR] app/some/page.tsx ...
// With --overlay, the named files are read from DIR (a sandbox copy of the frontend) instead of from the frontend folder, so a change can
// be checked against the real application BEFORE it is written into it.
// Only the named files are root files, so it reads just what they import (seconds, not a whole-project build); errors that live in
// other files were there before this change and are not reported.
const path = require('path');
const root = process.cwd();
let ts;
try { ts = require(path.join(root, 'node_modules', 'typescript')); } catch (e) { console.log(JSON.stringify({ status: 'skipped', reason: 'TypeScript is not installed in the frontend folder.', problems: [] })); process.exit(0); }
const fs = require('fs');
const args = process.argv.slice(2);
const overlayArg = args.find((a) => a.startsWith('--overlay='));
const overlay = overlayArg ? path.resolve(overlayArg.slice('--overlay='.length)) : null;
const files = args.filter((a) => !a.startsWith('--')).map((f) => path.resolve(root, f));
const overlaid = new Map();
if (overlay) for (const f of files) { const o = path.join(overlay, path.relative(root, f)); if (fs.existsSync(o)) overlaid.set(path.normalize(f), fs.readFileSync(o, 'utf8')); }
const cfgPath = ts.findConfigFile(root, ts.sys.fileExists, 'tsconfig.json');
if (!cfgPath) { console.log(JSON.stringify({ status: 'skipped', reason: 'No tsconfig.json in the frontend folder.', problems: [] })); process.exit(0); }
const raw = ts.readConfigFile(cfgPath, ts.sys.readFile);
const parsed = ts.parseJsonConfigFileContent(raw.config, ts.sys, path.dirname(cfgPath));
const ambient = parsed.fileNames.filter((f) => f.endsWith('.d.ts') && !f.includes('node_modules'));
const options = { ...parsed.options, noEmit: true, incremental: false, composite: false };
const host = ts.createCompilerHost(options);
const readOriginal = host.readFile.bind(host);
const fileExistsOriginal = host.fileExists.bind(host);
const sourceOriginal = host.getSourceFile.bind(host);
host.readFile = (f) => (overlaid.has(path.normalize(f)) ? overlaid.get(path.normalize(f)) : readOriginal(f));
host.fileExists = (f) => overlaid.has(path.normalize(f)) || fileExistsOriginal(f);
host.getSourceFile = (f, lang, onError, shouldCreate) => (overlaid.has(path.normalize(f)) ? ts.createSourceFile(f, overlaid.get(path.normalize(f)), lang) : sourceOriginal(f, lang, onError, shouldCreate));
const program = ts.createProgram({ rootNames: [...new Set([...files, ...ambient])], options, host });
const problems = [];
for (const file of files) {
  const sf = program.getSourceFile(file);
  if (!sf) continue;
  for (const d of [...program.getSyntacticDiagnostics(sf), ...program.getSemanticDiagnostics(sf)]) {
    const pos = d.file && d.start !== undefined ? d.file.getLineAndCharacterOfPosition(d.start) : { line: 0 };
    problems.push({ file: path.relative(root, file).split(path.sep).join('/'), line: pos.line + 1, message: ts.flattenDiagnosticMessageText(d.messageText, ' ').slice(0, 300) });
  }
}
console.log(JSON.stringify({ status: problems.length ? 'failed' : 'passed', reason: null, problems }));
