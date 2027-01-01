# Tikinti layihələri

Система управления строительством. Laravel 13, PHP 8.3 или новее.

## Запуск на Windows

1. Установите Laravel Herd: https://herd.laravel.com/windows (бесплатной версии достаточно).
2. Распакуйте архив, например в `C:\tikinti`.
3. Дважды щёлкните `start.bat`. Откроется http://127.0.0.1:8000.
4. При первом запуске создайте аккаунт руководителя.

Система открывается только на этом компьютере. Чтобы остановить её, закройте чёрное окно.

Обновление: закройте чёрное окно, получите новый код (`git pull`) и снова запустите `start.bat`. Из архива новую версию распаковывайте в пустую папку и перенесите в неё данные (см. ниже): старые файлы рядом с новыми мешают.

В копии с GitHub нет папки `vendor`. Перед первым запуском выполните в папке проекта `composer install`.

## Бумаги для людей

В папке `docs/tehvil`: памятка для каждой роли (`telimat`), таблица прав, протокол испытаний, установка с восстановлением и схема базы. Их можно напечатать и раздать.

Памятку своей роли каждый открывает и на сайте: «Təlimat» рядом с именем, на телефоне в «Menyu». Сайт берёт её из этой же папки, поэтому не удаляйте `docs/tehvil` и на сервере.

## Где лежат данные

- База: `database/database.sqlite`
- Файлы: `storage/app/private`. Внутри `attachments/L-001/report/2026-12`: проект, вид документа, месяц. Инвойсы лежат в `attachments/umumi`: в одном может быть несколько проектов. Файлы смет: `estimates/L-001`
- Настройки и ключ: `.env`. Этот файл никому не пересылайте
- Журнал ошибок: `storage/logs`, файл на каждый день, хранится 30 дней

**Копии.** При каждом запуске `start.bat` сам кладёт копию базы в `database/copies`: за последние два дня остаются все, за двенадцать дней до них по одной. Это тот же диск, поэтому раз в неделю копируйте всё на другой: закройте чёрное окно и скопируйте базу, файлы и `.env`. Пока система работает, `database.sqlite` не копируйте, такая копия может не открыться: возьмите последний файл из `database/copies`. Папку `tiles` копировать не нужно, это лёгкие копии фото, они появляются сами.

Вернуть копию: закройте чёрное окно, удалите из папки `database` файл `database.sqlite` и, если он там есть, `database.sqlite-journal` (с чужим журналом копия не откроется), положите туда копию под именем `database.sqlite` и запустите `start.bat`. Все ли файлы на месте, скажет команда. Откройте папку проекта, вверху окна вместо адреса папки напишите `cmd`, нажмите Enter и введите: `"%USERPROFILE%\.config\herd\bin\php83\php.exe" -d auto_prepend_file=none -d display_startup_errors=0 artisan files:check`. Она ничего не удаляет. Если папки `php83` нет, напишите `php84` или `php85`.

Если сама база повреждена, `start.bat` скажет об этом и остановится: верните самую новую копию из `database/copies`, её имя кончается на `.sqlite`.

**Руководитель забыл пароль.** Новый даёт другой руководитель, поэтому лучше, когда их двое. Если он один, откройте такое же окно `cmd` и введите: `"%USERPROFILE%\.config\herd\bin\php83\php.exe" -d auto_prepend_file=none -d display_startup_errors=0 artisan director:password логин`. Команда покажет временный пароль.

**Фото.** На этом компьютере отправляйте их по пять: пять фото по 4 МБ принимаются 12 секунд, двадцать почти две минуты, и другие в это время ждут. На сервере с Nginx такого нет.

## На сервере

Проверено на копии с PostgreSQL 16 и настройками ниже. Настоящего сервера ещё нет.

1. `composer install --no-dev --optimize-autoloader`
2. Файл `.env` из `.env.example`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `SESSION_SECURE_COOKIE=true`, `DB_CONNECTION=pgsql` и доступ к базе. Потом `php artisan key:generate`.
3. `php artisan migrate --force`, потом `php artisan optimize`
4. Первый руководитель: `php artisan director логин "Имя Фамилия"`. Команда покажет пароль для первого входа. Если он забудет пароль: `php artisan director:password логин`. Если на компьютере уже работали, этот пункт пропустите: люди придут вместе с данными.

