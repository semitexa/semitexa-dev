import { defineConfig } from '@playwright/test';
import pageCheck from './playwright.config';

/** The page check's browser and waits, for the pictures of a change (snapshots.spec.ts). */
export default defineConfig({ ...pageCheck, testMatch: ['snapshots.spec.ts'], timeout: 90_000, outputDir: '/tmp/page-snapshots' });
