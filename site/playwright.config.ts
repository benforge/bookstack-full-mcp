import { defineConfig, devices } from '@playwright/test'

// The checks build the site, then serve the build output on the base path of the project.
const port = 4173

export default defineConfig({
    testDir: 'tests',
    forbidOnly: true,
    reporter: 'list',
    use: {
        ...devices['Desktop Chrome'],
        baseURL: `http://localhost:${port}`,
    },
    webServer: {
        command: `npm run build && npm run preview -- --port ${port} --strictPort`,
        port,
        reuseExistingServer: false,
        timeout: 180_000,
        stdout: 'pipe',
    },
})