**Данные с компьютера на сервер.** Сначала пункты 1–3, база на сервере должна быть пустой.

1. На компьютере и на сервере стоит одна версия системы. PHP на сервере должен читать SQLite: `php -m` показывает `pdo_sqlite`, в Ubuntu и Debian это пакет `php8.3-sqlite3`.
2. На компьютере закройте чёрное окно, запустите `start.bat` ещё раз, дождитесь адреса и снова закройте: если какая-то запись оборвалась на полпути, система её уберёт. Больше там не работайте: записи двух систем потом не соединить.
3. Скопируйте на сервер файл `database/database.sqlite` и папку `storage/app/private`, без `tiles` и `ses`.
4. На сервере: `php artisan move /путь/database.sqlite`. Команда переносит всё сразу и перечитывает каждую строку. Если хоть одна не подошла, сервер остаётся пустым, а команда говорит, в какой таблице дело.
5. Папку `private` положите на её место в `storage/app`. Она должна принадлежать пользователю, от которого работает PHP. Потом `php artisan files:check`: должно быть `Missing: 0`.
6. Скопированный `database.sqlite` с сервера удалите: в нём цены и данные сотрудников.
7. Все входят с прежними логинами и паролями. Файл для программы Claude скачайте с сайта заново: в старом записан адрес компьютера.

Перенос можно сначала попробовать. Пока на сервере никто не работает, `php artisan migrate:fresh --force` снова делает его базу пустой, и всё повторяется с пункта 2. Эта команда стирает всё, что записано на сервере.

- PHP: `memory_limit=512M` (смета на 5 000 строк не помещается в обычные 128M), `upload_max_filesize=50M`, `post_max_size=210M`, `max_file_uploads=60` (двадцать фото сразу и большие чертежи), `max_input_vars=20000`, `opcache.memory_consumption=128`, `opcache.interned_strings_buffer=16`, `expose_php=Off`. В `start.bat` нужное уже задано.
- `.env`: `LOG_LEVEL=warning`, порт PostgreSQL 5432.
- PostgreSQL: если диск SSD, в `postgresql.conf` поставьте `random_page_cost = 1.1`. Без этого база считает чтение по индексу дорогим и просматривает таблицы целиком. На данных за пять лет панель, карточка проекта и поиск с этим числом ждут базу примерно на треть меньше.
- Обновление: `php artisan down`, `php artisan optimize:clear`, новый код, пункты 1 и 3, `php artisan up`. Папки `storage` и файл `.env` должны лежать отдельно от кода, который заменяется.
- Очереди не нужны. По расписанию (cron) нужны только копии: сначала `pg_dump -Fc`, потом `rsync -a` папки `storage/app/private` без `tiles` и `ses`. База идёт первой, тогда каждый файл, о котором она знает, попадёт в копию. Обе копии уходят зашифрованными в другое место. После восстановления: `php artisan files:check`.
- `php artisan optimize` и `config:cache` нужны только на сервере. На компьютере, где идёт работа, их не запускайте: `start.bat` всё равно уберёт, что они запомнили.

Nginx (проверено без HTTPS):

```nginx
root /var/www/tikinti/public;
index index.php;
charset utf-8;
server_tokens off;
client_max_body_size 210m;
add_header X-Frame-Options DENY always;
add_header X-Content-Type-Options nosniff always;
add_header Referrer-Policy same-origin always;
add_header Permissions-Policy "microphone=(self)" always;
gzip on;
gzip_vary on;
gzip_min_length 1000;
gzip_types text/css application/javascript text/javascript application/json;
location / { try_files $uri /index.php?$query_string; }
location ~ ^/(css|js|fonts)/ { expires 1y; try_files $uri =404; }
location ^~ /img/ { expires 30d; try_files $uri =404; }
location ~ /\.(?!well-known) { deny all; }
location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    fastcgi_buffer_size 32k;
    fastcgi_buffers 32 16k;
    fastcgi_read_timeout 300;
}
location ~ \.php$ { return 404; }
```

## Поиск голосом

Микрофон работает на этом компьютере и на сайте с HTTPS. Сказанное ищется сразу. Chrome и Edge распознают азербайджанский сами: звук уходит в Google или Microsoft. Brave и Firefox этого не умеют, за них речь разбирает Whisper на нашем компьютере или сервере, и звук никуда не уходит. Если Whisper не поставлен, кнопка предлагает открыть сайт в Chrome или Edge либо искать текстом.

