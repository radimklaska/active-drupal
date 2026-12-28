import { readFileSync } from 'node:fs';

interface Plan {
  url: string;
  protect: boolean;
  production_url: string | null;
  visual: { paths: string[]; ignore: string[]; max_diff_pixels: number };
}

function required(name: string): string {
  const value = process.env[name];
  if (!value) {
    throw new Error(`${name} is not set. Use scripts/runner-visual.sh.`);
  }
  return value;
}

/** The output of "active-drupal release:plan". */
export const plan: Plan = JSON.parse(readFileSync(required('VISUAL_PLAN'), 'utf8'));
export const pictures = required('VISUAL_PICTURES');
export const output = required('VISUAL_OUTPUT');

/** The environment of the plan, or a copy of the site somewhere else. */
export const address = process.env.VISUAL_URL || plan.url;

const [user, ...password] = (process.env.PREVIEW_AUTH ?? '').split(':');
/** Only the environment itself gets the password, never another address. */
export const signIn = plan.protect && !process.env.VISUAL_URL && user
  ? { username: user, password: password.join(':'), origin: new URL(plan.url).origin }
  : undefined;
