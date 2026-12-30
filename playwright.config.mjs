import { defineConfig } from '@playwright/test';
import { E2E_BASE_URL, E2E_DB_PATH, E2E_PORT, resolveCachedChromium } from './tests/e2e/env.mjs';

const cachedChromium = resolveCachedChromium();

export default defineConfig({
    testDir: './tests/e2e',
    outputDir: './tests/e2e/test-results',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 30_000,
    reporter: [
        ['list'],
        ['html', { outputFolder: './tests/e2e/playwright-report', open: 'never' }],
    ],
    use: {
        baseURL: E2E_BASE_URL,
        headless: true,
        trace: 'on-first-retry',
        screenshot: 'only-on-failure',
        launchOptions: cachedChromium ? { executablePath: cachedChromium } : {},
    },
    projects: [
        {
            name: 'desktop',
            use: {
                viewport: { width: 1280, height: 800 },
            },
        },
        {
            name: 'mobile',
            use: {
                viewport: { width: 390, height: 844 },
                isMobile: true,
                hasTouch: true,
            },
        },
    ],
    webServer: {
        command: `php artisan serve --host=127.0.0.1 --port=${E2E_PORT}`,
        url: `${E2E_BASE_URL}/login`,
        reuseExistingServer: false,
        timeout: 30_000,
        env: {
            ...process.env,
            APP_ENV: 'local',
            APP_URL: E2E_BASE_URL,
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: E2E_DB_PATH,
            SESSION_DRIVER: 'file',
            CACHE_STORE: 'array',
            QUEUE_CONNECTION: 'sync',
        },
    },
});
