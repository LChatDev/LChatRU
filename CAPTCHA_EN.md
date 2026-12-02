# Authentication CAPTCHA

December 2, 2026: login, registration, confirmation-email resend and password-reset requests use an image with six random Latin letters. Each letter uses a random font. Press ↻ for a new image. Answers are case insensitive.

Requires PHP 8.1+, GD with FreeType, working PHP session storage and the existing LChat database. Only an HMAC of the answer is stored in the session. Challenges last 600 seconds, are bound to a session and action, and are consumed on each attempt. Generation is rate limited. Normal API calls and Bot API do not require a CAPTCHA.

Fonts in `apis/captcha-fonts`: Roboto Slab (Apache 2.0), Caveat, Bitter and Oswald (SIL OFL), with their licenses. Sources: https://github.com/google/fonts/tree/main/apache/robotoslab and https://github.com/google/fonts/tree/main/ofl . Added TTF files must support A–Z and allow your intended use and redistribution. The Telegram collection is not bundled: its supplied ZIP contained links rather than font files.

Update LChatWeb and LChatHost together. Web serves the widget and proxies requests; Host generates PNGs and verifies answers. Keep Web proxy endpoints intact. POST `captcha.new` with CSRF and purpose (`login`, `register`, `email_resend`, `password_reset`) returns id, PNG data URI and expiry. Login, registration and `registration.resend` accept `captcha_id` and `captcha_answer`. Obtain CSRF from `me` first. The API never returns answers.

Confirmation resend uses the existing SMTP configuration, limits requests per IP/email, and does not extend pending registration expiry. A successful resend replaces the previous confirmation link. The UI does not disclose whether the email is registered. CAPTCHA is an anti-automation layer, not a guarantee against spam.

Local checks covered successful login, missing/wrong/expired/replayed answers, session/purpose isolation, refresh, registration/resend/recovery gates, CSRF and the mobile widget. Live SMTP delivery was not tested.

## Supplied font collection

Added A24, AVS, Borntod, Cakra, Drabina, Lena, Postertoaster, Street Antique and Waoki. The duplicate Borntod archive is not duplicated. ZIP integrity, Unicode coverage and GD/FreeType rendering were checked. The generator reads `apis/captcha-fonts/catalog.json`, accepts TTF/OTF, fits glyphs to their bounds, and keeps Latin and Cyrillic in separate challenges. A hint identifies the alphabet. New clients send `supports_cyrillic: true`; older clients continue receiving Latin letters. Both alphabets accept lowercase answers.

All 9 families are installed on the managed site. Only Cakra and Drabina, accompanied by explicit SIL OFL licenses, are bundled publicly. Other supplied binaries are not redistributed on GitHub: Street Antique explicitly prohibits redistribution without permission, and the others lack clear redistribution terms. Add lawfully obtained files to `apis/captcha-fonts` using catalog filenames, without committing them publicly. Missing files are skipped. No keys or passwords are needed. When Street Antique is used, the widget displays the required `Street Antique by meme_lemon` credit.

Update Host (module, catalog and permitted fonts) and Web (captcha.js and its versioned references) together. Configuration and user data remain unchanged.

Verification accepts visually identical Cyrillic/Latin letters (such as А/A, С/C, Н/H), lowercase and pasted whitespace. Challenges last 10 minutes; expired images refresh automatically. Expired, consumed and incorrect answers have distinct errors. Checked 12 actual generated answers and a successful browser login.

## CAPTCHA API: verified websites and random image tasks

Add a domain at `/apis/captcha/3hrdparty/manage.php`. Verify ownership using DNS TXT (`_lchat-captcha.DOMAIN`) or `/.well-known/lchat-captcha-verification.txt`; the page provides the exact value and downloadable file. CaptchaSecret is shown once after verification and belongs only on your backend.

POST JSON to `/apis/captcha/3hrdparty/index.php?action=create`, header `X-Captcha-Secret: lcs_YOUR_SECRET`, body `{"type":"grid"}`. The result contains image_url, temporary CaptchaKey, type and prompt. No solution is returned. Types are grid, text and random; omitted type defaults to text for compatibility.

Grid uses original pixel icons in nine cells, numbered 1–9 from left to right, top to bottom. Prompts, positions, colors and sizes are randomized: cups, stars, hearts, trees, cats, fish, flowers, houses and umbrellas.

