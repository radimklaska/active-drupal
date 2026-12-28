import { expect, test } from '@playwright/test';

// These tests fit any Drupal site and say little about yours. Automatic updates
// therefore stay inactive while this file is the only one: put tests for what
// visitors and editors of your site must be able to do in files next to it.
// Tests added to this file do not count.

test('the front page works', async ({ page }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  const response = await page.goto('/');

  expect(response?.status()).toBe(200);
  await expect(page.getByRole('main')).toBeVisible();
  await expect(page.getByText('The website encountered an unexpected error')).toHaveCount(0);
  expect(errors).toEqual([]);
});

test('an administrator can sign in', async ({ page }) => {
  const password = process.env.DRUPAL_ADMIN_PASSWORD;
  test.skip(!password, 'Set DRUPAL_ADMIN_PASSWORD to run this test.');

  await page.goto('/user/login');
  await page.locator('#edit-name').fill(process.env.DRUPAL_ADMIN_USER ?? 'admin');
  await page.locator('#edit-pass').fill(password!);
  await page.locator('#user-login-form #edit-submit').click();

  await expect(page).not.toHaveURL(/\/user\/login/);
  const response = await page.goto('/admin/reports/status');
  expect(response?.status()).toBe(200);
});
