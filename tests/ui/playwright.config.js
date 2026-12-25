const { defineConfig } = require('@playwright/test')
module.exports = defineConfig({ testDir: __dirname, globalSetup: require.resolve('./setup'), workers: 1, fullyParallel: true, timeout: 30_000, expect: { timeout: 4000 }, reporter: 'line', use: { browserName: process.env.BROWSER || 'chromium', timezoneId: 'America/Chicago', locale: 'en-US' } })
