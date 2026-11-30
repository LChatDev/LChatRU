# LChat Custom — исходники

Чистые исходники **только** LChat Custom (Android + Windows/Electron).
Без файлов-пустышек, без обфускации, без секретов и keystore.

## Состав
- `android/` — Gradle-проект приложения `su.lbs.lchat.custom`
- `desktop/` — Electron-приложение LChat Custom (свой сервер)

## Сборка Android
Нужен Android SDK, JDK 17+, Gradle. Подпись — своим keystore (в архиве его нет).
В `app/build.gradle.kts` путь к keystore нужно поправить под себя.

## Сборка Windows
```
cd desktop
npm install
echo '{}' > flavor-custom.json
npx electron-builder --config electron-builder.custom.json --win portable nsis --x64
```

Лицензия: GPL-3.0-only.
