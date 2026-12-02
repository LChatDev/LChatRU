# Authentication CAPTCHA

December 2, 2026: login, registration, confirmation-email resend and password-reset requests use an image with six random Latin letters. Each letter uses a random font. Press ↻ for a new image. Answers are case insensitive.

Requires PHP 8.1+, GD with FreeType, working PHP session storage and the existing LChat database. Only an HMAC of the answer is stored in the session. Challenges last 180 seconds, are bound to a session and action, and are consumed on each attempt. Generation is rate limited. Normal API calls and Bot API do not require a CAPTCHA.

Fonts in `apis/captcha-fonts`: Roboto Slab (Apache 2.0), Caveat, Bitter and Oswald (SIL OFL), with their licenses. Sources: https://github.com/google/fonts/tree/main/apache/robotoslab and https://github.com/google/fonts/tree/main/ofl . Added TTF files must support A–Z and allow your intended use and redistribution. The Telegram collection is not bundled: its supplied ZIP contained links rather than font files.

Update LChatWeb and LChatHost together. Web serves the widget and proxies requests; Host generates PNGs and verifies answers. Keep Web proxy endpoints intact. POST `captcha.new` with CSRF and purpose (`login`, `register`, `email_resend`, `password_reset`) returns id, PNG data URI and expiry. Login, registration and `registration.resend` accept `captcha_id` and `captcha_answer`. Obtain CSRF from `me` first. The API never returns answers.

Confirmation resend uses the existing SMTP configuration, limits requests per IP/email, and does not extend pending registration expiry. A successful resend replaces the previous confirmation link. The UI does not disclose whether the email is registered. CAPTCHA is an anti-automation layer, not a guarantee against spam.

Local checks covered successful login, missing/wrong/expired/replayed answers, session/purpose isolation, refresh, registration/resend/recovery gates, CSRF and the mobile widget. Live SMTP delivery was not tested.
