# LChat CAPTCHA: буквы, картинки и GhostFont

## GhostFont, новые шрифты и страница через cURL

`type:ghost` — анимированные точки, в движении которых проявляются шесть букв. Анимация GIF формируется PHP на сервере; текст ответа и маска букв не передаются в JavaScript. Это самостоятельная реализация принципа GhostFont (https://ghostfont.org/), не интеграция с внешним сервисом и не гарантия против OCR/ИИ. Кнопка «Без анимации» и `motion:false` дают альтернативу. Устройства с prefers-reduced-motion получают обычную проверку.

`type:sequence` теперь даёт три разных задания: обычные буквы, картинки и GhostFont в случайном порядке. С `motion:false` анимация заменяется второй категорией картинок. В каталоге 25 файлов шрифтов; на сервере используются поставленные пользователем файлы с проверкой SHA-256 и покрытия букв. В публичные репозитории включены только бинарные файлы с явной лицензией OFL; остальные можно установить самостоятельно в apis/captcha-fonts. Каталог пропускает отсутствующие файлы.

### Запросить готовую страницу и ID

Все запросы к index.php выполняются **вашим сервером** с CaptchaSecret подтверждённого домена в X-Captcha-Secret. Никогда не вставляйте этот секрет в браузер.

```bash
curl -sS 'https://chat.lbs.su/apis/captcha/3hrdparty/index.php?action=page' \
  -H "X-Captcha-Secret: $LCHAT_CAPTCHA_SECRET" \
  -H 'Content-Type: application/json' --data '{"type":"sequence"}'
```

Ответ: `verification_id`, `page_url`, `html`, `expires_in:600`. Отдайте пользователю page_url или встроенную страницу из html; сохраните verification_id в серверной сессии именно этого посетителя и для конкретного действия.

Для получения HTML сразу в файл, с ID в заголовке `X-Captcha-Verification-ID`:

```bash
curl -sS -D captcha-headers.txt -o captcha.html \
  'https://chat.lbs.su/apis/captcha/3hrdparty/index.php?action=page' \
  -H "X-Captcha-Secret: $LCHAT_CAPTCHA_SECRET" \
  -H 'Content-Type: application/json' \
  --data '{"type":"sequence","format":"html"}'
```

В PowerShell используйте `curl.exe`, секрет берите из `$env:LCHAT_CAPTCHA_SECRET`, а JSON можно сохранить в request.json и передать `--data-binary '@request.json'`.

### Проверить результат по ID

```bash
curl -sS 'https://chat.lbs.su/apis/captcha/3hrdparty/index.php?action=verifyPage' \
  -H "X-Captcha-Secret: $LCHAT_CAPTCHA_SECRET" \
  -H 'Content-Type: application/json' \
  --data '{"verification_id":"ID_ИЗ_СОЗДАНИЯ"}'
```

Успешное подтверждение — `verified:true`, только один раз. До завершения всех трёх шагов возвращается false/pending; после использования false/consumed. Для опроса без расходования используйте `action=statusPage`. Чужой домен не может проверить ваш ID. Не доверяйте ID, который браузер прислал без привязки к своей серверной сессии. Страница действует 10 минут. Заголовок с ID не является доказательством решения.

### Локальное PHP-демо

watch-demo.py наблюдает за public/*.php, *.html, *.js и *.css и перезапускает **только свой** PHP на 127.0.0.1:18566 после изменений или сбоя. Открытая страница опрашивает версию и обновляется после изменения файлов. Это инструмент разработки, не производственный сервис. Для Windows нужен Python с certifi и PHP cURL; путь к PHP указан в скрипте. Секреты и логи находятся вне public. Не публикуйте private/config.php.
