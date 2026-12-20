import { defineConfig } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import base from '../../e2e/playwright.config';

export default defineConfig({
  ...base,
  testDir: path.dirname(fileURLToPath(import.meta.url)),
  projects: base.projects?.filter(project => project.name === 'admin'),
});
