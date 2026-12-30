import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

export const REPO_ROOT = path.resolve(__dirname, '..', '..');
export const E2E_PORT = 8010;
export const E2E_BASE_URL = `http://127.0.0.1:${E2E_PORT}`;
export const E2E_DB_PATH = path.join(REPO_ROOT, 'database', 'e2e-test.sqlite');
export const E2E_SCREENSHOT_DIR = path.join(__dirname, 'screenshots');

// Strict isolation guard: refuse any path other than database/e2e-test.sqlite.
if (path.basename(E2E_DB_PATH).toLowerCase() !== 'e2e-test.sqlite') {
    throw new Error(`Refusing unsafe E2E database path: ${E2E_DB_PATH}`);
}

export const E2E_ACCOUNTS = {
    manager: {
        name: 'E2E Manager',
        email: 'manager@e2e.local',
        password: process.env.E2E_TEST_PASSWORD ?? 'E2eTestPass!2026',
        role: 'manager',
    },
    leader: {
        name: 'E2E Room Leader',
        email: 'leader@e2e.local',
        password: process.env.E2E_TEST_PASSWORD ?? 'E2eTestPass!2026',
        role: 'room_leader',
    },
    resident: {
        name: 'E2E Resident',
        email: 'resident@e2e.local',
        password: process.env.E2E_TEST_PASSWORD ?? 'E2eTestPass!2026',
        role: 'resident',
    },
    visitor: {
        name: 'E2E Visitor',
        email: 'visitor@e2e.local',
        password: process.env.E2E_TEST_PASSWORD ?? 'E2eTestPass!2026',
        role: null,
    },
};

export function resolveCachedChromium() {
    const localAppData = process.env.LOCALAPPDATA ?? '';
    const candidates = [
        path.join(localAppData, 'ms-playwright', 'chromium-1254', 'chrome-win64', 'chrome.exe'),
        path.join(localAppData, 'ms-playwright', 'chromium-1234', 'chrome-win64', 'chrome.exe'),
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    ];

    return candidates.find((candidate) => candidate && fs.existsSync(candidate));
}
