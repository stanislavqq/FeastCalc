# AGENTS.md

## Структура проекта
- Приложение на Symfony 8.1 / PHP >= 8.4; рабочий код находится в `app/` (не в корне репозитория). В корне — Docker/инфра (`docker-compose.yml`, `Dockerfile`, `Makefile`, `infra/nginx.conf`).
- Ключевой код: `app/src/Controller/RootController.php` (HTTP-точки входа), `app/src/Service/Fiscal/*` (декодирование QR + API ФНС + разбор чека), `app/src/Service/Table/TableGeneratorInterface.php` + `app/src/Service/TableService.php` (генерация XLSX).

## Команды
- Запуск (Docker): `docker compose up -d --build` (nginx: `http://localhost:8080`, php-fpm: сервис `app`). Compose ожидает внешнюю Docker-сеть `dev` и монтирует `./.env` -> `/application/.env.local`.
- Тесты (в контейнере): `make test` = `docker compose exec app bash -c "cd /application && vendor/bin/phpunit"`.
- Один тест/набор: `docker compose exec app bash -c "cd /application && vendor/bin/phpunit --filter CheckTest"` (или `--filter testParseJson` / путь к тесту). Конфиг PHPUnit: `app/phpunit.dist.xml` (`APP_ENV=test`, bootstrap `app/tests/bootstrap.php`). `FiscalServiceTest` помечен как skipped.
- Разработку/правки вести через TDD: сначала тест, затем реализация; проверка — PHPUnit.
- Скриптов линтера/статанализа/форматтера в репозитории нет; единственная проверка — PHPUnit.

## Поведение и подводные камни
- Маршруты: `GET /` — форма, `POST /generate` (multipart `form[qr_file]`, `form[count]` 1–17 + csrf) через `QRRequestDTO` (`#[MapRequestPayload]`). Поток: декод QR-изображения -> запрос чека в `FISCAL_URI` с `FISCAL_TOKEN` (кэш 1 ч по payload QR) -> заполнение XLSX-шаблона -> скачивание.
- Конфиг: `TABLE_TEMPLATE` по умолчанию `../documents/table_template.xlsx` (файл: `app/documents/table_template.xlsx`). Для реальных запросов к API ФНС нужен `FISCAL_TOKEN`. `docker-compose` монтирует корневой `.env` как `.env.local` в контейнере (переопределяет значения).
- `TableService`/контроллер используют пути относительно CWD `app/` (`../tmp/`, `../documents/...`). `RootController` перед каждой генерацией удаляет все файлы из `../tmp/`; результат пишется туда же.
- Генерация таблицы: `TableGeneratorInterface` привязан к `TableService` в `app/config/services.yaml`. Таблица строится программно из базового шаблона (шаблон не копируется по блокам): строки = позиции чека + статическая строка `Чаевые` (0/0, для ручного ввода), затем футер (`Итого`, `из чека`, `Кол-во чел.`, `Оплачено плательщику`) сразу после данных. Формулы сумм/контроля/персон генерируются под фактические колонки; в `Итого` суммируются суммы персон (колонки G/I/K/...), итоги по колонкам количества персон (F/H/J/...) не заполняются. Внешние контуры (outline) рисуются блоками: `A3:A*`, `B1:B*`, `C1:D*`, `E1:E*` и на каждую персону `F2:G*`, `H2:I*` и т.д. (до последней строки данных).
- Разбор чека (`Check::parseArray`, покрыто `tests/CheckTest.php`): одинаковые позиции склеиваются; для `itemsQuantityMeasure == 41` количество выводится из числа в названии товара. Деньги/количество — целые единицы (копейки/доли); в Excel значения делятся на 100.
- Docker: при сборке образа выполняются `composer install` и `asset-map:compile`, но dev-compose bind-mount'ит `./app` поверх `/application` (может скрыть `vendor/`/собранные assets из образа).
- Пакеты Doctrine установлены, но `config/packages/doctrine.yaml` и runtime-использования БД в `src/` нет — не предполагайте настроенную БД. CI (`.github/workflows/symfony.yml`) только деплой при push в `main` (SSH + пересборка контейнеров).
