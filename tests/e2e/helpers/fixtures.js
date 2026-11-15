import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';

const createdFiles = new Set();

export function createTempFile(name, content) {
  const p = path.join(os.tmpdir(), name);
  fs.writeFileSync(p, content);
  createdFiles.add(p);
  return p;
}

export function cleanupTempFiles() {
  for (const p of createdFiles) {
    if (fs.existsSync(p)) {
      try {
        fs.unlinkSync(p);
      } catch (e) {}
    }
  }
  createdFiles.clear();
}

export function getSamplePdf(name = 'sample.pdf') {
  const pdfContent = '%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\nxref\n0 4\n0000000000 65535 f \n0000000010 00000 n \n0000000060 00000 n \n0000000117 00000 n \ntrailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n190\n%%EOF\n';
  return createTempFile(name, pdfContent);
}

export function getSampleHeic(name = 'sample.heic') {
  const fixtureDir = process.env.HEIC_REAL_FIXTURE_DIR || 'C:\\heic-fixtures';
  if (fs.existsSync(fixtureDir)) {
    const files = fs.readdirSync(fixtureDir).filter((f) => f.toUpperCase().endsWith('.HEIC'));
    if (files.length > 0) {
      const src = path.join(fixtureDir, files[0]);
      const dest = path.join(os.tmpdir(), name);
      fs.copyFileSync(src, dest);
      createdFiles.add(dest);
      return dest;
    }
  }

  // Fallback synthetic HEIC payload
  const ftyp = Buffer.alloc(24);
  ftyp.writeUInt32BE(24, 0);
  ftyp.write('ftyp', 4, 4, 'ascii');
  ftyp.write('heic', 8, 4, 'ascii');
  ftyp.writeUInt32BE(0, 12);
  ftyp.write('mif1', 16, 4, 'ascii');
  ftyp.write('heic', 20, 4, 'ascii');
  const body = Buffer.alloc(1024, 0xaa);
  return createTempFile(name, Buffer.concat([ftyp, body]));
}

export function getOversizePdf(name = 'oversize.pdf') {
  // 60 MB PDF (exceeds 50MB limit)
  const header = Buffer.from('%PDF-1.4\n');
  const padding = Buffer.alloc(60 * 1024 * 1024, 0x20);
  const footer = Buffer.from('\n%%EOF\n');
  return createTempFile(name, Buffer.concat([header, padding, footer]));
}

export function getInvalidExtensionFile(name = 'dangerous.exe') {
  return createTempFile(name, 'MZ not an allowed format');
}

export function getEmptyFile(name = 'empty.pdf') {
  return createTempFile(name, Buffer.alloc(0));
}

export function getRealHeicFiles(count, prefix = 'real') {
  const fixtureDir = process.env.HEIC_REAL_FIXTURE_DIR || 'C:\\heic-fixtures';
  if (!fs.existsSync(fixtureDir)) {
    throw new Error(`Real fixture directory not found: ${fixtureDir}`);
  }
  const realFiles = fs.readdirSync(fixtureDir).filter((f) => f.toUpperCase().endsWith('.HEIC'));
  if (realFiles.length === 0) {
    throw new Error(`No .HEIC files in fixture directory: ${fixtureDir}`);
  }

  const result = [];
  for (let i = 0; i < count; i++) {
    const srcName = realFiles[i % realFiles.length];
    const srcPath = path.join(fixtureDir, srcName);
    const destName = `${prefix}_${String(i + 1).padStart(3, '0')}.heic`;
    const destPath = path.join(os.tmpdir(), destName);
    fs.copyFileSync(srcPath, destPath);
    createdFiles.add(destPath);
    result.push(destPath);
  }
  return result;
}

export function createSyntheticPdf(name, sizeBytes) {
  const header = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\n');
  const footer = Buffer.from('\nxref\n0 4\n0000000000 65535 f \n0000000010 00000 n \n0000000060 00000 n \n0000000117 00000 n \ntrailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n190\n%%EOF\n');
  const overhead = header.length + footer.length;
  const paddingSize = Math.max(0, sizeBytes - overhead);
  const padding = Buffer.alloc(paddingSize, 0x20); // space padding
  return createTempFile(name, Buffer.concat([header, padding, footer]));
}
