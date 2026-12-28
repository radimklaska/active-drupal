import { existsSync } from 'node:fs';
import { expect, test, type Page, type Response } from '@playwright/test';
import { address, plan, signIn } from '../plan.ts';

// Not in playwright.config.ts: Playwright copies the configuration into its results.
test.use({ httpCredentials: async ({}, use) => use(signIn) });

/** A file name for a path. The position keeps "/a-b" and "/a/b" apart. */
function pictureName(path: string, position: number): string {
  const words = path.replace(/[^A-Za-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);
  return `${position + 1}-${words || 'home'}.png`;
}

/** Right after a deploy the first request can be slow or fail. */
async function open(page: Page, path: string): Promise<Response | null> {
  let response: Response | null = null;
  for (let attempt = 1; attempt <= 3; attempt++) {
    response = await page.goto(path, { waitUntil: 'load', timeout: 25_000 }).catch(() => null);
    if (response !== null && response.status() < 500) {
      break;
    }
    await page.waitForTimeout(2_000);
  }
  return response;
}

/** Uploaded images that a copy of the site does not have come from production. */
async function borrowImages(page: Page): Promise<void> {
  const production = plan.production_url;
  if (!production || address === production) {
    return;
  }
  const origin = new URL(address).origin;
  await page.route((url) => url.origin === origin && /^\/sites\/[^/]+\/files\//.test(url.pathname), async (route) => {
    // The site makes its style sheets and scripts itself.
    if (route.request().resourceType() !== 'image') {
      return route.continue();
    }
    const own = await route.fetch().catch(() => null);
    if (own === null || own.ok()) {
      return route.continue();
    }
    const { pathname, search } = new URL(route.request().url());
    // A request of its own, not the page's: that one can carry the password of the environment.
    const borrowed = await page.context().request.get(production + pathname + search).catch(() => null);
    if (borrowed === null || !borrowed.ok()) {
      return route.continue();
    }
    return route.fulfill({ contentType: borrowed.headers()['content-type'], body: await borrowed.body() });
  });
}

/** Images that load late, fonts, and scripts that move things around. */
async function settle(page: Page): Promise<void> {
  await page.evaluate(async () => {
    for (let y = 0; y < document.documentElement.scrollHeight && y < 30_000; y += window.innerHeight) {
      window.scrollTo(0, y);
      await new Promise((resolve) => setTimeout(resolve, 50));
    }
    window.scrollTo(0, 0);
    await document.fonts.ready;
    const waiting = [...document.images].filter((image) => !image.complete && image.getClientRects().length > 0);
    await Promise.race([
      Promise.all(waiting.map((image) => new Promise((resolve) => {
        image.addEventListener('load', resolve, { once: true });
        image.addEventListener('error', resolve, { once: true });
      }))),
      new Promise((resolve) => setTimeout(resolve, 10_000)),
    ]);
  });
}

for (const [position, path] of plan.visual.paths.entries()) {
  test(`${path} looks the same`, async ({ page }, testInfo) => {
    const picture = pictureName(path, position);
    const takingPictures = testInfo.config.updateSnapshots === 'all';
    test.skip(!takingPictures && !existsSync(testInfo.snapshotPath(picture, { kind: 'screenshot' })),
      'There is no earlier picture of this page, for example because it is new.');

    await borrowImages(page);
    const status = (await open(page, path))?.status() ?? 0;
    test.skip(takingPictures && status !== 200, `The page answers with ${status || 'nothing'}, so there is no picture of it.`);
    expect(status, 'The page was there before.').toBe(200);

    await settle(page);
    await expect(page).toHaveScreenshot(picture, { fullPage: true });
  });
}
