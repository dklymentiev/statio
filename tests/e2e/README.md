# Browser tests

`sales-chain.spec.js` walks a sale across domains in real Chrome: ad click, shop, cart on another
domain, order reported by the shop platform. The order must reach the visitor who clicked the ad.
Run it before any change to `widget/pixel.js`, `/api/collect` or `/api/checkout` ships.

    tests/e2e/run.sh          # needs docker, node, the image of the app (docker compose build) and vendor/ (tests/run.sh makes it)

Chrome by default; `BROWSER=firefox` or `BROWSER=webkit` for the other engines, and `WS=ws://...` for a
browser already running elsewhere: the image mcr.microsoft.com/playwright, or a real Opera started with
Playwright's `launchServer({ executablePath: '/usr/bin/opera' })`. Give every Opera test a fresh
launch (`-g`): its second isolated session opens no new tabs.

Customer sites depend on these, so they never change: the `pixel.js?s=` address, the `statio-v` key
(a plain UUID), the `statio-s` key (JSON with `token` and `ts`), `window.statio('event', name, props)`,
the names `add_to_cart`, `checkout_start`, `purchase`, and the fields of `/api/checkout`.

`pixel-events.spec.js` checks what the pixel notices by itself: clicks, forms, behaviour, visit length.

`fixtures/pixel-0.17.3.js` is the pixel browsers may still have cached; it must keep working with a
newer server. Add the outgoing version here when a new pixel ships.

The pages of the admin have their own walk with made-up data, no server or database needed:

    cd tests/ui
    NODE_PATH=../e2e/node_modules PHP="docker run --rm -v $PWD/../..:/work:ro -w /work --entrypoint php statio:latest" \
      ../e2e/node_modules/.bin/playwright test --workers=1
