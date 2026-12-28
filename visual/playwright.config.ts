import { mkdirSync, writeFileSync } from 'node:fs';
import { defineConfig, devices } from '@playwright/test';
import { address, output, pictures, plan } from './plan.ts';

/**
 * Takes pictures of the pages in "visual.paths" and compares them with earlier
 * ones. scripts/runner-visual.sh runs it: once with --update-snapshots=all to
 * take the "before" pictures, once without to compare.
 */

// Parts that differ between any two environments are taken off the page.
const style = `${output}/ignore.css`;
mkdirSync(output, { recursive: true });
writeFileSync(style, plan.visual.ignore.map((selector) => `${selector} { display: none !important; }\n`).join(''));

export default defineConfig({
  testDir: './specs',
  outputDir: `${output}/results`,
  snapshotPathTemplate: `${pictures}/{projectName}/{arg}{ext}`,
  forbidOnly: true,
  // On GitHub, Playwright would copy the commit, its author and the pull request's diff into the report.
  captureGitInfo: { commit: false, diff: false },
  // One page after the other: shared hosting turns requests away when many arrive at once.
  workers: 1,
  timeout: 180_000,
  reporter: [
    ['list'],
    ['json', { outputFile: `${output}/result.json` }],
    ['html', { outputFolder: `${output}/report`, open: 'never' }],
  ],
  expect: {
    toHaveScreenshot: {
      timeout: 20_000,
      animations: 'disabled',
      caret: 'hide',
      stylePath: style,
      maxDiffPixels: plan.visual.max_diff_pixels,
    },
  },
  use: {
    baseURL: address,
    // The same wherever the pictures are taken.
    locale: 'en-US',
    timezoneId: 'UTC',
    colorScheme: 'light',
    reducedMotion: 'reduce',
    // The report may be public, and a trace would hold the password of the environment.
    trace: 'off',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } } },
    { name: 'phone', use: { ...devices['Desktop Chrome'], viewport: { width: 390, height: 844 } } },
  ],
});