Как поставить Whisper на Windows:

1. Скачайте [whisper-bin-x64.zip](https://github.com/ggml-org/whisper.cpp/releases/tag/v1.9.2) (8 МБ) и [ggml-large-v3-turbo-q5_0.bin](https://huggingface.co/ggerganov/whisper.cpp/blob/main/ggml-large-v3-turbo-q5_0.bin) (574 МБ).
2. Создайте папку `storage\app\whisper`. Положите в неё второй файл, а из архива `whisper-cli.exe`, `whisper.dll` и все файлы, имена которых начинаются с `ggml`.
3. Добавьте в `.env` строку `WHISPER_COMMAND` для Windows из `.env.example`, без `#` в начале. Перезапускать систему не нужно.

Одна фраза разбирается 5–7 секунд. На этом компьютере остальные страницы в это время ждут: его сервер отвечает по очереди. Папка `storage\app\whisper` на GitHub не попадает, на другой компьютер её копируют отдельно.

## Голосовой помощник

Сотрудник спрашивает программу Claude, а она берёт ответ из системы. Помощник только читает и говорит лишь то, что человеку и так открыто. Вопросы и ответы уходят на серверы Claude за границу.

- Кому можно: руководителю сразу, остальным после отметки в карточке сотрудника.
- На компьютере: страница «Səsli köməkçi», создать ключ, скачать файл и перетащить его в программу Claude. Система на этом компьютере должна быть запущена.
- На телефоне: нужен сайт в интернете с HTTPS и правильный `APP_URL` в `.env`. Адрес для Claude: `https://…/mcp`, вход по ключу (API key).
- Nginx должен передавать заголовок `Authorization` (по умолчанию передаёт). Очередь, расписание и открытые соединения не нужны.

## Для разработчика

- Права: `app/Models/User.php` и `app/Providers/AppServiceProvider.php`
- Загрузка сметы: `app/Support/Estimate/EstimateImporter.php`
- Тендеры: `app/Support/Tender/Tenders.php`, предложения: `app/Support/Tender/Offers.php`, договоры: `app/Support/Tender/Contracts.php`, цены и версии сметы: `app/Support/Estimate/Estimates.php`, чем новая версия отличается: `app/Support/Estimate/EstimateChanges.php`
- Чертежи: `app/Support/Drawing/Drawings.php`, их сверка со сметой: `app/Support/Drawing/DrawingCheck.php`
- Осмотры объекта: `app/Support/Mobilization/Visits.php`, подготовка к работам: `app/Support/Mobilization/Preparations.php`
- График работ: `app/Support/Schedule/Schedule.php`, его изменение и утверждение: `app/Support/Schedule/Planning.php`, предупреждения: `app/Support/Schedule/Warnings.php`, таблица Excel: `app/Support/Schedule/ScheduleSheet.php`
- Заявки и заказы: `app/Support/Supply/Purchasing.php`, приёмка и движения: `app/Support/Supply/Warehouse.php`, остатки: `app/Support/Supply/Supply.php`
- Согласование материала с заказчиком: `app/Support/Approval/Approvals.php`, что мешает заказать: `app/Support/Approval/Clearance.php`
- Ежедневный отчёт: `app/Support/Report/Reporting.php`, процент выполнения: `app/Support/Report/Progress.php`
- Инвойсы: `app/Support/Money/Billing.php`, оплаты, расходы и касса: `app/Support/Money/Money.php`, долги: `app/Support/Money/Debts.php`
- Задачи: `app/Support/Control/Tasks.php`, контроль: `app/Support/Control/Control.php`, панель: `app/Support/Control/Panel.php`, кабинет заказчика: `app/Support/Control/Cabinet.php`, уведомления: `app/Support/Notices.php`
- Поиск: папка `app/Support/Search`, что в ней лежит, написано в шаге 27 в `docs/STEPS.md`; слово в самой базе: `app/Support/Words.php`, речь в текст: `app/Support/Voice.php`, микрофон: `public/js/ses.js`
- Голосовой помощник: вопросы и права `app/Support/Assistant/Assistant.php`, ответы `app/Support/Assistant/Answers.php`, протокол `app/Support/Assistant/Mcp.php`, файл для Claude `app/Support/Assistant/AssistantProgram.php`
- Тесты: `composer install`, затем `vendor/bin/phpunit`
