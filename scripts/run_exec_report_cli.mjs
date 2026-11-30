import fs from 'fs';
import { generateExecutiveReport } from '../report_generator_service.js';

function parseArgs(argv) {
  const out = {};
  for (let i = 2; i < argv.length; i++) {
    const a = argv[i];
    if (a.startsWith('--')) {
      const eq = a.indexOf('=');
      if (eq > 0) {
        out[a.slice(2, eq)] = a.slice(eq + 1);
      } else if (i + 1 < argv.length) {
        out[a.slice(2)] = argv[++i];
      }
    }
  }
  return out;
}

(async () => {
  const args = parseArgs(process.argv);
  let sections = {};
  if (args.sections) {
    try { sections = JSON.parse(args.sections); } catch (_) {}
  }
  const report = await generateExecutiveReport({
    period: args.period || 'daily',
    targetDate: args.targetDate || null,
    startDate: args.startDate || null,
    endDate: args.endDate || null,
    sections,
    format: (args.format || 'docx').toLowerCase() === 'pdf' ? 'pdf' : 'docx'
  });
  if (!args.out) {
    throw new Error('Missing --out file path');
  }
  fs.writeFileSync(args.out, report.buffer);
  process.stdout.write(JSON.stringify({
    ok: true,
    filename: report.filename,
    contentType: report.contentType,
    bytes: report.buffer.length
  }) + '\n');
  process.exit(0);
})().catch(err => {
  process.stderr.write(String(err && err.stack ? err.stack : err) + '\n');
  process.exit(1);
});
