import { expect } from '@playwright/test';

export function monitorErrors(page, options = {}) {
  const allowedStatuses = options.allowedStatuses || [];
  const errors = [];

  page.on('pageerror', (err) => {
    errors.push(`PageError: ${err.message}`);
  });

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      const text = msg.text();
      if (text.includes('Clerk') || text.includes('clerk')) {
        return;
      }
      for (const status of allowedStatuses) {
        if (text.includes(String(status)) && (text.includes('Failed to load resource') || text.includes('the server responded with a status of'))) {
          return;
        }
      }
      errors.push(`ConsoleError: ${text}`);
    }
  });

  return {
    assertZeroErrors() {
      expect(errors, `Expected 0 console/page errors, got:\n${errors.join('\n')}`).toEqual([]);
    },
    getErrors() {
      return errors;
    },
  };
}

export async function assertNoStalled(page) {
  const bodyText = await page.locator('body').innerText();
  expect(bodyText.toLowerCase()).not.toContain('stalled');
}
