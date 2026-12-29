import { defineConfig, devices } from '@playwright/test'

// The checks build the site, then serve the build output on the base path of the project.
const port = 4173
const preview = `npm run preview -- --port ${port} --strictPort`

export default defineConfig({
    testDir: 'tests',
    forbidOnly: true,
    reporter: 'list',
    use: {
        ...devices['Desktop Chrome'],
        baseURL: `http://localhost:${port}`,
    },
    webServer: {
        command: process.env.SITE_BUILT === 'true' ? preview : `npm run build && ${preview}`,
        port,
        reuseExistingServer: false,
        timeout: 180_000,
        stdout: 'pipe',
    },
})
