@echo off
setlocal
cd /d "%~dp0"
title Tikinti layiheleri

rem Herd keeps PHP in its own folder, which is not always on the PATH.
set "PHP="
for %%v in (83 84 85) do if not defined PHP if exist "%USERPROFILE%\.config\herd\bin\php%%v\php.exe" set "PHP=%USERPROFILE%\.config\herd\bin\php%%v\php.exe"
if not defined PHP for /f "delims=" %%p in ('where php 2^>nul') do if not defined PHP set "PHP=%%p"
if not defined PHP (
  echo.
  echo PHP was not found. Install Laravel Herd: https://herd.laravel.com/windows
  echo Then close this window and run start.bat again.
  pause
  exit /b 1
)
rem A damaged Herd must not stop the system: its own additions to PHP are not needed here.
set "OPTIONS=-d auto_prepend_file=none -d display_startup_errors=0"
rem All PHP programs of one Windows user share the memory for compiled code, and it gets full. Under a name of its own this system has its own.
set "FAST=-d opcache.enable=1 -d opcache.cache_id=ceng -d opcache.memory_consumption=128 -d opcache.interned_strings_buffer=16"

call "%PHP%" %OPTIONS% check.php
if errorlevel 1 (
  pause
  exit /b 1
)

if not exist vendor\autoload.php (
  echo.
  echo The packages are missing. Run "composer install" in this folder, then run start.bat again.
  pause
  exit /b 1
)

rem Compiled pages and what "artisan optimize" remembers would outlive an update. In a copied folder they would even open the database of the first one.
del /q storage\framework\views\*.php bootstrap\cache\config.php bootstrap\cache\events.php bootstrap\cache\routes-*.php 2>nul
if not exist .env (
  copy .env.example .env >nul
  call "%PHP%" %OPTIONS% artisan key:generate --force
)
if exist database\database.sqlite (
  call "%PHP%" %OPTIONS% artisan backup
  if errorlevel 2 if not errorlevel 3 (
    pause
    exit /b 1
  )
  if errorlevel 1 (
    echo.
    echo The database was NOT copied, the reason is above. Is there space left on the disk?
    echo Close this window and run start.bat again, or go on without a copy:
    pause
  )
)
if not exist database\database.sqlite type nul > database\database.sqlite
call "%PHP%" %OPTIONS% artisan migrate --force
if errorlevel 1 (
  pause
  exit /b 1
)

echo.
echo Open in the browser: http://127.0.0.1:8000
echo To stop the system, close this window.
echo.
start "" http://127.0.0.1:8000
cd public
rem Twenty photos of 10 MB are let in, but PHP's own server needs minutes for so much, see README.md.
call "%PHP%" %OPTIONS% %FAST% -d upload_max_filesize=50M -d post_max_size=210M -d max_file_uploads=60 -d max_input_vars=20000 -d memory_limit=512M -S 127.0.0.1:8000 ..\server.php
pause
