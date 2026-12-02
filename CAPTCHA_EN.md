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

## Third-party CAPTCHA API

Create a server-side key at `/apis/captcha/3hrdparty/manage.php`. POST JSON to `/apis/captcha/3hrdparty/index.php?action=create` using `Authorization: Bearer lcc_YOUR_SECRET`. Creation returns only `{"captcha_id":"30-digit-number-as-a-string"}`. Image: `/apis/captcha/3hrdparty/imgs/imgID`; iframe: `/apis/captcha/3hrdparty/view.php?id=ID`. No correct answer is ever returned.

Verify from your backend: POST `{"captcha_id":"ID","answer":"ABCDEF"}` to `?action=verify` with the same key. Response: `{"verified":true}` or false. Challenges last 10 minutes and allow one attempt. Do not trust browser-only results. Keep secrets out of HTML/JS and public repositories. Keys can be revoked.

Include `/apis/captcha/3hrdparty/widget.js`, then call `LChatCaptcha.mount('#captcha',{createUrl:'/your-create-endpoint',csrfToken:'YOUR_CSRF'})`. Your same-origin create endpoint validates your CSRF and calls the API with its secret. The widget adds captcha_id/captcha_answer fields, an iframe and refresh. Forward captcha_answer as answer during backend verification.

Bots use their existing bearer token and POST methods `createCaptcha`, `sendCaptcha` (chat_id required) and `checkCaptcha` (captcha_id/answer). Creation and sending return only captcha_id inside the usual result envelope; sendCaptcha posts an inline button opening the CAPTCHA image page. Associate the ID with the intended user/chat in your bot process before checking a reply. Keys/bots cannot consume another principal's challenge. API limits: 60 creations per 5 minutes, 60 active challenges per principal and 120 creations per IP per 5 minutes. Expired images are removed by scheduler.php and subsequent creation requests.

This update was published at the owner's request without completing validation.
