// MAGI final movie renderer (Remotion).
// Usage: node render.mjs <jobDir>
// jobDir/props.json  : MagiMovieProps (cut.src = "<jobId>/cutN.ext")
// jobDir/cuts/*      : cut images, copied into the shared bundle dir
// jobDir/status.json : updated here {state, progress, error, file, ...}
// jobDir/output.mp4  : rendered movie
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {bundle} from '@remotion/bundler';
import {renderMedia, selectComposition} from '@remotion/renderer';

const here = path.dirname(fileURLToPath(import.meta.url));
const jobDir = process.argv[2];
if (!jobDir) { console.error('usage: render.mjs <jobDir>'); process.exit(2); }
const jobId = path.basename(jobDir);
const statusPath = path.join(jobDir, 'status.json');
const readStatus = () => { try { return JSON.parse(fs.readFileSync(statusPath, 'utf8')); } catch { return {}; } };
const writeStatus = (patch) => {
  const next = {...readStatus(), ...patch, updated_at: new Date().toISOString()};
  const tmp = statusPath + '.tmp';
  fs.writeFileSync(tmp, JSON.stringify(next));
  fs.renameSync(tmp, statusPath);
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function ensureBundle() {
  const bundleDir = process.env.MAGI_REMOTION_BUNDLE || path.join(path.dirname(jobDir), '.bundle');
  const srcHash = crypto.createHash('sha256');
  for (const f of ['src/index.ts', 'src/Root.tsx', 'src/MagiMovie.tsx', 'package.json']) {
    srcHash.update(fs.readFileSync(path.join(here, f)));
  }
  const hash = srcHash.digest('hex');
  const hashFile = path.join(bundleDir, '.srchash');
  const fresh = () => fs.existsSync(path.join(bundleDir, 'index.html')) &&
    fs.existsSync(hashFile) && fs.readFileSync(hashFile, 'utf8') === hash;
  if (fresh()) return bundleDir;
  // Serialize bundling across concurrent renders with a mkdir lock.
  const lockDir = bundleDir + '.lock';
  let locked = false;
  for (let i = 0; i < 600; i++) {
    try { fs.mkdirSync(lockDir, {recursive: false}); locked = true; break; }
    catch { if (fresh()) return bundleDir; await sleep(1000); }
  }
  if (!locked) throw new Error('Remotion bundle lock timeout');
  try {
    if (fresh()) return bundleDir;
    fs.rmSync(bundleDir, {recursive: true, force: true});
    await bundle({entryPoint: path.join(here, 'src/index.ts'), publicDir: path.join(here, 'public'), outDir: bundleDir});
    fs.writeFileSync(hashFile, hash);
    return bundleDir;
  } finally {
    fs.rmSync(lockDir, {recursive: true, force: true});
  }
}

try {
  const props = JSON.parse(fs.readFileSync(path.join(jobDir, 'props.json'), 'utf8'));
  writeStatus({state: 'bundling', progress: 0, error: ''});
  const serveUrl = await ensureBundle();
  // staticFile() resolves against the bundle root: drop this job's cut
  // images under <bundle>/<jobId>/ so props src "<jobId>/cutN.ext" works.
  const cutsSrc = path.join(jobDir, 'cuts');
  const cutsDst = path.join(serveUrl, 'public', jobId);
  fs.rmSync(cutsDst, {recursive: true, force: true});
  if (fs.existsSync(cutsSrc)) fs.cpSync(cutsSrc, cutsDst, {recursive: true});
  // BGM audio (props.bgm = "<jobId>/audio/bgm.<ext>") rides along in the
  // same per-job public dir; the cutsDst cleanup below removes it too.
  const audioSrc = path.join(jobDir, 'audio');
  if (fs.existsSync(audioSrc)) fs.cpSync(audioSrc, path.join(cutsDst, 'audio'), {recursive: true});
  const browserExecutable = process.env.MAGI_CHROME || (fs.existsSync('/usr/bin/google-chrome') ? '/usr/bin/google-chrome' : null);
  const chromiumOptions = {flags: {'no-sandbox': true, 'disable-dev-shm-usage': true, 'disable-gpu': true}};
  writeStatus({state: 'rendering', progress: 0});
  try {
  const composition = await selectComposition({serveUrl, id: 'MagiMovie', inputProps: props, browserExecutable, chromiumOptions});
  let lastPct = -1;
  await renderMedia({
    composition,
    serveUrl,
    codec: 'h264',
    outputLocation: path.join(jobDir, 'output.mp4'),
    inputProps: props,
    browserExecutable,
    chromiumOptions,
    concurrency: 4,
    overwrite: true,
    onProgress: ({progress}) => {
      const pct = Math.round(progress * 100);
      if (pct !== lastPct) { lastPct = pct; writeStatus({state: 'rendering', progress: pct}); }
    },
  });
  } finally {
    fs.rmSync(cutsDst, {recursive: true, force: true});
  }
  const size = fs.statSync(path.join(jobDir, 'output.mp4')).size;
  writeStatus({state: 'done', progress: 100, file: 'output.mp4', size});
  console.log('done', size);
} catch (e) {
  writeStatus({state: 'error', error: String(e && e.message ? e.message : e).slice(0, 500)});
  console.error(e);
  process.exit(1);
}
