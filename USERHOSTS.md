# Current LChat apps / Актуальные приложения

Update / Обновление: 2026-11-30. Owner-supplied binaries, published without rebuilding or repacking. / Бинарники предоставлены владельцем, опубликованы без пересборки и перепаковки.

## Android 2.8

[GitHub release](https://github.com/LChatDev/LChat/releases/tag/android-2.8-code280)

- LChat.apk — 523416 bytes; SHA-256 `4384e90789c4098952ae06dc1862e4e731cc1622d393735bb0e1e254ec21a9de`

## Custom Android 1.7

[GitHub release](https://github.com/LChatDev/LChat/releases/tag/android-custom-1.7-code17)

- LChatCustom.apk — 534404 bytes; SHA-256 `2664a41cabec0271eab1d487c85e1fa1bdc5c502c70f85be7473833a4f6a82da`

## Windows 1.0.4

[GitHub release](https://github.com/LChatDev/LChat/releases/tag/windows-1.0.4)

- LChat-Windows-Setup.zip — 113165171 bytes; SHA-256 `020d32be52959ac04a300b1338d6f69a585d02a377d5c197f829737e85a78900`
- LChat-Windows-Portable.zip — 102701660 bytes; SHA-256 `a50fac7ddd4620fb5bad47952102823bfc30cbabdfcddf8f1313288b96431184`

## Custom Windows 1.0.4

[GitHub release](https://github.com/LChatDev/LChat/releases/tag/windows-custom-1.0.4)

- LChatCustom-Windows-Setup.zip — 113165194 bytes; SHA-256 `c2860637099081509156c645bb02ba2fe62a7bf1dd25b1e464a3f6ae3982f491`
- LChatCustom-Windows-Portable.zip — 102674565 bytes; SHA-256 `44d6d6c0556dbdc682cf920958fa6e124b1f8a6c946aeae4c43f650f473e709a`

[Website / Сайт](https://chat.lbs.su/application.php) · [Custom / Свой сервер](https://chat.lbs.su/application.php?branch=userhosts)

Extract Windows ZIP files before starting the installer or portable EXE. Custom is a separate supplied app for user-hosted servers; the builder describes server selection at first launch and via the tray. Android packages/signatures match the preceding supplied versions (regular code280, Custom code17, min API24).

The builder reports R8/renaming for Android and javascript-obfuscator for Electron. Obfuscation adds reverse-engineering friction, not cryptographic protection. These are builder claims, not independent runtime results. ZIP integrity, PE headers, APK metadata/signatures and published hashes are verified. Windows installation, calls, notifications and physical-device behavior were not independently tested; readable Custom source was supplied separately; reproducible correspondence to the obfuscated binaries was not verified. Source for the regular supplied app was not provided. The website theme was not changed by this binary update.

Распакуйте Windows ZIP перед запуском EXE. Custom предназначен для своих серверов; по описанию сборщика, сервер выбирается при первом запуске и меняется через трей. Подписи APK совпадают с предыдущими сборками. По сообщению сборщика, сборки обфусцированы с R8 и javascript-obfuscator. Обфускация не является криптографической защитой. Независимая проверка запуска, звонков и уведомлений здесь не выполнялась. Проверены целостность архивов, PE-заголовки, метаданные и подписи APK, контрольные суммы публикаций. Читаемые исходники Custom предоставлены отдельно; воспроизводимость и соответствие бинарникам не проверялись. Исходники обычных предоставленных сборок не получены. Тема сайта этим обновлением не менялась.


## Readable Custom source / Читаемые исходники Custom

[Download source ZIP / Скачать](https://data.lbs.su/lchat-apps/userhosts/LChatCustom-src.zip?v=1.7-1.0.4) · [Browse source / Просмотр](https://github.com/LChatDev/LChat/tree/userhosts/clients/custom-source)

Android Custom 1.7 + Electron Custom 1.0.4; GPL-3.0-only. Provided archive imported without executing its scripts. No signing keystore supplied; configure your own key to build Android. Initial filename/content scan found no signing keys, private keys or obvious embedded tokens. Binary/source reproducibility and device behavior were not verified. Obfuscation is not cryptographic protection. Historical root android/ source is separate from this imported Custom source.

Архив содержит 78 файлов исходников Custom для Android 1.7 и Windows/Electron 1.0.4. Ключ подписи нужно настроить свой. Исходники импортированы как предоставлены, без выполнения скриптов. При первичной проверке ключи подписи, приватные ключи и явные токены не обнаружены. Соответствие готовым сборкам пересборкой не проверялось. Архив публикуется без изменений.

SHA-256: `51f58079cb1ca64b2ef84a7e145ae3eca10a687c4fc8db03d1bafc333ff4fdfe`
