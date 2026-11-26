# Платформа заказов для кафе

Сайт для онлайн-заказов, кабинеты кафе и панель администратора платформы.

## Состав проекта

- `apps/web` — сайт и интерфейсы администрирования на Nuxt.
- `apps/api` — API и бизнес-логика на Laravel.
- `deploy` — пример production-развёртывания.

## Локальный запуск

Нужны PHP 8.4.1+, Composer, MySQL или MariaDB и Node.js версии из `apps/web/.nvmrc`. Перед запуском должны быть установлены зависимости и настроена база данных.

Из корня проекта запустите API и сайт:

```bash
PHP_BIN=php8.4 ./dev.sh
```

Откройте нужную страницу:

- Демо кафе: <http://demo.localhost:3000/>
- Главная платформы: <http://localhost:3000/>
- Панель платформы: <http://localhost:3000/admin/platform>
- Вход в админку: <http://localhost:3000/admin/login>

Скрипт запускает сервисы и показывает ошибки в терминале. Остановить запущенные им сервисы можно сочетанием `Ctrl+C`.

Если проект ещё не настроен, скопируйте `apps/api/.env.example` в `apps/api/.env`, укажите подключение к базе, затем установите зависимости и подготовьте приложение:

```bash
cd apps/api
php8.4 "$(command -v composer)" install
php8.4 artisan key:generate
php8.4 artisan migrate --seed
php8.4 artisan storage:link
cd ../..
cp apps/web/.env.example apps/web/.env
cd apps/web && npm ci
```

Установите и выберите Node.js из `apps/web/.nvmrc`, если нужной версии ещё нет. Затем вернитесь в корень проекта и запустите `PHP_BIN=php8.4 ./dev.sh`.

## Доступ и настройки

Владельцу кафе можно создать аккаунт на `/admin/register`. Доступ администратора платформы задаётся переменными `PLATFORM_ADMIN_EMAIL` и `PLATFORM_ADMIN_PASSWORD` в `apps/api/.env`.

Настройки API и production-развёртывания описаны в [инструкции API](apps/api/README.md) и [инструкции по развёртыванию](deploy/README.md). Полное техническое задание находится в `outputs/ТЗ платформы доставки еды.docx`.
