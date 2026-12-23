# Tikinti layihələri

Система управления строительством. Laravel 13, PHP 8.3 или новее.

## Запуск на Windows

1. Установите Laravel Herd: https://herd.laravel.com/windows (бесплатной версии достаточно).
2. Распакуйте архив, например в `C:\tikinti`.
3. Дважды щёлкните `start.bat`. Откроется http://127.0.0.1:8000.
4. При первом запуске создайте аккаунт руководителя.

Система открывается только на этом компьютере. Чтобы остановить её, закройте чёрное окно.

В копии с GitHub нет папки `vendor`. Перед первым запуском выполните в папке проекта `composer install`.

## Где лежат данные

- База: `database/database.sqlite`
- Файлы смет, накладные и фото: `storage/app/private`
- Настройки и ключ: `.env`

Для копии скопируйте эти три места. Файл `.env` никому не пересылайте.

## Поиск голосом

Микрофон работает на этом компьютере и на сайте с HTTPS. Chrome и Edge распознают азербайджанский сами. Для остальных браузеров на сервере нужен Whisper: его команда пишется в `.env` в строке `WHISPER_COMMAND`, пример есть в `.env.example`. Без неё кнопка предлагает искать текстом.

## Для разработчика

- Права: `app/Models/User.php` и `app/Providers/AppServiceProvider.php`
- Загрузка сметы: `app/Support/EstimateImporter.php`
- Заявки и заказы: `app/Support/Purchasing.php`, приёмка и движения: `app/Support/Warehouse.php`, остатки: `app/Support/Supply.php`
- Ежедневный отчёт: `app/Support/Reporting.php`, процент выполнения: `app/Support/Progress.php`
- Инвойсы: `app/Support/Billing.php`, оплаты, расходы и касса: `app/Support/Money.php`, долги: `app/Support/Debts.php`
- Задачи: `app/Support/Tasks.php`, контроль: `app/Support/Control.php`, панель: `app/Support/Panel.php`, кабинет заказчика: `app/Support/Cabinet.php`, уведомления: `app/Support/Notices.php`
- Поиск: `app/Support/Search.php`, речь в текст: `app/Support/Voice.php`, микрофон: `public/js/ses.js`
- Тесты: `composer install`, затем `vendor/bin/phpunit`
- Пределы на сервере: `upload_max_filesize=10M`, `post_max_size=64M`, `max_input_vars=20000` (в `start.bat` уже заданы)
