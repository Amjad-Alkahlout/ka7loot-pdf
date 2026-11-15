import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

export function getPdfPageCount(pdfPath) {
  try {
    const out = execSync(`pdfinfo "${pdfPath}"`, { encoding: 'utf8' });
    const match = out.match(/Pages:\s+(\d+)/);
    if (match) return parseInt(match[1], 10);
  } catch (e) {}

  const buffer = fs.readFileSync(pdfPath);
  const text = buffer.toString('latin1');
  const pageMatches = text.match(/\/Type\s*\/Page\b/g);
  return pageMatches ? pageMatches.length : 0;
}

export function renderPdfPagesWithPdftoppm(pdfPath, outDir) {
  const prefix = path.join(outDir, 'page');
  execSync(`pdftoppm -png "${pdfPath}" "${prefix}"`);
  const pngs = fs.readdirSync(outDir)
    .filter((f) => f.startsWith('page-') && f.endsWith('.png'))
    .sort();

  return pngs.map((f) => {
    const filePath = path.join(outDir, f);
    const hash = crypto.createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
    return { file: f, hash, path: filePath };
  });
}

export async function downloadResultPdf(page, outDir) {
  const downloadPromise = page.waitForEvent('download', { timeout: 30000 });
  await page.locator('a[href*="/download/"]').first().click();
  const download = await downloadPromise;
  const targetPath = path.join(outDir, download.suggestedFilename() || 'result.pdf');
  await download.saveAs(targetPath);
  return targetPath;
}
