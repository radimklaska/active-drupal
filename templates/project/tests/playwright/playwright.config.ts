import { defineConfig, devices } from '@playwright/test';

/**
 * BASE_URL is the site to test. The checks on GitHub set it to a copy of the
 * site that is installed for the tests, together with DRUPAL_ADMIN_USER and
 * DRUPAL_ADMIN_PASSWORD. Tests may create and delete content there.
 */
export default defineConfig({
  testDir: './specs',
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  workers: process.env.CI ? 2 : undefined,
  reporter: process.env.CI ? [['github'], ['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: process.env.BASE_URL ?? 'https://__PROJECT__.ddev.site',
    ignoreHTTPSErrors: !process.env.BASE_URL,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