Verify: POST `?action=verify` with the same secret and `{"CaptchaKey":"...","answer":[1,4,9]}`. A comma-separated string works for HTML forms. Result: `{"verified":true}` or false. Challenges last 10 minutes and allow one attempt; they are bound to a site/bot. Recreate: POST `?action=recreate` with CaptchaKey; returns a new pair and invalidates the old one. The existing type is preserved unless overridden.

HTML embed:
```html
<div data-lchat-captcha data-type="grid"
     data-create-url="/captcha.php" data-verify-url="/captcha.php"
     data-csrf="YOUR_SITE_CSRF"></div>
<script defer src="https://chat.lbs.su/apis/captcha/3hrdparty/widget.js?v=grid1"></script>
```
Your captcha.php validates CSRF, adds the secret on the server and forwards API calls. Keep successful verification in your server session and consume it once before the protected action. The lchat-captcha-verified browser event is UI feedback, not server proof. A ready example is in examples/captcha-grid in the application repositories.

Bots use their regular bearer token: createCaptcha/sendCaptcha with type:grid, checkCaptcha with CaptchaKey/answer, recreateCaptcha with the old CaptchaKey. sendCaptcha requires chat_id and sends the image-page link and task. This adds an anti-automation layer, not a guarantee against image recognition.

## Three distinct tasks

Use `data-type="sequence"` in HTML or `{"type":"sequence"}` in the API. Each challenge combines six letters and two different picture categories in random order. The widget shows progress from 1 to 3.

Submit the current answer with the same CaptchaKey. Intermediate correct answers return `verified:false`, `stage_passed:true`, and `next` (image_url, prompt, type, step, total and the unchanged key). Only the third correct answer returns `verified:true`. Forward next through your backend proxy and preserve the session/key binding across steps. Authorize the protected action only after verified:true.

An incorrect answer consumes the entire attempt. Recreate resets all three tasks. The entire sequence expires after 10 minutes. Answers and completion are enforced on the server. Bots can use type:sequence with createCaptcha and submit each step through checkCaptcha, reading the next task from next.


## GhostFont, supplied fonts and cURL pages

`type:ghost` generates an animated random-dot illusion on the PHP server. Six letters emerge from opposing motion; no answer or letter mask is sent to JavaScript. This is an independent implementation of the concept described at https://ghostfont.org/, not an external-service integration or a guarantee against automated recognition. The No animation button, `motion:false`, and prefers-reduced-motion provide alternatives.

`type:sequence` combines static letters, pictures and GhostFont in random order. With motion:false it uses static letters and two different picture categories. The supplied-font catalog now has 25 files, validated by SHA-256, glyph coverage and GD rendering. Only explicitly OFL-licensed font binaries are included in public repositories; other supplied files remain on the hosting server. Missing catalog files are ignored.

### Create a page and verification ID

POST JSON to `index.php?action=page` with `X-Captcha-Secret` on your backend and body `{"type":"sequence"}`. The response includes verification_id, page_url, html and expires_in:600. Open page_url for the visitor or embed the returned HTML. Bind verification_id to this visitor's server session and protected action.

```bash
curl -sS -D captcha-headers.txt -o captcha.html \
  'https://chat.lbs.su/apis/captcha/3hrdparty/index.php?action=page' \
  -H "X-Captcha-Secret: $LCHAT_CAPTCHA_SECRET" \
  -H 'Content-Type: application/json' \
  --data '{"type":"sequence","format":"html"}'
```

With format:html, the response body is ready HTML and the ID is in the X-Captcha-Verification-ID header. The HTML embeds the hosted page; it contains no permanent secret. On Windows PowerShell use curl.exe, `$env:LCHAT_CAPTCHA_SECRET`, and `--data-binary '@request.json'` for a JSON file.

### Verify by ID

POST `index.php?action=verifyPage` with the same site secret and `{"verification_id":"CREATED_ID"}`. It returns verified:true once after all tasks pass. Before completion it returns false/pending; after consumption false/consumed. `action=statusPage` polls without consuming the result. IDs are bound to the creating site and expire after 10 minutes. A browser-provided ID or the response header alone is not proof: use the ID stored in the user's server session and consume it server-side.

### Local development demo

watch-demo.py restarts only its own PHP process at 127.0.0.1:18566 when public PHP/HTML/JS/CSS files change or PHP exits. The open page polls the local build identifier and reloads after changes. Requires Windows Python + certifi and PHP cURL; adjust the PHP path if necessary. Secrets and logs stay outside public. Never publish private/config.php.
