import { existsSync } from 'node:fs';
import { expect, test, type Page, type Request, type Response } from '@playwright/test';
import { address, plan, signIn } from '../plan.ts';

// Not in playwright.config.ts: Playwright copies the configuration into its results.
test.use({ httpCredentials: async ({}, use) => use(signIn) });

/** A file name for a path. The position keeps "/a-b" and "/a/b" apart. */
function pictureName(path: string, position: number): string {
  const words = path.replace(/[^A-Za-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);
  return `${position + 1}-${words || 'home'}.png`;
}

interface Visit {
  status: number;
  /** What the page needed and the server did not deliver. */
  missing: string[];
}

/** An answer that can be another one in a moment: too many requests, or a server that is busy. */
function passing(status: number): boolean {
  return status === 429 || status >= 500;
}

/**
 * Opens a page together with its style sheets, scripts and images. Shared
 * hosting turns requests away when many arrive at once, and a page without its
 * style sheets looks like nothing visitors see. So wait and try again.
 */
async function open(page: Page, path: string): Promise<Visit> {
  const origin = new URL(address).origin;
  let visit: Visit = { status: 0, missing: [] };
  for (const pause of [3_000, 8_000, 15_000, 0]) {
    const missing: string[] = [];
    // A style sheet that answers with an error counts as failed as well. Its status decides.
    const withAnswer = new Set<Request>();
    const answered = (response: Response) => {
      withAnswer.add(response.request());
      if (passing(response.status()) && new URL(response.url()).origin === origin) {
        missing.push(`${response.status()} ${new URL(response.url()).pathname}`);
      }
    };
    const failed = (request: Request) => {
      if (!withAnswer.has(request) && new URL(request.url()).origin === origin) {
        missing.push(`${request.failure()?.errorText ?? 'no answer'} ${new URL(request.url()).pathname}`);
      }
    };
    page.on('response', answered);
    page.on('requestfailed', failed);
    const response = await page.goto(path, { waitUntil: 'load', timeout: 25_000 }).catch(() => null);
    page.off('response', answered);
    page.off('requestfailed', failed);
    visit = { status: response?.status() ?? 0, missing };
    if (visit.status !== 0 && missing.length === 0) {
      break;
    }
    console.log(`${path} is not complete (${missing.slice(0, 3).join(', ') || 'no answer'})${pause ? ', trying again' : ''}.`);
    await page.waitForTimeout(pause);
  }
  return visit;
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
    const { status, missing } = await open(page, path);
    test.skip(takingPictures && status !== 200, `The page answers with ${status || 'nothing'}, so there is no picture of it.`);
    test.skip(takingPictures && missing.length > 0, 'The page is not complete, so there is no picture of it.');
    expect(status, 'The page was there before.').toBe(200);
    expect(missing, 'The page is complete.').toEqual([]);

    await settle(page);
    await expect(page).toHaveScreenshot(picture, { fullPage: true });
  });
}
