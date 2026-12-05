# LChat · LHOST interface update, December 5, 2026

All 13 existing themes now have a gallery with previews, save/cancel and keyboard support. Open Appearance from the menu, login or account settings. Preview does not overwrite the saved selection; switching keeps the current chat/form. New visitors without preferences see Lena, while existing selections remain unchanged.

Shared semantic tokens cover dialogs, inputs, focus and spacing. Application, payment, support, password reset, documentation and gift-market pages follow the selected palette. Lena and every historical theme remain available. Reduced motion is supported. The existing PHP/vanilla JavaScript stack and backend contracts are retained.

## Upload

Back up the existing site, then upload archive contents into its document root. Existing config.php, databases, user uploads and application binaries are excluded and preserved. The full ZIP contains website source and static assets; the Update ZIP contains only changed files. For a fresh install, supply your own config.php using the main project instructions. No live secrets or user data are bundled.

## Validation and limits

All 13 themes checked at 390/1440 px; Lena additionally at 360/768/1024 px. Checked login, real local chat, preview/cancel/save/reload, Escape, overflow, web fonts, shared application/payment/support pages and JS errors. No real-device calls, real payments or production sign-up were performed for this UI change.

## Skills and attribution

Used LHOST Master, Interface, ThemeFactory, Unslop and Astryx from https://lhost.pw/catalog.json . The catalog timed out on refresh, so previously downloaded instructions were used.

Unslop is a condensed Russian adaptation of Damir Sokolovsky's (@heydamir) method: https://github.com/heydamir/unslop , CC BY 4.0 https://creativecommons.org/licenses/by/4.0/ . Astryx is an independent adaptation of Meta/Astryx contributor principles: https://github.com/meta/astryx . Only HTML/CSS token and accessibility principles were applied; React/Astryx packages were not installed.

Implementation: assets/lhost-themes.js, lhost-ui.js, lhost-ui.css and lhost-pages.css. Created with AI assistance.
