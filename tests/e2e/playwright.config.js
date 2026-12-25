const { defineConfig } = require('@playwright/test');
// BROWSER=firefox|webkit picks the engine; WS=ws://... uses a browser already running elsewhere.
module.exports = defineConfig({
  testDir: __dirname, workers: 1, timeout: 20_000, reporter: 'line',
  use: { browserName: process.env.BROWSER || 'chromium', ...(process.env.WS && { connectOptions: { wsEndpoint: process.env.WS } }) },
});
